<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\LoanApplication;
use App\Models\LoanProduct;
use App\Models\LoanRepayment;
use App\Models\LoanRepaymentSchedule;
use App\Models\Member;
use App\Models\Transaction;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LoanService
{
    public function __construct(private readonly LoanCalculationService $calc) {}

    public function checkEligibility(Member $member, LoanProduct $product): array
    {
        $shares = (int) $member->shares()->sum('quantity');
        $savings = (int) ($member->savingsAccount?->balance ?? 0);
        $hasOverdue = $member->loans()->whereIn('status', ['overdue', 'defaulted'])->exists();

        $checks = [
            ['key' => 'active', 'label' => 'Member is active', 'passed' => $member->status === 'active'],
            ['key' => 'shares', 'label' => "Minimum shares: {$product->minimum_shares}", 'passed' => $shares >= $product->minimum_shares],
            ['key' => 'savings', 'label' => "Minimum savings: {$product->minimum_savings}", 'passed' => $savings >= $product->minimum_savings],
            ['key' => 'no_overdue', 'label' => 'No overdue loan', 'passed' => ! $hasOverdue],
        ];

        return [
            'eligible' => collect($checks)->every('passed'),
            'checks' => $checks,
            'shares' => $shares,
            'savings' => $savings,
        ];
    }

    public function apply(Request $request, array $data): LoanApplication
    {
        $member = Member::findOrFail($data['member_id']);
        $product = LoanProduct::findOrFail($data['loan_product_id']);

        $application = LoanApplication::create([
            'organization_id' => $member->organization_id,
            'member_id' => $member->id,
            'loan_product_id' => $product->id,
            'requested_amount' => $data['amount'],
            'purpose' => $data['purpose'] ?? null,
            'requested_period' => $data['period'],
            'interest_rate' => $data['interest_rate'] ?? null,
            'repayment_frequency' => $data['repayment_frequency'] ?? 'monthly',
            'status' => 'submitted',
            'submitted_at' => ($data['application_date'] ?? null) ? Carbon::parse($data['application_date'])->setTimeFrom(now()) : now(),
        ]);

        return $application;
    }

    /**
     * Turn a member's application into a loan awaiting a decision, so it shows
     * under Loans → Applications for staff to approve or reject.
     */
    public function submitApplication(Request $request, LoanApplication $application): Loan
    {
        return DB::transaction(function () use ($request, $application) {
            $loan = $this->createLoanFromApplication($application->loadMissing('product'), $request);
            $loan->update(['status' => 'submitted']);
            Audit::log($request, 'LOAN_APPLICATION', 'Loan', $loan->id, null, ['amount' => $loan->principal_amount, 'period' => $loan->period]);

            return $loan;
        });
    }

    public function decide(Request $request, string $loanOrAppId, string $decision, ?string $note): Loan
    {
        return DB::transaction(function () use ($request, $loanOrAppId, $decision, $note) {
            $loan = Loan::find($loanOrAppId) ?? Loan::where('loan_application_id', $loanOrAppId)->first();

            if (! $loan) {
                // treat as application id → create the loan on approval
                $app = LoanApplication::with('product', 'member')->findOrFail($loanOrAppId);
                if ($decision === 'reject') {
                    $app->update(['status' => 'rejected', 'reviewed_at' => now(), 'reviewed_by' => $request->user()->id, 'rejection_reason' => $note]);
                    throw new RuntimeException('Application rejected'); // not reachable path for loan return
                }
                $loan = $this->createLoanFromApplication($app, $request);
            }

            if (! in_array($loan->status, ['submitted', 'under_review', 'draft'])) {
                // An approved (not yet disbursed) loan may still be turned down; anything
                // further along must never be re-approved — that would allow a second disbursement.
                if ($decision === 'reject' && $loan->status === 'approved') {
                    $loan->update(['status' => 'rejected']);
                    Audit::log($request, 'REJECT_LOAN', 'Loan', $loan->id, ['status' => 'approved'], ['status' => 'rejected']);

                    return $loan->fresh();
                }
                abort(422, "Loan {$loan->loan_number} is {$loan->status} and is no longer awaiting a decision.");
            }

            $before = $loan->status;
            $loan->update([
                'status' => $decision === 'approve' ? 'approved' : 'rejected',
                'approval_date' => $decision === 'approve' ? now()->toDateString() : null,
            ]);
            Audit::log($request, $decision === 'approve' ? 'APPROVE_LOAN' : 'REJECT_LOAN', 'Loan', $loan->id, ['status' => $before], ['status' => $loan->status]);

            return $loan->fresh();
        });
    }

    /**
     * Correct a loan that has not been decided yet: re-price it and keep the
     * application it came from in step.
     *
     * @param  array{member_id:string, loan_product_id:string, amount:int, period:int, purpose:string, interest_rate?:float|string|null}  $data
     */
    public function reviseApplication(Request $request, Loan $loan, array $data): Loan
    {
        return DB::transaction(function () use ($request, $loan, $data) {
            $product = LoanProduct::findOrFail($data['loan_product_id']);
            $rate = ($data['interest_rate'] ?? '') === '' ? null : (float) $data['interest_rate'];
            $q = $this->calc->quote($product, (int) $data['amount'], (int) $data['period'], null, $rate);
            $before = ['member_id' => $loan->member_id, 'amount' => $loan->principal_amount, 'period' => $loan->period, 'rate' => $loan->interest_rate];

            $loan->update([
                'member_id' => $data['member_id'],
                'loan_product_id' => $product->id,
                'principal_amount' => $data['amount'],
                'interest_amount' => $q['interest'],
                'processing_fee' => $q['processing_fee'],
                'insurance_amount' => $q['insurance'],
                'total_amount' => $q['total'],
                'outstanding_balance' => $q['total'],
                'purpose' => $data['purpose'],
                'period' => $data['period'],
                'interest_method' => $product->interest_method,
                'interest_rate' => $rate,
                'application_date' => ($data['application_date'] ?? null) ?: $loan->application_date,
            ]);
            if ($loan->loan_application_id) {
                LoanApplication::whereKey($loan->loan_application_id)->update([
                    'member_id' => $data['member_id'], 'loan_product_id' => $product->id, 'requested_amount' => $data['amount'],
                    'requested_period' => $data['period'], 'purpose' => $data['purpose'], 'interest_rate' => $rate,
                ] + (($data['application_date'] ?? null) ? ['submitted_at' => Carbon::parse($data['application_date'])->setTimeFrom(now())] : []));
            }
            Audit::log($request, 'EDIT_LOAN', 'Loan', $loan->id, $before, ['member_id' => $loan->member_id, 'amount' => $loan->principal_amount, 'period' => $loan->period, 'rate' => $rate]);

            return $loan->fresh();
        });
    }

    private function createLoanFromApplication(LoanApplication $app, Request $request): Loan
    {
        $q = $this->calc->quote($app->product, $app->requested_amount, $app->requested_period, null, $app->interest_rate);
        $next = Loan::count() + 1;
        while (Loan::where('loan_number', 'LN-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT))->exists()) {
            $next++;
        }

        return Loan::create([
            'organization_id' => $app->organization_id,
            'member_id' => $app->member_id,
            'loan_product_id' => $app->loan_product_id,
            'loan_application_id' => $app->id,
            'loan_number' => 'LN-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT),
            'principal_amount' => $app->requested_amount,
            'interest_amount' => $q['interest'],
            'processing_fee' => $q['processing_fee'],
            'insurance_amount' => $q['insurance'],
            'total_amount' => $q['total'],
            'amount_paid' => 0,
            'outstanding_balance' => $q['total'],
            'status' => 'under_review',
            'purpose' => $app->purpose,
            'period' => $app->requested_period,
            'repayment_frequency' => $app->repayment_frequency,
            'interest_method' => $app->product->interest_method,
            'interest_rate' => $app->interest_rate,
            'application_date' => $app->submitted_at?->toDateString() ?? now()->toDateString(),
        ]);
    }

    /** @param  string|null  $date  The day the money was handed over (Y-m-d); today when empty. */
    public function disburse(Request $request, string $id, ?string $date = null): Loan
    {
        return DB::transaction(function () use ($request, $id, $date) {
            /** @var Loan $loan */
            $loan = Loan::with('product')->lockForUpdate()->findOrFail($id);

            if ($loan->status !== 'approved') {
                throw new RuntimeException('Only approved loans can be disbursed.');
            }

            $start = $date ? Carbon::parse($date)->startOfDay() : Carbon::now();
            $q = $this->calc->quote($loan->product, $loan->principal_amount, $loan->period, $start, $loan->interest_rate);

            foreach ($q['schedule'] as $row) {
                LoanRepaymentSchedule::create([
                    'loan_id' => $loan->id,
                    'installment_number' => $row['installment'],
                    'due_date' => $row['due_date'],
                    'principal_due' => $row['principal_due'],
                    'interest_due' => $row['interest_due'],
                    'fee_due' => $row['fee_due'],
                    'total_due' => $row['total_due'],
                    'status' => 'pending',
                ]);
            }

            $reference = next_reference('TXN', Transaction::class, 'transaction_reference');
            $txn = Transaction::create([
                'organization_id' => $loan->organization_id,
                'member_id' => $loan->member_id,
                'transaction_reference' => $reference,
                'type' => 'LOAN_DISBURSEMENT',
                'amount' => $loan->principal_amount,
                'status' => 'successful',
                'description' => "Disbursement of {$loan->loan_number}",
                'created_by' => $request->user()?->name,
            ]);
            if ($date) {
                $txn->forceFill(['created_at' => $start->copy()->setTimeFrom(now())])->save();
            }

            $loan->update([
                'status' => 'active',
                'disbursement_date' => $start->toDateString(),
                'maturity_date' => $start->copy()->addMonths($loan->period)->toDateString(),
                'interest_amount' => $q['interest'],
                'total_amount' => $q['total'],
                'outstanding_balance' => $q['total'],
            ]);

            app(AccountingService::class)->post(
                $loan->organization_id, $reference, "Loan disbursement {$loan->loan_number}",
                [['1300', $loan->principal_amount, 0], ['1010', 0, $loan->principal_amount]], $txn->id, $start->toDateString(),
            );

            Audit::log($request, 'DISBURSE_LOAN', 'Loan', $loan->id, ['status' => 'approved'], ['status' => 'active']);

            return $loan->fresh(['schedule']);
        });
    }

    /**
     * Correct the day a running loan was paid out, e.g. it was entered late.
     * Repayments already recorded stay as they are; only the instalment due dates move,
     * so the new date cannot be later than the first repayment.
     */
    public function changeDisbursementDate(Request $request, string $id, string $date): Loan
    {
        return DB::transaction(function () use ($request, $id, $date) {
            /** @var Loan $loan */
            $loan = Loan::lockForUpdate()->findOrFail($id);
            if (! in_array($loan->status, ['active', 'disbursed', 'overdue'], true)) {
                throw new RuntimeException('The payout date can only be changed on a running loan.');
            }
            $start = Carbon::parse($date)->startOfDay();
            $firstRepayment = $loan->repayments()->where('total_paid', '>', 0)->min('payment_date');
            if ($firstRepayment && $start->toDateString() > Carbon::parse($firstRepayment)->toDateString()) {
                throw new RuntimeException('The payout date cannot be after the first repayment ('.Carbon::parse($firstRepayment)->toDateString().').');
            }
            $before = $loan->disbursement_date?->toDateString();

            foreach ($loan->schedule()->orderBy('installment_number')->get() as $row) {
                $row->update([
                    'due_date' => $start->copy()->addMonths($row->installment_number)->toDateString(),
                    'status' => $row->status === 'overdue' ? ($row->amount_paid > 0 ? 'partial' : 'pending') : $row->status,
                ]);
            }
            // the loan cannot have been applied for or approved after it was paid out
            $earlier = [];
            foreach (['application_date', 'approval_date'] as $field) {
                if ($loan->{$field} && $loan->{$field}->gt($start)) {
                    $earlier[$field] = $start->toDateString();
                }
            }
            $loan->update($earlier + [
                'disbursement_date' => $start->toDateString(),
                'maturity_date' => $start->copy()->addMonths($loan->period)->toDateString(),
                'status' => 'active',
            ]);
            if (isset($earlier['application_date']) && $loan->loan_application_id) {
                LoanApplication::whereKey($loan->loan_application_id)->update(['submitted_at' => $start->copy()->setTimeFrom(now())]);
            }

            $txn = Transaction::where('member_id', $loan->member_id)->where('type', 'LOAN_DISBURSEMENT')
                ->where('description', "Disbursement of {$loan->loan_number}")->first();
            if ($txn) {
                $txn->forceFill(['created_at' => $start->copy()->setTimeFrom(now())])->save();
                JournalEntry::where('transaction_id', $txn->id)->update(['entry_date' => $start->toDateString()]);
            }
            $this->markOverdue($loan->organization_id, $loan->id);
            Audit::log($request, 'CHANGE_DISBURSEMENT_DATE', 'Loan', $loan->id, ['date' => $before], ['date' => $start->toDateString()]);

            return $loan->fresh();
        });
    }

    /**
     * Flag instalments whose due date has passed as overdue, and keep each
     * running loan's status in step: "overdue" while it has a late instalment,
     * back to "active" once the member has caught up.
     */
    public function markOverdue(string $orgId, ?string $loanId = null): void
    {
        $today = now()->toDateString();
        $loanIds = Loan::where('organization_id', $orgId)
            ->whereIn('status', ['active', 'disbursed', 'overdue'])
            ->when($loanId, fn ($q) => $q->whereKey($loanId))
            ->pluck('id');

        if ($loanIds->isEmpty()) {
            return;
        }

        LoanRepaymentSchedule::whereIn('loan_id', $loanIds)
            ->whereIn('status', ['pending', 'partial'])
            ->where('due_date', '<', $today)
            ->update(['status' => 'overdue']);

        $late = LoanRepaymentSchedule::whereIn('loan_id', $loanIds)
            ->where('status', 'overdue')
            ->distinct()->pluck('loan_id');

        Loan::whereIn('id', $late)->whereIn('status', ['active', 'disbursed'])->update(['status' => 'overdue']);
        Loan::whereIn('id', $loanIds->diff($late))->where('status', 'overdue')->update(['status' => 'active']);
    }

    public function repay(Request $request, string $id, array $data): LoanRepayment
    {
        return DB::transaction(function () use ($request, $id, $data) {
            /** @var Loan $loan */
            $loan = Loan::lockForUpdate()->findOrFail($id);
            $amount = (int) $data['amount'];

            if (! in_array($loan->status, ['active', 'disbursed', 'overdue', 'defaulted'], true)) {
                abort(422, "Loan {$loan->loan_number} is {$loan->status}; only running loans take repayments.");
            }
            if ($amount > $loan->outstanding_balance) {
                abort(422, 'Repayment is more than the outstanding balance of '.money($loan->outstanding_balance).'.');
            }

            // 0 = the member paid nothing this time: keep a line in the history, touch no balance or books
            if ($amount === 0) {
                $missed = LoanRepayment::create([
                    'organization_id' => $loan->organization_id,
                    'loan_id' => $loan->id,
                    'member_id' => $loan->member_id,
                    'total_paid' => 0,
                    'payment_date' => $data['date'] ?? now()->toDateString(),
                    'reference' => 'NO-PAYMENT',
                    'method' => $data['method'] ?? 'cash',
                ]);
                Audit::log($request, 'NO_REPAYMENT', 'Loan', $loan->id, null, ['date' => $missed->payment_date->toDateString()]);

                return $missed;
            }

            $alloc = $this->allocateToSchedule($loan, $amount);

            $reference = next_reference('TXN', Transaction::class, 'transaction_reference');
            $txn = Transaction::create([
                'organization_id' => $loan->organization_id,
                'member_id' => $loan->member_id,
                'transaction_reference' => $reference,
                'type' => 'LOAN_REPAYMENT',
                'amount' => $amount,
                'status' => 'successful',
                'description' => "Repayment for {$loan->loan_number}",
                'created_by' => $request->user()?->name,
            ]);

            $repayment = LoanRepayment::create([
                'organization_id' => $loan->organization_id,
                'loan_id' => $loan->id,
                'member_id' => $loan->member_id,
                'transaction_id' => $txn->id,
                'principal_paid' => $alloc['principal'],
                'interest_paid' => $alloc['interest'],
                'fee_paid' => $alloc['fee'],
                'penalty_paid' => $alloc['penalty'],
                'total_paid' => $amount,
                'payment_date' => $data['date'] ?? now()->toDateString(),
                'reference' => $reference,
                'method' => $data['method'] ?? 'cash',
            ]);

            $paid = $loan->amount_paid + $amount;
            $outstanding = max(0, $loan->total_amount - $paid);
            $loan->update([
                'amount_paid' => $paid,
                'outstanding_balance' => $outstanding,
                'status' => $outstanding === 0 ? 'completed' : $loan->status,
            ]);
            if ($outstanding > 0) {
                $this->markOverdue($loan->organization_id, $loan->id);
            }

            app(AccountingService::class)->post(
                $loan->organization_id, $reference, "Loan repayment {$loan->loan_number}",
                [
                    ['1010', $amount, 0],
                    ['1300', 0, $alloc['principal']],
                    ['4000', 0, $alloc['interest']],
                    ['4200', 0, $amount - $alloc['principal'] - $alloc['interest']],
                ], $txn->id,
            );

            Audit::log($request, 'REPAY', 'Loan', $loan->id, null, ['amount' => $amount, 'outstanding' => $outstanding]);

            return $repayment;
        });
    }

    /**
     * Spread an amount over the unpaid instalments, oldest first.
     *
     * @return array{penalty: int, interest: int, fee: int, principal: int}
     */
    private function allocateToSchedule(Loan $loan, int $amount): array
    {
        $remaining = $amount;
        $alloc = ['penalty' => 0, 'interest' => 0, 'fee' => 0, 'principal' => 0];

        $rows = $loan->schedule()->whereIn('status', ['pending', 'partial', 'overdue'])->orderBy('installment_number')->get();
        foreach ($rows as $row) {
            if ($remaining <= 0) {
                break;
            }
            $due = $row->total_due - $row->amount_paid;
            $pay = min($remaining, $due);
            $remaining -= $pay;
            $row->increment('amount_paid', $pay);
            $row->update(['status' => $row->amount_paid >= $row->total_due ? 'paid' : 'partial', 'paid_at' => $row->amount_paid >= $row->total_due ? now()->toDateString() : null]);

            $ratioBase = max(1, $row->total_due);
            $alloc['interest'] += (int) round($pay * $row->interest_due / $ratioBase);
            $alloc['fee'] += (int) round($pay * $row->fee_due / $ratioBase);
            $alloc['principal'] += (int) round($pay * $row->principal_due / $ratioBase);
        }

        return $alloc;
    }

    /**
     * Take back a repayment entered by mistake: the money lines in the books are
     * mirrored, and the loan's schedule and balances are rebuilt from the repayments
     * that remain. A "no payment" line is simply removed.
     */
    public function reverseRepayment(Request $request, string $repaymentId, ?string $reason = null): void
    {
        DB::transaction(function () use ($request, $repaymentId, $reason) {
            $repayment = LoanRepayment::findOrFail($repaymentId);
            $loan = Loan::lockForUpdate()->findOrFail($repayment->loan_id);

            if ($repayment->total_paid === 0) {
                $repayment->delete();
                Audit::log($request, 'REMOVE_NO_REPAYMENT', 'Loan', $loan->id, null, ['reason' => $reason]);

                return;
            }

            $txn = Transaction::lockForUpdate()->find($repayment->transaction_id);
            if (! $txn || $txn->status === 'reversed') {
                throw new RuntimeException('This repayment has already been reversed.');
            }

            $reference = next_reference('TXN', Transaction::class, 'transaction_reference');
            $reversal = Transaction::create([
                'organization_id' => $txn->organization_id,
                'member_id' => $txn->member_id,
                'transaction_reference' => $reference,
                'type' => 'REVERSAL',
                'amount' => -$txn->amount,
                'status' => 'successful',
                'description' => 'Reversal of '.$txn->transaction_reference.($reason ? " — {$reason}" : ''),
                'reversal_of' => $txn->id,
                'created_by' => $request->user()?->name,
            ]);
            $txn->update(['status' => 'reversed']);

            $accounting = app(AccountingService::class);
            JournalEntry::where('transaction_id', $txn->id)->with('lines.account')->get()
                ->each(fn (JournalEntry $entry) => $accounting->post(
                    $txn->organization_id,
                    $reference,
                    'Reversal of '.$entry->reference,
                    $entry->lines->map(fn ($line) => [$line->account->account_code, (int) $line->credit, (int) $line->debit])->all(),
                    $reversal->id,
                ));

            $repayment->delete();

            // rebuild the schedule from the repayments that remain, in the order they were entered
            $loan->schedule()->update(['amount_paid' => 0, 'status' => 'pending', 'paid_at' => null]);
            $paid = 0;
            foreach ($loan->repayments()->where('total_paid', '>', 0)->orderBy('created_at')->orderBy('id')->get() as $kept) {
                $alloc = $this->allocateToSchedule($loan, $kept->total_paid);
                $kept->update(['principal_paid' => $alloc['principal'], 'interest_paid' => $alloc['interest'], 'fee_paid' => $alloc['fee'], 'penalty_paid' => $alloc['penalty']]);
                $paid += $kept->total_paid;
            }
            $outstanding = max(0, $loan->total_amount - $paid);
            $loan->update([
                'amount_paid' => $paid,
                'outstanding_balance' => $outstanding,
                'status' => $outstanding === 0 ? 'completed' : ($loan->status === 'completed' ? 'active' : $loan->status),
            ]);
            if ($outstanding > 0) {
                $this->markOverdue($loan->organization_id, $loan->id);
            }

            Audit::log($request, 'REVERSE_REPAYMENT', 'Loan', $loan->id, ['amount' => $repayment->total_paid], ['reason' => $reason, 'outstanding' => $outstanding]);
        });
    }
}
