<?php

namespace Tests\Feature;

use App\Enums\FundPaymentStatus;
use App\Enums\UserType;
use App\Filament\Pages\RoscaFundStatement;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Financial\Funds\RoscaFundStatementService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RoscaFundStatementAndPdfTest extends TestCase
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

    public function test_rosca_statement_turns_collection_and_diagnostics(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية الموظفين 2026',
            'start_date' => '2026-01-01',
            'members_count' => 3,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $m2 = RoscaFundMember::create([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'العضو الثاني',
            'turn_order' => 2,
            'payout_month' => '2026-02-01',
            'installments_count' => 3,
            'monthly_installment' => 1000,
            'has_received_payout' => false,
            'status' => 'active',
        ]);

        $m1 = RoscaFundMember::create([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'العضو الأول',
            'turn_order' => 1,
            'payout_month' => '2026-01-01',
            'installments_count' => 3,
            'monthly_installment' => 1000,
            'has_received_payout' => false,
            'status' => 'active',
        ]);

        // Simulate legacy pre-migration received payout record
        DB::table('rosca_fund_members')
            ->where('id', $m1->id)
            ->update([
                'has_received_payout' => true,
                'payout_date' => '2026-01-28',
            ]);
        $m1->refresh();

        RoscaFundPayment::create([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m1->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 1000,
            'payment_date' => '2026-01-10',
            'payment_status' => FundPaymentStatus::PAID,
        ]);

        // Partial payment with NO actual payment_date => excluded from date range and diagnosed
        RoscaFundPayment::create([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m2->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 400,
            'payment_date' => null,
            'payment_status' => FundPaymentStatus::PARTIAL,
        ]);

        $result = RoscaFundStatementService::buildStatement($fund, [
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ]);

        // Turns must be ordered ascending by turn_order (m1 then m2)
        $this->assertSame([$m1->id, $m2->id], $result['members']->pluck('id')->all());
        $this->assertSame(3000.0, $result['summary']['total_pool_amount']);
        $this->assertSame(1400.0, $result['summary']['total_collected']);
        // Date range only includes the 1000 payment that has an actual payment_date
        $this->assertSame(1000.0, $result['summary']['period_collected']);
        $this->assertSame(1, $result['summary']['payouts_received_count']);
        $this->assertSame(1, $result['summary']['payouts_pending_count']);
        // Diagnostics should flag planned (3) vs actual (2) members and missing payment_date
        $this->assertGreaterThanOrEqual(2, count($result['diagnostics']));

        $voucherId = $result['payments']->first()['id'];
        $voucher = RoscaFundStatementService::buildVoucherData($fund, ['voucher_id' => $voucherId]);
        $this->assertSame([$voucherId], $voucher['payments']->pluck('id')->all());
        $this->assertArrayNotHasKey('members', $voucher);

        $memberCards = array_keys(RoscaFundStatementService::memberSummaryCards());
        $this->assertCount(14, RoscaFundStatementService::defaultSummaryCards());
        $this->assertCount(10, RoscaFundStatementService::visibleMemberCards($memberCards, null, null));
        $this->assertCount(11, RoscaFundStatementService::visibleMemberCards($memberCards, '2026-01-01', null));

        $partial = RoscaFundStatementService::buildStatement($fund, ['member_id' => $m2->id, 'date_from' => '2026-02-01']);
        $this->assertSame(3, $partial['summary']['member_installments_count']);
        $this->assertSame(0, $partial['summary']['member_paid_installments']);
        $this->assertSame(3, $partial['summary']['member_remaining_installments']);
        $this->assertSame(400.0, $partial['summary']['member_total_paid']);
        $this->assertSame(2600.0, $partial['summary']['member_remaining']);
        $this->assertSame(0.0, $partial['summary']['member_overpayment']);
        $this->assertSame(0.0, $partial['summary']['period_collected']);
        $this->assertNull($partial['summary']['member_payout_amount']);
        $this->assertNotContains(__('funds.rosca_statement.diagnostics.unsettled_legacy_payouts', ['count' => 1]), $partial['diagnostics']);

        // Historical overpayment must remain visible without negative remaining installments.
        DB::table('rosca_fund_payments')->where('rosca_fund_member_id', $m1->id)->update(['paid_amount' => 3500]);
        $overpaid = RoscaFundStatementService::buildStatement($fund, ['member_id' => $m1->id]);
        $this->assertSame(3, $overpaid['summary']['member_paid_installments']);
        $this->assertSame(0, $overpaid['summary']['member_remaining_installments']);
        $this->assertSame(0.0, $overpaid['summary']['member_remaining']);
        $this->assertSame(500.0, $overpaid['summary']['member_overpayment']);
        $this->assertNull($overpaid['summary']['member_payout_amount']);

        $html = view('pdf.rosca-funds.statement', ['data' => $overpaid, 'cards' => $memberCards, 'membersCols' => [], 'paymentsCols' => [], 'preset' => 'all'])->render();
        $this->assertStringContainsString(__('funds.rosca_statement.cards.member_overpayment'), $html);
        $this->assertStringNotContainsString(__('funds.rosca_statement.cards.available_balance'), $html);
    }

    public function test_rosca_permissions_cross_fund_isolation_and_pdf_endpoints(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fundA = RoscaFund::create([
            'fund_name' => 'ROSCA A',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'monthly_installment' => 500,
        ]);
        $fundB = RoscaFund::create([
            'fund_name' => 'ROSCA B',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'monthly_installment' => 500,
        ]);
        $memberB = RoscaFundMember::create([
            'rosca_fund_id' => $fundB->id,
            'member_type' => 'external',
            'full_name' => 'ROSCA Member B',
            'turn_order' => 1,
            'installments_count' => 2,
            'monthly_installment' => 500,
        ]);

        // view_any_rosca_fund alone MUST NOT grant statement access
        $viewerOnly = $this->createUserWithPermissions(['view_any_rosca_fund']);
        $this->actingAs($viewerOnly);
        $this->assertFalse(RoscaFundStatement::canAccess());
        $this->get(route('rosca-funds.statement.pdf', ['fund_id' => $fundA->id]))->assertForbidden();
        $this->get(route('rosca-funds.members.pdf', ['fund' => $fundA->id]))->assertForbidden();
        $this->get(route('rosca-funds.vouchers.pdf', ['fund' => $fundA->id]))->assertForbidden();

        // Explicit view_rosca_fund_statement grants access
        $statementUser = $this->createUserWithPermissions(['view_rosca_fund_statement']);
        $this->actingAs($statementUser);
        $this->assertTrue(RoscaFundStatement::canAccess());

        // Cross-fund member_id tampering MUST return 404
        $this->get(route('rosca-funds.statement.pdf', [
            'fund_id' => $fundA->id,
            'member_id' => $memberB->id,
        ]))->assertNotFound();

        $response = $this->get(route('rosca-funds.statement.pdf', ['fund_id' => $fundA->id]));
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

        $vouchersResp = $this->get(route('rosca-funds.vouchers.pdf', ['fund' => $fundA->id, 'download' => 1]));
        $vouchersResp->assertOk();
        $this->assertSame('application/pdf', $vouchersResp->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', (string) $vouchersResp->headers->get('Content-Disposition'));

        // Invalid date range and invalid filter_type MUST return 422
        $this->get(route('rosca-funds.statement.pdf', [
            'fund_id' => $fundA->id,
            'date_from' => '2026-06-01',
            'date_to' => '2026-05-01',
        ]))->assertStatus(422);

        $this->get(route('rosca-funds.statement.pdf', [
            'fund_id' => $fundA->id,
            'filter_type' => 'unknown_type',
        ]))->assertStatus(422);
    }

    public function test_livewire_rosca_statement_page_presets_and_member_reset_on_fund_change(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fundA = RoscaFund::create([
            'fund_name' => 'ROSCA LW A',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'monthly_installment' => 500,
        ]);
        $fundB = RoscaFund::create([
            'fund_name' => 'ROSCA LW B',
            'start_date' => '2026-05-01',
            'members_count' => 4,
            'monthly_installment' => 500,
        ]);
        $memberA = RoscaFundMember::create([
            'rosca_fund_id' => $fundA->id,
            'member_type' => 'external',
            'full_name' => 'ROSCA LW Member A',
            'turn_order' => 1,
            'installments_count' => 2,
            'monthly_installment' => 500,
        ]);

        $component = Livewire::test(RoscaFundStatement::class)
            ->assertSuccessful()
            ->set('fund_id', $fundA->id)
            ->set('member_id', $memberA->id)
            ->assertSet('member_summary_cards', array_keys(RoscaFundStatementService::memberSummaryCards()))
            ->call('clearGroup', 'cards')
            ->assertSet('member_summary_cards', [])
            ->assertSet('summary_cards', RoscaFundStatementService::defaultSummaryCards())
            ->call('applyPreset', 'turns')
            ->assertSet('preset', 'turns')
            ->assertSet('filter_type', 'members')
            ->set('period_month', '2026-02')
            ->assertSet('period_month', '2026-02')
            ->assertSet('date_from', '2026-02-01')
            ->assertSet('date_to', '2026-02-28')
            ->set('fund_id', $fundB->id)
            ->assertSet('member_id', null)
            ->assertSet('period_month', null)
            ->assertSet('date_from', null)
            ->assertSet('date_to', null);

        $this->assertSame('2026-05', array_key_first($component->get('monthOptions')));
        $this->assertArrayNotHasKey('2026-04', $component->get('monthOptions'));

        $component
            ->set('period_month', '2026-06')
            ->assertSet('date_from', '2026-06-01')
            ->assertSet('date_to', '2026-06-30')
            ->call('resetFilters')
            ->assertSet('period_month', null)
            ->assertSet('date_from', null)
            ->assertSet('date_to', null);

        $monthLabel = FundFilterOptions::formatExactMonthRange('2026-02-01', '2026-02-28');
        $this->assertNotNull($monthLabel);
        $this->assertStringContainsString('2026', $monthLabel);
        $this->assertNull(FundFilterOptions::formatExactMonthRange('2026-02-01', '2026-02-15'));
    }
}
