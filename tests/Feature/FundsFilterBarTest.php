<?php

namespace Tests\Feature;

use App\Enums\FundGeneralStatus;
use App\Enums\FundPaymentStatus;
use App\Enums\RoscaAllocationMethod;
use App\Enums\UserType;
use App\Filament\Resources\LoanFundLoanPayments\Pages\ListLoanFundLoanPayments;
use App\Filament\Resources\LoanFundLoans\Pages\ListLoanFundLoans;
use App\Filament\Resources\LoanFundMemberPayments\Pages\ListLoanFundMemberPayments;
use App\Filament\Resources\LoanFundMembers\Pages\ListLoanFundMembers;
use App\Filament\Resources\LoanFunds\Pages\ListLoanFunds;
use App\Filament\Resources\RoscaFundMembers\Pages\ListRoscaFundMembers;
use App\Filament\Resources\RoscaFundPayments\Pages\ListRoscaFundPayments;
use App\Filament\Resources\RoscaFunds\Pages\ListRoscaFunds;
use App\Models\LoanFund;
use App\Models\LoanFundLoan;
use App\Models\LoanFundLoanPayment;
use App\Models\LoanFundMember;
use App\Models\LoanFundMemberPayment;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\Financial\Funds\FundFilterOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class FundsFilterBarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('sqlite', config('database.default'));
        $this->artisan('migrate')->assertExitCode(0);

        $this->actingAs(User::create([
            'name' => 'Funds Filter Admin',
            'email' => 'funds-filter@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
        ]));
    }

    public function test_loan_funds_five_pages_render_and_filter_via_central_filter_bar(): void
    {
        $fundActive = LoanFund::create([
            'fund_name' => 'صندوق سلفني الأول',
            'target_amount' => 10000,
            'max_loan_limit' => 5000,
            'status' => FundGeneralStatus::ACTIVE,
        ]);

        $fundCompleted = LoanFund::create([
            'fund_name' => 'صندوق سلفني المكتمل',
            'target_amount' => 20000,
            'max_loan_limit' => 8000,
            'status' => FundGeneralStatus::COMPLETED,
        ]);

        $memberA = LoanFundMember::create([
            'loan_fund_id' => $fundActive->id,
            'full_name' => 'أحمد علي',
            'phone' => '0501111111',
            'monthly_installment' => 500,
            'installments_count' => 12,
            'payment_status' => FundPaymentStatus::PAID,
        ]);

        $memberB = LoanFundMember::create([
            'loan_fund_id' => $fundCompleted->id,
            'full_name' => 'سعيد خالد',
            'phone' => '0502222222',
            'monthly_installment' => 500,
            'installments_count' => 12,
            'payment_status' => FundPaymentStatus::UNPAID,
        ]);

        $mpA = LoanFundMemberPayment::create([
            'loan_fund_id' => $fundActive->id,
            'loan_fund_member_id' => $memberA->id,
            'payment_date' => '2026-02-10',
            'period_month' => '2026-02-01',
            'amount' => 500,
            'payment_method' => 'cash',
            'payment_status' => FundPaymentStatus::PAID,
        ]);

        $mpB = LoanFundMemberPayment::create([
            'loan_fund_id' => $fundCompleted->id,
            'loan_fund_member_id' => $memberB->id,
            'payment_date' => '2026-03-15',
            'period_month' => '2026-03-01',
            'amount' => 500,
            'payment_method' => 'bank_transfer',
            'payment_status' => FundPaymentStatus::PARTIAL,
        ]);

        $loanA = LoanFundLoan::create([
            'loan_fund_id' => $fundActive->id,
            'loan_fund_member_id' => $memberA->id,
            'loan_amount' => 3000,
            'loan_date' => '2026-02-01',
            'installments_count' => 6,
            'status' => 'active',
            'is_closed' => false,
        ]);

        $loanB = LoanFundLoan::create([
            'loan_fund_id' => $fundCompleted->id,
            'loan_fund_member_id' => $memberB->id,
            'loan_amount' => 2000,
            'loan_date' => '2026-02-05',
            'installments_count' => 4,
            'status' => 'completed',
            'is_closed' => true,
        ]);

        $lpA = LoanFundLoanPayment::create([
            'loan_fund_loan_id' => $loanA->id,
            'loan_fund_member_id' => $memberA->id,
            'installment_date' => '2026-02-20',
            'scheduled_amount' => 500,
            'collected_amount' => 500,
            'is_closed' => false,
        ]);

        $lpB = LoanFundLoanPayment::create([
            'loan_fund_loan_id' => $loanB->id,
            'loan_fund_member_id' => $memberB->id,
            'installment_date' => '2026-04-20',
            'scheduled_amount' => 2000,
            'collected_amount' => 2000,
            'is_closed' => true,
        ]);

        // 1. LoanFunds
        Livewire::test(ListLoanFunds::class)
            ->assertCanSeeTableRecords([$fundActive, $fundCompleted])
            ->set('status', [FundGeneralStatus::ACTIVE->value])
            ->assertCanSeeTableRecords([$fundActive])
            ->assertCanNotSeeTableRecords([$fundCompleted])
            ->call('resetFilters')
            ->assertCanSeeTableRecords([$fundActive, $fundCompleted]);

        // 2. LoanFundMembers
        Livewire::test(ListLoanFundMembers::class)
            ->assertCanSeeTableRecords([$memberA, $memberB])
            ->set('loanFundId', [$fundActive->id])
            ->assertCanSeeTableRecords([$memberA])
            ->assertCanNotSeeTableRecords([$memberB])
            ->call('resetFilters')
            ->set('memberId', [$memberB->id])
            ->assertCanSeeTableRecords([$memberB])
            ->assertCanNotSeeTableRecords([$memberA]);

        // 3. LoanFundMemberPayments
        Livewire::test(ListLoanFundMemberPayments::class)
            ->assertCanSeeTableRecords([$mpA, $mpB])
            ->set('paymentMethod', ['bank_transfer'])
            ->assertCanSeeTableRecords([$mpB])
            ->assertCanNotSeeTableRecords([$mpA])
            ->call('resetFilters')
            ->set('dateFrom', '2026-03-01')
            ->assertCanSeeTableRecords([$mpB])
            ->assertCanNotSeeTableRecords([$mpA]);

        // 4. LoanFundLoans
        Livewire::test(ListLoanFundLoans::class)
            ->assertCanSeeTableRecords([$loanA, $loanB])
            ->set('closureStatus', 'open')
            ->assertCanSeeTableRecords([$loanA])
            ->assertCanNotSeeTableRecords([$loanB]);

        // 5. LoanFundLoanPayments
        Livewire::test(ListLoanFundLoanPayments::class)
            ->assertCanSeeTableRecords([$lpA, $lpB])
            ->set('loanFundId', [$fundActive->id])
            ->assertCanSeeTableRecords([$lpA])
            ->assertCanNotSeeTableRecords([$lpB])
            ->call('resetFilters')
            ->set('loanId', [$loanB->id])
            ->assertCanSeeTableRecords([$lpB])
            ->assertCanNotSeeTableRecords([$lpA])
            ->call('resetFilters')
            ->set('dateFrom', '2026-04-01')
            ->assertCanSeeTableRecords([$lpB])
            ->assertCanNotSeeTableRecords([$lpA]);
    }

    public function test_rosca_funds_three_pages_render_and_filter_via_central_filter_bar(): void
    {
        $roscaA = RoscaFund::create([
            'fund_name' => 'جمعية الموظفين الأولى',
            'start_date' => '2026-01-01',
            'members_count' => 6,
            'monthly_installment' => 1000,
            'allocation_method' => RoscaAllocationMethod::LOTTERY,
            'status' => 'active',
        ]);

        $roscaB = RoscaFund::create([
            'fund_name' => 'جمعية التوفير الثانية',
            'start_date' => '2026-06-01',
            'members_count' => 10,
            'monthly_installment' => 500,
            'allocation_method' => RoscaAllocationMethod::CONSENSUS,
            'status' => 'completed',
        ]);

        $rmA = RoscaFundMember::create([
            'rosca_fund_id' => $roscaA->id,
            'full_name' => 'فهد العتيبي',
            'turn_order' => 1,
            'payout_month' => '2026-02-01',
            'monthly_installment' => 1000,
            'installments_count' => 6,
            'status' => 'active',
        ]);

        DB::table('rosca_fund_members')->where('id', $rmA->id)->update(['has_received_payout' => true]);
        $rmA->refresh();

        $rmB = RoscaFundMember::create([
            'rosca_fund_id' => $roscaB->id,
            'full_name' => 'ناصر القحطاني',
            'turn_order' => 2,
            'payout_month' => '2026-08-01',
            'monthly_installment' => 500,
            'installments_count' => 10,
            'has_received_payout' => false,
            'status' => 'active',
        ]);
        DB::table('rosca_fund_members')
            ->where('id', $rmB->id)
            ->update(['status' => 'dropped']);
        $rmB->refresh();

        $rpA = RoscaFundPayment::create([
            'rosca_fund_id' => $roscaA->id,
            'rosca_fund_member_id' => $rmA->id,
            'period_month' => '2026-01-31',
            'scheduled_amount' => 1000,
            'paid_amount' => 1000,
            'is_bond_closed' => true,
        ]);

        $rpB = RoscaFundPayment::create([
            'rosca_fund_id' => $roscaB->id,
            'rosca_fund_member_id' => $rmB->id,
            'period_month' => '2026-07-01',
            'scheduled_amount' => 500,
            'paid_amount' => 0,
            'is_bond_closed' => false,
        ]);

        // Verify month option rules: "All" starts at January; specific fund starts at its start_date month.
        $allPaymentMonths = FundFilterOptions::roscaMonths(null, FundFilterOptions::ROSCA_MONTH_CONTEXT_PAYMENTS);
        $this->assertSame('2026-01', array_key_first($allPaymentMonths));
        $this->assertArrayHasKey('2026-12', $allPaymentMonths);

        $roscaBMonths = FundFilterOptions::roscaMonths([$roscaB->id], FundFilterOptions::ROSCA_MONTH_CONTEXT_PAYMENTS);
        $this->assertSame('2026-06', array_key_first($roscaBMonths));
        $this->assertArrayNotHasKey('2026-05', $roscaBMonths);

        // 6. RoscaFunds
        Livewire::test(ListRoscaFunds::class)
            ->assertCanSeeTableRecords([$roscaA, $roscaB])
            ->set('allocationMethod', [RoscaAllocationMethod::LOTTERY->value])
            ->assertCanSeeTableRecords([$roscaA])
            ->assertCanNotSeeTableRecords([$roscaB])
            ->call('resetFilters')
            ->set('periodMonth', '2026-06')
            ->assertCanSeeTableRecords([$roscaB])
            ->assertCanNotSeeTableRecords([$roscaA])
            ->call('resetFilters')
            ->set('periodMonth', '2026-01')
            ->set('roscaFundId', [$roscaB->id])
            ->assertSet('periodMonth', null)
            ->assertCanSeeTableRecords([$roscaB]);

        // 7. RoscaFundMembers
        Livewire::test(ListRoscaFundMembers::class)
            ->assertCanSeeTableRecords([$rmA, $rmB])
            ->set('payoutStatus', 'received')
            ->assertCanSeeTableRecords([$rmA])
            ->assertCanNotSeeTableRecords([$rmB])
            ->call('resetFilters')
            ->set('memberId', [$rmA->id])
            ->assertCanSeeTableRecords([$rmA])
            ->assertCanNotSeeTableRecords([$rmB])
            ->call('resetFilters')
            ->set('status', ['dropped'])
            ->assertCanSeeTableRecords([$rmB])
            ->assertCanNotSeeTableRecords([$rmA])
            ->call('resetFilters')
            ->set('periodMonth', '2026-08')
            ->assertCanSeeTableRecords([$rmB])
            ->assertCanNotSeeTableRecords([$rmA])
            ->set('periodMonth', '2026-02')
            ->set('roscaFundId', [$roscaB->id])
            ->assertSet('periodMonth', null)
            ->assertCanSeeTableRecords([$rmB]);

        // 8. RoscaFundPayments
        Livewire::test(ListRoscaFundPayments::class)
            ->assertCanSeeTableRecords([$rpA, $rpB])
            ->set('closureStatus', 'closed')
            ->assertCanSeeTableRecords([$rpA])
            ->assertCanNotSeeTableRecords([$rpB])
            ->call('resetFilters')
            ->set('periodMonth', '2026-01')
            ->assertCanSeeTableRecords([$rpA])
            ->assertCanNotSeeTableRecords([$rpB])
            ->set('periodMonth', '2026-07')
            ->assertCanSeeTableRecords([$rpB])
            ->assertCanNotSeeTableRecords([$rpA])
            ->set('periodMonth', '2026-01')
            ->set('roscaFundId', [$roscaB->id])
            ->assertSet('periodMonth', null)
            ->set('periodMonth', '2026-02')
            ->assertSet('periodMonth', null)
            ->set('periodMonth', 'invalid-month')
            ->assertSet('periodMonth', null)
            ->assertCanSeeTableRecords([$rpB]);
    }

    public function test_rosca_member_and_payment_pages_reset_member_filter_when_fund_changes(): void
    {
        $roscaA = RoscaFund::create([
            'fund_name' => 'جمعية اختبار الفلتر الأولى',
            'start_date' => '2026-01-01',
            'members_count' => 6,
            'monthly_installment' => 1000,
            'allocation_method' => RoscaAllocationMethod::LOTTERY,
            'status' => 'active',
        ]);

        $roscaB = RoscaFund::create([
            'fund_name' => 'جمعية اختبار الفلتر الثانية',
            'start_date' => '2026-06-01',
            'members_count' => 10,
            'monthly_installment' => 500,
            'allocation_method' => RoscaAllocationMethod::CONSENSUS,
            'status' => 'active',
        ]);

        $rmA = RoscaFundMember::create([
            'rosca_fund_id' => $roscaA->id,
            'full_name' => 'عضو الجمعية الأولى',
            'turn_order' => 1,
            'payout_month' => '2026-02-01',
            'monthly_installment' => 1000,
            'installments_count' => 6,
            'status' => 'active',
        ]);

        $rmB = RoscaFundMember::create([
            'rosca_fund_id' => $roscaB->id,
            'full_name' => 'عضو الجمعية الثانية',
            'turn_order' => 1,
            'payout_month' => '2026-08-01',
            'monthly_installment' => 500,
            'installments_count' => 10,
            'status' => 'active',
        ]);

        $rpA = RoscaFundPayment::create([
            'rosca_fund_id' => $roscaA->id,
            'rosca_fund_member_id' => $rmA->id,
            'period_month' => '2026-01-31',
            'scheduled_amount' => 1000,
            'paid_amount' => 1000,
            'is_bond_closed' => true,
        ]);

        $rpB = RoscaFundPayment::create([
            'rosca_fund_id' => $roscaB->id,
            'rosca_fund_member_id' => $rmB->id,
            'period_month' => '2026-07-01',
            'scheduled_amount' => 500,
            'paid_amount' => 0,
            'is_bond_closed' => false,
        ]);

        Livewire::test(ListRoscaFundMembers::class)
            ->set('roscaFundId', [$roscaA->id])
            ->set('memberId', [$rmA->id])
            ->assertCanSeeTableRecords([$rmA])
            ->assertCanNotSeeTableRecords([$rmB])
            ->set('roscaFundId', [$roscaB->id])
            ->assertSet('memberId', [])
            ->assertCanSeeTableRecords([$rmB])
            ->assertCanNotSeeTableRecords([$rmA]);

        Livewire::test(ListRoscaFundPayments::class)
            ->set('roscaFundId', [$roscaA->id])
            ->set('memberId', [$rmA->id])
            ->assertCanSeeTableRecords([$rpA])
            ->assertCanNotSeeTableRecords([$rpB])
            ->set('roscaFundId', [$roscaB->id])
            ->assertSet('memberId', [])
            ->assertCanSeeTableRecords([$rpB])
            ->assertCanNotSeeTableRecords([$rpA]);
    }

    public function test_rosca_fund_start_date_is_locked_once_members_exist(): void
    {
        $fund = RoscaFund::create([
            'fund_name' => 'جمعية اختبار القفل',
            'start_date' => '2026-01-01',
            'members_count' => 6,
            'monthly_installment' => 1000,
            'allocation_method' => RoscaAllocationMethod::CONSENSUS,
            'status' => 'active',
        ]);

        // Editable while no members exist; end_date recalculates to end of last cycle month
        $fund->update(['start_date' => '2026-02-01']);
        $this->assertSame('2026-02-01', $fund->fresh()->start_date?->toDateString());
        $this->assertSame('2026-07-31', $fund->fresh()->end_date?->toDateString());

        $fund->update(['members_count' => 10]);
        $this->assertSame('2026-11-30', $fund->fresh()->end_date?->toDateString());
        $this->assertSame('2026-12-31', RoscaFund::calculateEndDate('2026-12-28', 1));

        RoscaFundMember::create([
            'rosca_fund_id' => $fund->id,
            'full_name' => 'عضو مسجل',
            'turn_order' => 1,
            'payout_month' => '2026-03-01',
            'monthly_installment' => 1000,
            'installments_count' => 6,
            'status' => 'active',
        ]);

        // Updating unrelated fields still succeeds
        $fund->update(['fund_name' => 'جمعية اختبار القفل - محدثة', 'start_date' => '2026-02-01']);
        $this->assertSame('جمعية اختبار القفل - محدثة', $fund->fresh()->fund_name);

        // Changing start_date is blocked once members exist
        $this->expectException(ValidationException::class);
        $fund->update(['start_date' => '2026-04-01']);
    }
}
