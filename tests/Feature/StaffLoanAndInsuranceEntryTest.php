<?php

namespace Tests\Feature;

use App\Models\InsuranceAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Loan;
use App\Models\LoanApplication;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Models\Organization;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StaffLoanAndInsuranceEntryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.key' => 'base64:MTIzNDU2Nzg5MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTI=']);
        $this->organization = Organization::create(['name' => 'Umoja Test', 'code' => 'TEST']);
        $this->member = Member::factory()->create(['organization_id' => $this->organization->id, 'full_name' => 'Amina Juma', 'status' => 'active']);
        $staff = User::factory()->create(['organization_id' => $this->organization->id]);
        foreach (['insurance.view', 'insurance.manage', 'loans.view', 'loans.apply', 'loans.reject', 'loans.approve', 'loans.disburse', 'loans.repay'] as $permission) {
            $staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($staff);
    }

    public function test_staff_register_a_member_for_cover_and_can_then_pick_them(): void
    {
        $this->get(route('admin.insurance.index'))->assertOk()->assertSee('Amina Juma');

        $data = ['member_id' => $this->member->id, 'plan_name' => 'Afya', 'monthly_contribution' => 5_000, 'coverage_amount' => 1_000_000, 'start_date' => now()->toDateString()];
        $this->post(route('admin.insurance.accounts.store'), $data)->assertSessionHasNoErrors();
        $this->post(route('admin.insurance.accounts.store'), $data)->assertSessionHas('toast_tone', 'error');

        $account = InsuranceAccount::sole();
        $this->post(route('admin.insurance.contribute'), ['insurance_account_id' => $account->id, 'amount' => 5_000, 'period' => now()->format('Y-m')])->assertSessionHasNoErrors();
        $this->assertSame(1, $account->contributions()->count());

        $this->delete(route('admin.insurance.accounts.destroy', $account));
        $this->post(route('admin.insurance.accounts.store'), $data)->assertSessionHasNoErrors();
        $this->assertSame('active', InsuranceAccount::sole()->status);
        $this->assertSame(1, $account->contributions()->count());
    }

    public function test_the_insurance_list_can_be_searched_by_name(): void
    {
        InsuranceAccount::create(['organization_id' => $this->organization->id, 'member_id' => $this->member->id, 'plan_name' => 'Afya', 'monthly_contribution' => 1, 'coverage_amount' => 1, 'status' => 'active', 'start_date' => now()->toDateString()]);

        $this->assertSame(1, $this->get(route('admin.insurance.index', ['q' => 'amina']))->viewData('accounts')->total());
        $this->assertSame(0, $this->get(route('admin.insurance.index', ['q' => 'zzz']))->viewData('accounts')->total());
    }

    public function test_staff_file_a_loan_application_for_a_member(): void
    {
        $product = LoanProduct::create(['organization_id' => $this->organization->id, 'name' => 'Biashara', 'minimum_amount' => 10_000, 'maximum_amount' => 500_000, 'interest_rate' => 10, 'interest_method' => 'flat', 'repayment_period' => 12, 'repayment_frequency' => 'monthly', 'processing_fee' => 0, 'insurance_fee' => 0, 'penalty_rate' => 0, 'minimum_savings' => 0, 'minimum_shares' => 0, 'required_guarantors' => 0, 'status' => 'active']);
        $data = ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 100_000, 'period' => 6, 'purpose' => 'Duka'];

        $this->get(route('admin.loans.index'))->assertOk()->assertSee('Amina Juma');
        $this->post(route('admin.loans.store'), [...$data, 'amount' => 900_000])->assertSessionHasErrors('amount');
        $this->post(route('admin.loans.store'), $data)->assertSessionHasNoErrors();
        $this->post(route('admin.loans.store'), $data)->assertSessionHas('toast_tone', 'error');

        $this->assertSame('submitted', Loan::sole()->status);
        $this->assertSame($this->member->id, Loan::sole()->member_id);
    }

    public function test_a_rate_given_on_the_application_is_used_instead_of_the_products(): void
    {
        $product = LoanProduct::create(['organization_id' => $this->organization->id, 'name' => 'Biashara', 'minimum_amount' => 10_000, 'maximum_amount' => 500_000, 'interest_rate' => 10, 'interest_method' => 'flat', 'repayment_period' => 12, 'repayment_frequency' => 'monthly', 'processing_fee' => 0, 'insurance_fee' => 0, 'penalty_rate' => 0, 'minimum_savings' => 0, 'minimum_shares' => 0, 'required_guarantors' => 0, 'status' => 'active']);
        $data = ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 120_000, 'period' => 6, 'purpose' => 'Duka'];

        $this->post(route('admin.loans.store'), [...$data, 'interest_rate' => 101])->assertSessionHasErrors('interest_rate');
        $this->post(route('admin.loans.store'), [...$data, 'interest_rate' => 24])->assertSessionHasNoErrors();

        // flat: 120,000 x 24% x 6/12
        $this->assertSame(14_400, Loan::sole()->interest_amount);
        $this->assertSame(24.0, Loan::sole()->interest_rate);
        $this->get(route('admin.loans.show', Loan::sole()))->assertOk()->assertSee('24% per year');
    }

    public function test_without_a_rate_the_products_rate_applies(): void
    {
        $product = LoanProduct::create(['organization_id' => $this->organization->id, 'name' => 'Biashara', 'minimum_amount' => 10_000, 'maximum_amount' => 500_000, 'interest_rate' => 10, 'interest_method' => 'flat', 'repayment_period' => 12, 'repayment_frequency' => 'monthly', 'processing_fee' => 0, 'insurance_fee' => 0, 'penalty_rate' => 0, 'minimum_savings' => 0, 'minimum_shares' => 0, 'required_guarantors' => 0, 'status' => 'active']);

        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 120_000, 'period' => 6, 'purpose' => 'Duka', 'interest_rate' => '']);

        $this->assertSame(6_000, Loan::sole()->interest_amount);
        $this->assertNull(Loan::sole()->interest_rate);
    }

    public function test_an_application_entered_by_mistake_can_be_edited_until_it_is_decided(): void
    {
        $product = $this->product();
        $other = Member::factory()->create(['organization_id' => $this->organization->id, 'status' => 'active']);
        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 100_000, 'period' => 6, 'purpose' => 'Duka']);
        $loan = Loan::sole();

        $this->get(route('admin.loans.show', $loan))->assertOk()->assertSee(route('admin.loans.update', $loan), false);
        $this->put(route('admin.loans.update', $loan), ['member_id' => $other->id, 'loan_product_id' => $product->id, 'amount' => 120_000, 'period' => 6, 'purpose' => 'Shamba', 'interest_rate' => 24])->assertSessionHasNoErrors();

        $loan->refresh();
        $this->assertSame($other->id, $loan->member_id);
        $this->assertSame(120_000, $loan->principal_amount);
        $this->assertSame(14_400, $loan->interest_amount);
        $this->assertSame(134_400, $loan->outstanding_balance);
        $this->assertSame(120_000, LoanApplication::sole()->requested_amount);

        $loan->update(['status' => 'approved']);
        $this->put(route('admin.loans.update', $loan), ['member_id' => $other->id, 'loan_product_id' => $product->id, 'amount' => 50_000, 'period' => 6, 'purpose' => 'x'])->assertSessionHas('toast_tone', 'error');
        $this->assertSame(120_000, $loan->fresh()->principal_amount);
    }

    public function test_a_loan_that_never_paid_out_can_be_deleted_but_a_running_one_cannot(): void
    {
        $product = $this->product();
        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 100_000, 'period' => 6, 'purpose' => 'Duka']);
        $loan = Loan::sole();
        $loan->update(['status' => 'rejected']);

        $this->delete(route('admin.loans.destroy', $loan))->assertRedirect(route('admin.loans.index'));
        $this->assertSame(0, Loan::count());
        $this->assertSame(0, LoanApplication::count());

        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 100_000, 'period' => 6, 'purpose' => 'Duka']);
        Loan::sole()->update(['status' => 'active', 'disbursement_date' => now()->toDateString()]);
        $this->delete(route('admin.loans.destroy', Loan::sole()))->assertSessionHas('toast_tone', 'error');
        $this->assertSame(1, Loan::count());
    }

    public function test_a_fixed_percentage_product_charges_that_percentage_of_the_whole_amount(): void
    {
        $product = $this->product();
        $product->update(['interest_method' => 'fixed', 'interest_rate' => 5, 'maximum_amount' => 10_000_000, 'repayment_period' => 60]);

        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 6_300_000, 'period' => 42, 'purpose' => 'Duka'])->assertSessionHasNoErrors();

        $this->assertSame(315_000, Loan::sole()->interest_amount);
        $this->assertSame(6_615_000, Loan::sole()->total_amount);
        $this->get(route('admin.loans.show', Loan::sole()))->assertOk()->assertSee('5% of the loan amount');
    }

    public function test_the_product_form_explains_the_rate_for_each_method(): void
    {
        Permission::findOrCreate('products.manage', 'web');
        auth()->user()->givePermissionTo('products.manage');

        $this->get(route('admin.products.create'))->assertOk()
            ->assertSee('Charged once on the whole amount')->assertSee('Interest (% of the loan amount)', false);
    }

    public function test_a_loan_can_be_paid_out_on_an_earlier_date_and_the_date_corrected_later(): void
    {
        $product = $this->product();
        $applied = now()->subDays(40)->toDateString();
        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 120_000, 'period' => 6, 'purpose' => 'Duka', 'application_date' => $applied])->assertSessionHasNoErrors();
        $loan = Loan::sole();
        $this->assertSame($applied, $loan->application_date->toDateString());
        $this->post(route('admin.loans.approve', $loan));

        $this->post(route('admin.loans.disburse', $loan), ['disbursement_date' => now()->addDay()->toDateString()])->assertSessionHasErrors('disbursement_date');
        $this->post(route('admin.loans.disburse', $loan), ['disbursement_date' => now()->subDays(60)->toDateString()])->assertSessionHasErrors('disbursement_date');

        $paidOut = now()->subDays(35)->toDateString();
        $this->post(route('admin.loans.disburse', $loan), ['disbursement_date' => $paidOut])->assertSessionHasNoErrors();

        $loan->refresh();
        $this->assertSame($paidOut, $loan->disbursement_date->toDateString());
        $this->assertSame(now()->subDays(35)->addMonths(6)->toDateString(), $loan->maturity_date->toDateString());
        $this->assertSame(now()->subDays(35)->addMonth()->toDateString(), $loan->schedule()->orderBy('installment_number')->first()->due_date->toDateString());
        $this->assertSame($paidOut, JournalEntry::whereHas('lines')->latest('entry_date')->first()->entry_date->toDateString());

        $corrected = now()->subDays(10)->toDateString();
        $this->put(route('admin.loans.redate', $loan), ['disbursement_date' => $corrected])->assertSessionHasNoErrors();
        $this->assertSame($corrected, $loan->fresh()->disbursement_date->toDateString());
        $this->assertSame('active', $loan->fresh()->status);

        $this->post(route('admin.loans.repay', $loan), ['amount' => 10_000, 'method' => 'cash', 'date' => now()->subDays(5)->toDateString()])->assertSessionHasNoErrors();
        $this->put(route('admin.loans.redate', $loan), ['disbursement_date' => now()->subDays(2)->toDateString()])->assertSessionHas('toast_tone', 'error');
        $this->assertSame($corrected, $loan->fresh()->disbursement_date->toDateString());

        // an earlier date is fine even though a repayment exists, and the repayment is untouched
        $this->put(route('admin.loans.redate', $loan), ['disbursement_date' => $paidOut])->assertSessionHasNoErrors();
        $this->assertSame($paidOut, $loan->fresh()->disbursement_date->toDateString());
        $this->assertSame(10_000, $loan->fresh()->amount_paid);

        // earlier than the application: the application and approval dates follow it back
        $longAgo = now()->subDays(90)->toDateString();
        $this->put(route('admin.loans.redate', $loan), ['disbursement_date' => $longAgo])->assertSessionHasNoErrors();
        $this->assertSame($longAgo, $loan->fresh()->application_date->toDateString());
        $this->assertSame($longAgo, $loan->fresh()->approval_date->toDateString());
        $this->assertSame($longAgo, LoanApplication::sole()->submitted_at->toDateString());
        $this->assertSame(1, $loan->repayments()->count());
    }

    public function test_unpaid_months_roll_into_the_amount_due_now(): void
    {
        $product = $this->product();
        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 120_000, 'period' => 6, 'purpose' => 'Duka', 'application_date' => now()->subDays(80)->toDateString()]);
        $loan = Loan::sole();
        $this->post(route('admin.loans.approve', $loan));
        // paid out 75 days ago: instalments 1 and 2 are past due, the third is not yet
        $this->post(route('admin.loans.disburse', $loan), ['disbursement_date' => now()->subDays(75)->toDateString()])->assertSessionHasNoErrors();

        $loan = $loan->fresh(['schedule']);
        $this->assertSame(42_000, $loan->amountDueNow());
        $this->assertSame(42_000, $loan->amountInArrears());
        $this->get(route('admin.loans.show', $loan))->assertOk()->assertSee('42,000')->assertSee('Includes');

        // paying one instalment leaves one month still owed
        $this->post(route('admin.loans.repay', $loan), ['amount' => 21_000, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame(21_000, $loan->fresh(['schedule'])->amountDueNow());

        // paying more than is due moves ahead and nothing is owed now
        $this->post(route('admin.loans.repay', $loan), ['amount' => 30_000, 'method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame(0, $loan->fresh(['schedule'])->amountDueNow());
    }

    public function test_zero_records_a_month_without_payment_and_changes_nothing(): void
    {
        $product = $this->product();
        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 120_000, 'period' => 6, 'purpose' => 'Duka', 'application_date' => now()->subDays(45)->toDateString()]);
        $loan = Loan::sole();
        $this->post(route('admin.loans.approve', $loan));
        $this->post(route('admin.loans.disburse', $loan), ['disbursement_date' => now()->subDays(40)->toDateString()]);
        $before = [$loan->fresh()->outstanding_balance, Transaction::count(), JournalEntry::count()];

        $this->post(route('admin.loans.repay', $loan), ['amount' => 0, 'method' => 'cash', 'date' => now()->subDays(10)->toDateString()])->assertSessionHasNoErrors();

        $this->assertSame(1, $loan->repayments()->count());
        $this->assertSame(0, $loan->repayments()->first()->total_paid);
        $this->assertSame($before, [$loan->fresh()->outstanding_balance, Transaction::count(), JournalEntry::count()]);
        $this->assertSame(0, $loan->fresh()->amount_paid);
        $this->post(route('admin.loans.repay', $loan), ['amount' => -5])->assertSessionHasErrors('amount');
        $this->put(route('admin.loans.redate', $loan), ['disbursement_date' => now()->subDays(5)->toDateString()])->assertSessionHasNoErrors();
    }

    public function test_a_mistaken_repayment_can_be_reversed_and_the_loan_recalculated(): void
    {
        $product = $this->product();
        $this->post(route('admin.loans.store'), ['member_id' => $this->member->id, 'loan_product_id' => $product->id, 'amount' => 120_000, 'period' => 6, 'purpose' => 'Duka', 'application_date' => now()->subDays(80)->toDateString()]);
        $loan = Loan::sole();
        $this->post(route('admin.loans.approve', $loan));
        $this->post(route('admin.loans.disburse', $loan), ['disbursement_date' => now()->subDays(75)->toDateString()]);

        $this->post(route('admin.loans.repay', $loan), ['amount' => 21_000, 'method' => 'cash']);
        $this->post(route('admin.loans.repay', $loan), ['amount' => 100_000, 'method' => 'cash']);
        $mistake = $loan->repayments()->where('total_paid', 100_000)->sole();
        $this->assertSame(121_000, $loan->fresh()->amount_paid);

        $this->post(route('admin.loans.repayments.reverse', [$loan, $mistake]), ['reason' => 'Typo'])->assertSessionHasNoErrors();

        $loan = $loan->fresh(['schedule']);
        $this->assertSame(21_000, $loan->amount_paid);
        $this->assertSame($loan->total_amount - 21_000, $loan->outstanding_balance);
        $this->assertSame(1, $loan->repayments()->count());
        $this->assertSame(1, $loan->schedule->where('status', 'paid')->count());
        $this->assertSame('reversed', Transaction::find($mistake->transaction_id)->status);
        $this->assertSame(0, (int) JournalLine::sum('debit') - (int) JournalLine::sum('credit'));

        // a second attempt on the same line is not possible
        $this->post(route('admin.loans.repayments.reverse', [$loan, $mistake]), ['reason' => 'again'])->assertNotFound();
        $this->get(route('admin.loans.show', ['loan' => $loan, 'tab' => 'repayments']))->assertOk();
    }

    private function product(): LoanProduct
    {
        return LoanProduct::create(['organization_id' => $this->organization->id, 'name' => 'Biashara', 'minimum_amount' => 10_000, 'maximum_amount' => 500_000, 'interest_rate' => 10, 'interest_method' => 'flat', 'repayment_period' => 12, 'repayment_frequency' => 'monthly', 'processing_fee' => 0, 'insurance_fee' => 0, 'penalty_rate' => 0, 'minimum_savings' => 0, 'minimum_shares' => 0, 'required_guarantors' => 0, 'status' => 'active']);
    }
}
