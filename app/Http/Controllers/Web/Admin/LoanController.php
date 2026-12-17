<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Loan;
use App\Models\LoanApplication;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Services\LoanService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LoanController extends Controller
{
    private const TABS = [
        'applications' => ['draft', 'submitted', 'under_review'],
        'active' => ['approved', 'disbursed', 'active'],
        'overdue' => ['overdue', 'defaulted'],
        'completed' => ['completed', 'rejected', 'cancelled'],
    ];

    public function __construct(private readonly LoanService $loans) {}

    public function index(Request $request)
    {
        $orgId = app('kikoba.org')->id;
        $this->loans->markOverdue($orgId);
        $tab = $request->get('tab', 'all');
        $loans = Loan::where('organization_id', $orgId)->with('member', 'product')
            ->withMin(['schedule as next_due_date' => fn ($q) => $q->where('status', '!=', 'paid')], 'due_date')
            ->when(isset(self::TABS[$tab]), fn ($q) => $q->whereIn('status', self::TABS[$tab]))
            ->when($request->q, fn ($q, $s) => $q->where(fn ($w) => $w->where('loan_number', 'like', "%$s%")
                ->orWhere('purpose', 'like', "%$s%")
                ->orWhereHas('member', fn ($m) => $m->where('full_name', 'like', "%$s%")->orWhere('member_number', 'like', "%$s%"))))
            ->latest('application_date')->paginate(15)->withQueryString();

        $summary = [
            'disbursed' => (int) Loan::where('organization_id', $orgId)->whereNotNull('disbursement_date')->sum('principal_amount'),
            'outstanding' => (int) Loan::where('organization_id', $orgId)->sum('outstanding_balance'),
            'overdue' => (int) Loan::where('organization_id', $orgId)->whereIn('status', ['overdue', 'defaulted'])->sum('outstanding_balance'),
            'byStatus' => Loan::where('organization_id', $orgId)->selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
        ];

        $members = Member::where('organization_id', $orgId)->where('status', 'active')->orderBy('full_name')->get(['id', 'full_name', 'member_number']);
        $products = LoanProduct::where('organization_id', $orgId)->where('status', 'active')->orderBy('name')->get();

        return view('admin.loans.index', compact('loans', 'summary', 'tab', 'members', 'products'));
    }

    /** @return array{member_id:string, loan_product_id:string, amount:int, period:int, purpose:string, interest_rate:float|string|null} */
    private function validatedApplication(Request $request): array
    {
        $orgId = app('kikoba.org')->id;
        $product = LoanProduct::where('organization_id', $orgId)->where('status', 'active')->find($request->input('loan_product_id'));

        return $request->validate([
            'member_id' => ['required', Rule::exists('members', 'id')->where('organization_id', $orgId)->where('status', 'active')->whereNull('deleted_at')],
            'loan_product_id' => ['required', Rule::in([$product?->id])],
            'amount' => ['required', 'integer', 'min:'.($product->minimum_amount ?? 1), 'max:'.($product->maximum_amount ?? 0)],
            'period' => ['required', 'integer', 'min:1', 'max:'.($product->repayment_period ?? 1)],
            'purpose' => ['required', 'string', 'max:255'],
            'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'application_date' => ['nullable', 'date', 'before_or_equal:today'],
        ]);
    }

    /** Staff file an application on a member's behalf; it then waits for approval like any other. */
    public function store(Request $request)
    {
        $data = $this->validatedApplication($request);
        if (Loan::where('member_id', $data['member_id'])->whereIn('status', self::TABS['applications'])->exists()) {
            return back()->withInput()->with('toast', t('loans.alreadyPending'))->with('toast_tone', 'error');
        }
        $loan = DB::transaction(fn () => $this->loans->submitApplication($request, $this->loans->apply($request, $data)));

        return redirect()->route('admin.loans.show', $loan)->with('toast', t('loans.applicationRecorded'));
    }

    public function show(Request $request, Loan $loan)
    {
        $this->loans->markOverdue($loan->organization_id, $loan->id);
        $loan->refresh()->load('member', 'product', 'schedule', 'repayments', 'guarantors.guarantorMember');
        $tab = $request->get('tab', 'overview');

        $members = $products = collect();
        if (in_array($loan->status, self::TABS['applications'], true) && $request->user()->can('loans.apply')) {
            $orgId = $loan->organization_id;
            $members = Member::where('organization_id', $orgId)->where('status', 'active')->orderBy('full_name')->get(['id', 'full_name', 'member_number']);
            $products = LoanProduct::where('organization_id', $orgId)->where(fn ($q) => $q->where('status', 'active')->orWhere('id', $loan->loan_product_id))->orderBy('name')->get();
        }

        return view('admin.loans.show', compact('loan', 'tab', 'members', 'products'));
    }

    /** Correct an application that has not been decided yet. */
    public function update(Request $request, Loan $loan)
    {
        if (! in_array($loan->status, self::TABS['applications'], true)) {
            return back()->with('toast', t('loans.notEditable'))->with('toast_tone', 'error');
        }
        $data = $this->validatedApplication($request);
        if (Loan::where('member_id', $data['member_id'])->where('id', '!=', $loan->id)->whereIn('status', self::TABS['applications'])->exists()) {
            return back()->withInput()->with('toast', t('loans.alreadyPending'))->with('toast_tone', 'error');
        }
        $this->loans->reviseApplication($request, $loan, $data);

        return back()->with('toast', t('loans.applicationUpdated'));
    }

    /** Remove a loan that never paid out, e.g. one entered by mistake. */
    public function destroy(Request $request, Loan $loan)
    {
        $neverPaidOut = $loan->disbursement_date === null && $loan->amount_paid === 0
            && in_array($loan->status, [...self::TABS['applications'], 'approved', 'rejected', 'cancelled'], true)
            && ! $loan->schedule()->exists() && ! $loan->repayments()->exists();
        if (! $neverPaidOut) {
            return back()->with('toast', t('loans.cannotDelete'))->with('toast_tone', 'error');
        }
        DB::transaction(function () use ($request, $loan) {
            Audit::log($request, 'DELETE_LOAN', 'Loan', $loan->id, ['loan_number' => $loan->loan_number, 'status' => $loan->status, 'amount' => $loan->principal_amount], null);
            $loan->guarantors()->delete();
            $application = $loan->loan_application_id;
            $loan->delete();
            if ($application) {
                LoanApplication::whereKey($application)->delete();
            }
        });

        return redirect()->route('admin.loans.index')->with('toast', t('common.deleted'));
    }

    public function approve(Request $request, Loan $loan)
    {
        if (! in_array($loan->status, self::TABS['applications'], true)) {
            return back()->with('toast', t('loans.notAwaitingDecision'))->with('toast_tone', 'error');
        }
        $loan->update(['status' => 'approved', 'approval_date' => now()->toDateString()]);
        Audit::log($request, 'APPROVE_LOAN', 'Loan', $loan->id, ['status' => $loan->getOriginal('status')], ['status' => 'approved']);

        return back()->with('toast', t('common.approve').' ✓');
    }

    public function reject(Request $request, Loan $loan)
    {
        if (! in_array($loan->status, [...self::TABS['applications'], 'approved'], true)) {
            return back()->with('toast', t('loans.notAwaitingDecision'))->with('toast_tone', 'error');
        }
        $loan->update(['status' => 'rejected']);
        Audit::log($request, 'REJECT_LOAN', 'Loan', $loan->id);

        return back()->with('toast', t('common.reject').' ✓');
    }

    public function disburse(Request $request, Loan $loan)
    {
        $data = $request->validate([
            'disbursement_date' => ['nullable', 'date', 'before_or_equal:today', 'after_or_equal:'.($loan->application_date?->toDateString() ?? '1970-01-01')],
        ]);
        try {
            $this->loans->disburse($request, $loan->id, $data['disbursement_date'] ?? null);
        } catch (\Throwable $e) {
            return back()->with('toast', $e->getMessage())->with('toast_tone', 'error');
        }

        return back()->with('toast', t('loans.disburse').' ✓');
    }

    public function redate(Request $request, Loan $loan)
    {
        $data = $request->validate([
            'disbursement_date' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:2000-01-01'],
        ]);
        try {
            $this->loans->changeDisbursementDate($request, $loan->id, $data['disbursement_date']);
        } catch (\RuntimeException $e) {
            return back()->with('toast', $e->getMessage())->with('toast_tone', 'error');
        }

        return back()->with('toast', t('loans.dateChanged'));
    }

    public function repay(Request $request, Loan $loan)
    {
        if (! in_array($loan->status, ['active', 'disbursed', 'overdue', 'defaulted'], true)) {
            return back()->with('toast', t('loans.notRepayable'))->with('toast_tone', 'error');
        }
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:0', 'max:'.$loan->outstanding_balance],
            'method' => ['nullable', 'in:mobile_money,bank,card,cash,manual'],
            'date' => ['nullable', 'date', 'before_or_equal:today'],
        ]);
        $this->loans->repay($request, $loan->id, $data);

        return back()->with('toast', t('loans.recordRepayment').' ✓');
    }

    public function reverseRepayment(Request $request, Loan $loan, string $repayment)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $line = $loan->repayments()->findOrFail($repayment);
        try {
            $this->loans->reverseRepayment($request, $line->id, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->with('toast', $e->getMessage())->with('toast_tone', 'error');
        }

        return back()->with('toast', t('loans.repaymentReversed'));
    }

    public function cancel(Request $request, Loan $loan)
    {
        if (in_array($loan->status, ['active', 'overdue', 'completed', 'defaulted'])) {
            return back()->with('toast', 'Disbursed loan cannot be cancelled')->with('toast_tone', 'error');
        }
        $loan->update(['status' => 'cancelled']);
        Audit::log($request, 'CANCEL_LOAN', 'Loan', $loan->id);

        return redirect()->route('admin.loans.index')->with('toast', t('common.deleted'));
    }
}
