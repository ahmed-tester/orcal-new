<?php

namespace Tests\Feature;

use App\Enums\FundPaymentStatus;
use App\Enums\UserType;
use App\Filament\Pages\LoanFundStatement;
use App\Models\LoanFund;
use App\Models\LoanFundLoan;
use App\Models\LoanFundLoanPayment;
use App\Models\LoanFundMember;
use App\Models\LoanFundMemberPayment;
use App\Models\User;
use App\Services\Financial\Funds\LoanFundStatementService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class LoanFundStatementAndPdfTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = ':memory:';
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_DATABASE'] = ':memory:';

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function createSuperAdmin(): User
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function createUserWithPermissions(array $permissions, UserType $type = UserType::SAUDI_EMPLOYEE): User
    {
        $user = User::factory()->create([
            'user_type' => $type,
            'status' => 'active',
        ]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        return $user;
    }

    public function test_fifo_installments_overdue_and_liquidity_calculations(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = LoanFund::create([
            'fund_name' => 'صندوق سلفني التجريبي',
            'target_amount' => 1000,
            'max_loan_limit' => 5000,
            'default_installments_count' => 12,
            'max_repayment_months' => 12,
        ]);

        // Member joined 2026-01-01, 4 installments of 1000 each
        $member = LoanFundMember::create([
            'loan_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'أحمد محمد',
            'installments_count' => 4,
            'monthly_installment' => 1000,
            'joined_date' => '2026-01-01',
            'status' => 'active',
        ]);

        // Two partial payments of 500 each for installment #1 => must count as 1 fully paid installment (not 2)
        LoanFundMemberPayment::create([
            'loan_fund_id' => $fund->id,
            'loan_fund_member_id' => $member->id,
            'payment_date' => '2026-01-05',
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'amount' => 500,
            'payment_method' => 'cash',
            'payment_status' => FundPaymentStatus::PARTIAL,
        ]);

        LoanFundMemberPayment::create([
            'loan_fund_id' => $fund->id,
            'loan_fund_member_id' => $member->id,
            'payment_date' => '2026-01-20',
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'amount' => 500,
            'payment_method' => 'cash',
            'payment_status' => FundPaymentStatus::PAID,
        ]);

        // Unpaid record with positive amount => excluded from inflows and diagnosed
        LoanFundMemberPayment::create([
            'loan_fund_id' => $fund->id,
            'loan_fund_member_id' => $member->id,
            'payment_date' => '2026-02-01',
            'period_month' => '2026-02-01',
            'installment_order' => 2,
            'amount' => 250,
            'payment_method' => 'cash',
            'payment_status' => FundPaymentStatus::UNPAID,
        ]);

        // Loan of 1000 over 3 installments (333.33, 333.33, 333.34) starting 2026-02-01
        $loan = LoanFundLoan::create([
            'loan_fund_id' => $fund->id,
            'loan_fund_member_id' => $member->id,
            'loan_amount' => 1000,
            'loan_date' => '2026-01-25',
            'start_due_date' => '2026-02-01',
            'installments_count' => 3,
            'status' => 'active',
        ]);

        LoanFundLoanPayment::create([
            'loan_fund_loan_id' => $loan->id,
            'loan_fund_member_id' => $member->id,
            'installment_date' => '2026-02-05',
            'installment_order' => 1,
            'scheduled_amount' => 333.33,
            'collected_amount' => 333.33,
        ]);

        // Evaluate as of 2026-03-15:
        // Subscriptions due: Jan (paid via 2 vouchers of 500), Feb (overdue 1000), Mar (overdue 1000); Apr is future (NOT overdue)
        // Loan due: Feb (paid 333.33), Mar (overdue 333.33); Apr is future (NOT overdue)
        $result = LoanFundStatementService::buildStatement($fund, [
            'date_to' => '2026-03-15',
        ]);

        // Cumulative FIFO paid installments: 1 full subscription installment (from two 500 vouchers), 1 full loan installment
        $this->assertSame(1, $result['summary']['cumulative_sub_paid_installments']);
        $this->assertSame(2, $result['summary']['subscriptions_collected_count']); // 2 collected vouchers in period
        $this->assertSame(1000.0, $result['summary']['subscriptions_collected_amount']);
        $this->assertSame(1, $result['summary']['cumulative_loan_paid_installments']);
        $this->assertSame(1, $result['summary']['loan_payments_collected_count']);
        $this->assertSame(333.33, $result['summary']['loan_payments_collected_amount']);
        $this->assertSame(1000.0, $result['summary']['loans_disbursed_amount']);
        $this->assertSame(1, $result['summary']['loans_count']);
        $this->assertSame(333.33, $result['summary']['fund_net_balance']);
        $this->assertSame(2, $result['summary']['overdue_subscriptions_count']);
        $this->assertSame(2000.0, $result['summary']['overdue_subscriptions_amount']);
        $this->assertSame(1, $result['summary']['overdue_loans_count']);
        $this->assertSame(333.33, $result['summary']['overdue_loans_amount']);
        $this->assertNotEmpty($result['diagnostics']);

        // Member row exposes paid / partial / remaining installment counts
        $memberRow = $result['members']->first();
        $this->assertSame(1, $memberRow['sub_paid_installments']);
        $this->assertSame(0, $memberRow['sub_partial_installments']);
        $this->assertSame(3, $memberRow['sub_remaining_installments']);
        $this->assertSame(1, $memberRow['loan_paid_installments']);
        $this->assertSame(0, $memberRow['loan_partial_installments']);
        $this->assertSame(2, $memberRow['loan_remaining_installments']);
        $this->assertArrayHasKey('cumulative_sub_paid_installments', LoanFundStatementService::summaryCards());
        $this->assertArrayHasKey('cumulative_loan_paid_installments', LoanFundStatementService::summaryCards());

        $bounded = LoanFundStatementService::buildStatement($fund, [
            'date_to' => '2026-03-15',
            'filter_type' => 'overdue',
            'summary_cards' => [],
            'overdue_row_limit' => 1,
        ]);
        $this->assertCount(1, $bounded['overdue']);
        $this->assertSame(3, $bounded['totals']['overdue']);

        $voucher = $result['subscriptions']->first();
        $single = LoanFundStatementService::buildStatement($fund, [
            'filter_type' => 'subscriptions',
            'summary_cards' => [],
            'voucher_id' => $voucher['id'],
        ]);
        $this->assertSame([$voucher['id']], $single['subscriptions']->pluck('id')->all());
        $this->assertSame(1, $single['totals']['subscriptions']);
        $this->assertCount(0, $single['members']);

        // Period scope unity: filtering February only must show 0 subscription vouchers and 0 amount (not Jan's)
        $febOnly = LoanFundStatementService::buildStatement($fund, [
            'date_from' => '2026-02-01',
            'date_to' => '2026-02-28',
        ]);
        $this->assertSame(0, $febOnly['summary']['subscriptions_collected_count']);
        $this->assertSame(0.0, $febOnly['summary']['subscriptions_collected_amount']);
        $this->assertSame(1, $febOnly['summary']['loan_payments_collected_count']);
        $this->assertSame(333.33, $febOnly['summary']['loan_payments_collected_amount']);

        LoanFundLoanPayment::create([
            'loan_fund_loan_id' => $loan->id,
            'loan_fund_member_id' => $member->id,
            'installment_date' => '2026-03-10',
            'installment_order' => 2,
            'scheduled_amount' => 333.33,
            'collected_amount' => 100,
        ]);
        $partiallyPaid = LoanFundStatementService::buildStatement($fund, [
            'date_to' => '2026-03-15',
            'filter_type' => 'members',
        ])['members']->first();
        $this->assertSame(1, $partiallyPaid['loan_paid_installments']);
        $this->assertSame(1, $partiallyPaid['loan_partial_installments']);
        $this->assertSame(2, $partiallyPaid['loan_remaining_installments']);
    }

    public function test_permissions_and_cross_fund_isolation_on_statement_and_pdf_routes(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fundA = LoanFund::create(['fund_name' => 'Fund A', 'target_amount' => 0]);
        $fundB = LoanFund::create(['fund_name' => 'Fund B', 'target_amount' => 0]);
        $memberB = LoanFundMember::create([
            'loan_fund_id' => $fundB->id,
            'member_type' => 'external',
            'full_name' => 'Member B',
            'installments_count' => 12,
            'monthly_installment' => 100,
        ]);

        // User with only view_any_loan_fund MUST be denied statement access (no OR fallback)
        $fundViewerOnly = $this->createUserWithPermissions(['view_any_loan_fund']);
        $this->actingAs($fundViewerOnly);
        $this->assertFalse(LoanFundStatement::canAccess());
        $this->get(route('loan-funds.statement.pdf', ['fund_id' => $fundA->id]))->assertForbidden();
        $this->get(route('loan-funds.members.pdf', ['fund' => $fundA->id]))->assertForbidden();
        $this->get(route('loan-funds.vouchers.pdf', ['fund' => $fundA->id, 'type' => 'all']))->assertForbidden();

        // Owner without explicit permission MUST be denied
        $owner = $this->createUserWithPermissions([], UserType::OWNER);
        $this->actingAs($owner);
        $this->assertFalse(LoanFundStatement::canAccess());
        $this->get(route('loan-funds.statement.pdf', ['fund_id' => $fundA->id]))->assertForbidden();

        // User with explicit view_loan_fund_statement is allowed
        $statementUser = $this->createUserWithPermissions(['view_loan_fund_statement']);
        $this->actingAs($statementUser);
        $this->assertTrue(LoanFundStatement::canAccess());

        // Cross-fund member_id tampering MUST return 404
        $this->get(route('loan-funds.statement.pdf', [
            'fund_id' => $fundA->id,
            'member_id' => $memberB->id,
        ]))->assertNotFound();

        // Valid statement PDF returns 200 application/pdf
        $response = $this->get(route('loan-funds.statement.pdf', ['fund_id' => $fundA->id]));
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('inline;', (string) $response->headers->get('Content-Disposition'));

        // Download mode returns attachment disposition
        $dlResponse = $this->get(route('loan-funds.members.pdf', ['fund' => $fundA->id, 'download' => 1]));
        $dlResponse->assertOk();
        $this->assertSame('application/pdf', $dlResponse->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $dlResponse->headers->get('Content-Disposition'));

        // Invalid date range (date_from > date_to) and invalid filter_type MUST return 422
        $this->get(route('loan-funds.statement.pdf', [
            'fund_id' => $fundA->id,
            'date_from' => '2026-05-01',
            'date_to' => '2026-04-01',
        ]))->assertStatus(422);

        $this->get(route('loan-funds.statement.pdf', [
            'fund_id' => $fundA->id,
            'filter_type' => 'invalid_section',
        ]))->assertStatus(422);
    }

    public function test_livewire_statement_page_presets_and_member_reset_on_fund_change(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fundA = LoanFund::create(['fund_name' => 'Salifni A', 'target_amount' => 0]);
        $fundB = LoanFund::create(['fund_name' => 'Salifni B', 'target_amount' => 0]);
        $memberA = LoanFundMember::create([
            'loan_fund_id' => $fundA->id,
            'member_type' => 'external',
            'full_name' => 'Member A',
            'installments_count' => 12,
            'monthly_installment' => 200,
        ]);

        $essentialCards = [
            'fund_available_for_lending',
            'members_count',
            'cumulative_sub_paid_installments',
            'subscriptions_collected_amount',
            'loans_count',
            'loans_disbursed_amount',
            'cumulative_loan_paid_installments',
            'loan_payments_collected_amount',
            'overdue_total_count',
            'overdue_total_amount',
        ];

        Livewire::test(LoanFundStatement::class)
            ->assertSuccessful()
            ->assertSet('summary_cards', $essentialCards)
            ->call('selectAllGroup', 'cards')
            ->assertSet('summary_cards', array_keys(LoanFundStatementService::summaryCards()))
            ->assertSet('preset', 'custom')
            ->set('summary_cards', ['fund_net_balance'])
            ->assertSet('preset', 'custom')
            ->call('applyPreset', 'all')
            ->assertSet('summary_cards', $essentialCards)
            ->set('fund_id', $fundA->id)
            ->set('member_id', $memberA->id)
            ->call('applyPreset', 'overdue')
            ->assertSet('preset', 'overdue')
            ->assertSet('filter_type', 'overdue')
            ->set('fund_id', $fundB->id)
            ->assertSet('member_id', null);
    }

    public function test_permission_sync_route_is_idempotent_and_restricted_to_super_admin(): void
    {
        config(['app.enable_test_routes' => true]);

        $staff = $this->createUserWithPermissions(['view_loan_fund_statement']);
        $this->actingAs($staff);
        $this->get('/system/sync-solidarity-fund-statement-permissions')->assertForbidden();

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $first = $this->get('/system/sync-solidarity-fund-statement-permissions');
        $first->assertOk()->assertJsonPath('status', 'success');

        $second = $this->get('/system/sync-solidarity-fund-statement-permissions');
        $second->assertOk()
            ->assertJsonPath('permissions.view_loan_fund_statement', 'exists')
            ->assertJsonPath('permissions.view_rosca_fund_statement', 'exists');
    }

    public function test_member_only_user_pdf_does_not_leak_loan_metrics_and_empty_selection_stays_hidden(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fund = LoanFund::create(['fund_name' => 'Privacy Fund', 'target_amount' => 0]);
        $member = LoanFundMember::create([
            'loan_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'Member Privacy',
            'installments_count' => 12,
            'monthly_installment' => 100,
        ]);
        LoanFundLoan::create([
            'loan_fund_id' => $fund->id,
            'loan_fund_member_id' => $member->id,
            'loan_amount' => 500,
            'loan_date' => '2026-01-01',
            'start_due_date' => '2026-02-01',
            'installments_count' => 2,
        ]);

        // Service without loan metrics must omit loan keys completely
        $restrictedData = LoanFundStatementService::buildStatement($fund, [
            'filter_type' => 'members',
            'include_loan_metrics' => false,
        ]);
        $row = $restrictedData['members']->first();
        $this->assertArrayNotHasKey('loans_count', $row);
        $this->assertArrayNotHasKey('loans_total', $row);
        $this->assertArrayNotHasKey('overdue_amount', $row);
        $this->assertArrayNotHasKey('loan_paid_installments', $row);
        $this->assertArrayNotHasKey('loan_partial_installments', $row);
        $this->assertArrayNotHasKey('loan_remaining_installments', $row);

        // User with only view_any_loan_fund_member can print members PDF without 403 and receives non-loan columns only
        $memberOnlyUser = $this->createUserWithPermissions(['view_any_loan_fund_member']);
        $this->actingAs($memberOnlyUser);
        $resp = $this->get(route('loan-funds.members.pdf', [
            'fund' => $fund->id,
            'members_cols' => 'member_name,loans_count,loans_total',
        ]));
        $resp->assertOk();
        $this->assertSame('application/pdf', $resp->headers->get('Content-Type'));

        // Empty selection sentinel (__none__ or empty string when key is present) must return [] instead of all columns
        $allLoanCols = array_keys(LoanFundStatementService::loansColumns());
        $this->assertSame($allLoanCols, LoanFundStatementService::sanitizeSelection(null, $allLoanCols, false));
        $this->assertSame([], LoanFundStatementService::sanitizeSelection('', $allLoanCols, true));
        $this->assertSame([], LoanFundStatementService::sanitizeSelection(LoanFundStatementService::NONE_SENTINEL, $allLoanCols, true));
    }
}
