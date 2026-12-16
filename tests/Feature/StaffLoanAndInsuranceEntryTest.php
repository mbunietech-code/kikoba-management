<?php

namespace Tests\Feature;

use App\Models\InsuranceAccount;
use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\Member;
use App\Models\Organization;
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
        foreach (['insurance.view', 'insurance.manage', 'loans.view', 'loans.apply'] as $permission) {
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
}
