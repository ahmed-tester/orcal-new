<?php

namespace Tests\Feature;

use App\Enums\RoscaInstallmentType;
use App\Enums\UserType;
use App\Filament\Pages\RoscaFundStatement;
use App\Filament\Resources\RoscaFundMembers\Pages\CreateRoscaFundMember;
use App\Filament\Resources\RoscaFundMembers\Pages\EditRoscaFundMember;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\User;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use App\Services\Financial\Funds\RoscaFundStatementService;
use App\Services\Reports\Types\RoscaFundsReport;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RoscaVariableInstallmentsAndPayoutTest extends TestCase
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

    private function createUserWithPermissions(array $permissions): User
    {
        $user = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        return $user;
    }

    public function test_fixed_fund_enforces_uniform_installment_and_allows_independent_member_counts(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية ثابتة',
            'start_date' => '2026-01-01',
            'members_count' => 14,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 3500,
            'status' => 'active',
        ]);

        $this->assertEquals(49000.00, (float) $fund->total_pool_amount);

        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو ثابت',
            'turn_order' => 1,
            'installments_count' => 12,
            'monthly_installment' => 9999,
            'paid_amount' => 5000,
            'has_received_payout' => true,
        ]);

        $this->assertEquals(3500.00, (float) $member->monthly_installment);
        $this->assertEquals(12, $member->installments_count);
        $this->assertEquals(42000.00, (float) $member->total_final_amount);
        $this->assertEquals(0.00, (float) $member->paid_amount);
        $this->assertFalse($member->has_received_payout);
        $this->assertNull($member->payout_amount);
    }

    public function test_variable_fund_calculates_monthly_sum_obligations_and_preserves_pool_on_update(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية متغيرة',
            'start_date' => '2026-01-01',
            'members_count' => 14,
            'installment_type' => RoscaInstallmentType::VARIABLE,
            'monthly_installment' => 500,
            'status' => 'active',
        ]);

        $this->assertEquals(0.00, (float) $fund->monthly_installment);
        $this->assertEquals(0.00, (float) $fund->total_pool_amount);

        RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو 1',
            'turn_order' => 1,
            'installments_count' => 14,
            'monthly_installment' => 2000,
        ]);

        RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو 2',
            'turn_order' => 2,
            'installments_count' => 12,
            'monthly_installment' => 3500,
        ]);

        $fund->refresh();
        $this->assertEquals(0.00, (float) $fund->monthly_installment);
        $this->assertEquals(5500.00, (float) $fund->total_pool_amount);

        $fund->update(['notes' => 'ملاحظة جديدة']);
        $fund->refresh();
        $this->assertEquals(5500.00, (float) $fund->total_pool_amount);

        $statement = RoscaFundStatementService::buildStatement($fund);
        $this->assertEquals(5500.00, $statement['summary']['total_pool_amount']);
        $this->assertEquals(70000.00, $statement['summary']['total_obligations']);
        $this->assertEquals('2 / 14', $statement['summary']['members_count']);

        $report = new RoscaFundsReport;
        $row = $report->formatRow($fund, true);
        $this->assertSame(__('funds.enums.installment_type.variable'), $row['monthly_installment']);
    }

    public function test_payout_confirmation_checks_balance_locks_amount_and_survives_installment_changes(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية الصرف',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::VARIABLE,
            'status' => 'active',
        ]);

        $m1 = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'الأول',
            'turn_order' => 1,
            'installments_count' => 14,
            'monthly_installment' => 2000,
        ]);

        $m2 = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'الثاني',
            'turn_order' => 2,
            'installments_count' => 12,
            'monthly_installment' => 3500,
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m1->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 20000,
            'paid_amount' => 20000,
            'payment_date' => '2026-01-10',
        ]);

        $insufficientPreview = RoscaFundCalculator::payoutPreview($m1);
        $this->assertFalse($insufficientPreview['can_payout']);

        try {
            RoscaFundService::confirmMemberPayout($m1, '2026-01-25', $insufficientPreview['fingerprint'], $admin);
            $this->fail('Expected insufficient balance rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout', $e->errors());
        }

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m2->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 10000,
            'paid_amount' => 10000,
            'payment_date' => '2026-01-15',
        ]);

        $preview = RoscaFundCalculator::payoutPreview($m1);
        $this->assertTrue($preview['can_payout']);
        $this->assertEquals(28000.00, $preview['expected_payout']);
        $this->assertEquals(30000.00, $preview['balance_before']);
        $this->assertEquals(2000.00, $preview['balance_after']);

        $confirmed = RoscaFundService::confirmMemberPayout($m1, '2026-01-25', $preview['fingerprint'], $admin);
        $this->assertTrue($confirmed->has_received_payout);
        $this->assertEquals(28000.00, (float) $confirmed->payout_amount);
        $this->assertSame('2026-01-25', $confirmed->payout_date->toDateString());
        $this->assertEquals(8000.00, (float) $confirmed->remaining_amount);

        // Repeat confirmation must fail idempotently
        $repeatPreview = RoscaFundCalculator::payoutPreview($confirmed);
        try {
            RoscaFundService::confirmMemberPayout($confirmed, '2026-02-01', $repeatPreview['fingerprint'], $admin);
            $this->fail('Expected duplicate payout rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout', $e->errors());
        }

        // Changing installment after payout updates expected obligation but keeps payout_amount locked
        $updated = RoscaFundService::updateMember($confirmed, [
            'monthly_installment' => 2500,
            'installments_count' => 14,
        ]);
        $this->assertEquals(35000.00, (float) $updated->total_final_amount);
        $this->assertEquals(28000.00, (float) $updated->payout_amount);

        // Whole-fund available balance stays 2,000 even when filtered to member 2
        $filtered = RoscaFundStatementService::buildStatement($fund, ['member_id' => $m2->id]);
        $this->assertEquals(2000.00, $filtered['summary']['available_balance']);
        $this->assertEquals(28000.00, $filtered['summary']['total_disbursed']);
        $this->assertEquals(10000.00, $filtered['summary']['total_collected']);
    }

    public function test_conversion_fixed_variable_checks_conflicts_and_stale_preview(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية التحويل',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::VARIABLE,
            'status' => 'active',
        ]);

        $m1 = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'أحمد',
            'turn_order' => 1,
            'installments_count' => 2,
            'monthly_installment' => 3000,
        ]);

        $payment = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m1->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 3000,
            'paid_amount' => 3000,
            'payment_date' => '2026-01-10',
        ]);
        $payment2 = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m1->id,
            'period_month' => '2026-02-01',
            'installment_order' => 2,
            'scheduled_amount' => 3000,
            'paid_amount' => 2000,
            'payment_date' => '2026-02-10',
        ]);

        $conflictPreview = RoscaFundCalculator::conversionPreview($fund, RoscaInstallmentType::FIXED, 2000);
        $this->assertTrue($conflictPreview['has_conflicts']);

        try {
            RoscaFundService::applyFundTypeOrInstallmentChange($fund, RoscaInstallmentType::FIXED, 2000, $conflictPreview['fingerprint'], $admin);
            $this->fail('Expected conversion conflict.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('monthly_installment', $e->errors());
        }
        $this->assertSame(RoscaInstallmentType::VARIABLE, $fund->fresh()->installment_type);

        $validPreview = RoscaFundCalculator::conversionPreview($fund, RoscaInstallmentType::FIXED, 3000);
        $this->assertFalse($validPreview['has_conflicts']);

        RoscaFundService::updateMember($m1, ['installments_count' => 3]);

        try {
            RoscaFundService::applyFundTypeOrInstallmentChange($fund, RoscaInstallmentType::FIXED, 3000, $validPreview['fingerprint'], $admin);
            $this->fail('Expected stale preview rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('installment_type', $e->errors());
        }

        $freshPreview = RoscaFundCalculator::conversionPreview($fund->fresh(), RoscaInstallmentType::FIXED, 3000);
        RoscaFundService::applyFundTypeOrInstallmentChange($fund->fresh(), RoscaInstallmentType::FIXED, 3000, $freshPreview['fingerprint'], $admin);

        $this->assertSame(RoscaInstallmentType::FIXED, $fund->fresh()->installment_type);
        $this->assertEquals(3000.00, (float) $payment->fresh()->paid_amount);
        $this->assertEquals(3000.00, (float) $payment->fresh()->scheduled_amount);
        $this->assertEquals(2000.00, (float) $payment2->fresh()->paid_amount);
        $this->assertEquals(3000.00, (float) $payment2->fresh()->scheduled_amount);
    }

    public function test_legacy_unsettled_payouts_block_new_payout_and_settle_idempotently(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية قديمة',
            'start_date' => '2025-01-01',
            'members_count' => 2,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        $this->assertNull($fund->installment_type);

        $legacyReceived = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'مستلم قديم',
            'turn_order' => 1,
            'installments_count' => 2,
            'monthly_installment' => 1000,
        ]);

        // Seed raw legacy received state (has_received_payout=true, payout_amount=NULL)
        DB::table('rosca_fund_members')
            ->where('id', $legacyReceived->id)
            ->update(['has_received_payout' => true, 'payout_date' => null, 'payout_amount' => null]);
        $legacyReceived->refresh();

        $waiting = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'منتظر',
            'turn_order' => 2,
            'installments_count' => 2,
            'monthly_installment' => 1000,
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $waiting->id,
            'period_month' => '2025-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 1000,
            'payment_date' => '2025-01-10',
        ]);

        $preview = RoscaFundCalculator::payoutPreview($waiting);
        $this->assertFalse($preview['can_payout']);
        $this->assertSame(1, $preview['unsettled_legacy_payouts_count']);

        $legacyPreview = RoscaFundCalculator::legacyPayoutPreview($fund);
        $this->assertSame(1, $legacyPreview['unsettled_count']);
        $this->assertEquals(-1000.00, $legacyPreview['projected_available_balance']);

        $result = RoscaFundService::confirmLegacyPayoutSettlement($fund, $legacyPreview['fingerprint'], 'تأكيد تاريخي', $admin);
        $this->assertSame(1, $result['settled_count']);
        $this->assertSame(0, $result['remaining_unsettled_count']);
        $this->assertEquals(-1000.00, $result['available_balance']);

        $legacyReceived->refresh();
        $this->assertEquals(2000.00, (float) $legacyReceived->payout_amount);
        $this->assertNull($legacyReceived->payout_date);

        $secondPreview = RoscaFundCalculator::legacyPayoutPreview($fund->fresh());
        $second = RoscaFundService::confirmLegacyPayoutSettlement($fund->fresh(), $secondPreview['fingerprint'], 'إعادة', $admin);
        $this->assertSame(0, $second['settled_count']);
    }

    public function test_payment_deletion_reaggregates_and_protects_disbursed_balance_and_safe_deletes(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية الحماية',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $m1 = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو 1',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        $m2 = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو 2',
            'turn_order' => 2,
            'installments_count' => 2,
        ]);

        $p1 = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m1->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 2000,
            'paid_amount' => 2000,
            'payment_date' => '2026-01-10',
        ]);

        $p2 = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m2->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 500,
            'payment_date' => '2026-01-11',
        ]);

        $preview = RoscaFundCalculator::payoutPreview($m1);
        RoscaFundService::confirmMemberPayout($m1, '2026-01-20', $preview['fingerprint'], $admin);

        RoscaFundService::deletePayments([$p2]);
        $this->assertEquals(0.00, (float) $m2->fresh()->paid_amount);

        try {
            RoscaFundService::deletePayments([$p1]);
            $this->fail('Expected payment deletion below disbursed to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_amount', $e->errors());
        }

        try {
            RoscaFundService::deleteMembers([$m1, $m2]);
            $this->fail('Expected bulk member deletion to fail atomically.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delete', $e->errors());
        }
        $this->assertDatabaseHas('rosca_fund_members', ['id' => $m2->id]);

        RoscaFundService::deleteMembers([$m2]);
        $this->assertDatabaseMissing('rosca_fund_members', ['id' => $m2->id]);

        try {
            RoscaFundService::deleteFunds([$fund]);
            $this->fail('Expected fund deletion with transactions to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delete', $e->errors());
        }
    }

    public function test_direct_model_writes_cannot_bypass_financial_guards(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية الحراسة',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        // Direct model change of installment_type or monthly_installment must be rejected
        try {
            $fund->update(['installment_type' => RoscaInstallmentType::VARIABLE]);
            $this->fail('Expected direct fund type update to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('installment_type', $e->errors());
        }

        try {
            $fund->update(['monthly_installment' => 2000]);
            $this->fail('Expected direct fund monthly_installment update to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('installment_type', $e->errors());
        }

        // Direct creation of dropped member must be rejected
        try {
            RoscaFundMember::create([
                'rosca_fund_id' => $fund->id,
                'member_type' => 'external',
                'full_name' => 'منسحب مباشر',
                'turn_order' => 1,
                'installments_count' => 2,
                'monthly_installment' => 1000,
                'status' => 'dropped',
            ]);
            $this->fail('Expected direct dropped member creation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        // Direct creation with has_received_payout = true must be rejected
        try {
            RoscaFundMember::create([
                'rosca_fund_id' => $fund->id,
                'member_type' => 'external',
                'full_name' => 'مستلم مباشر',
                'turn_order' => 1,
                'installments_count' => 2,
                'monthly_installment' => 1000,
                'has_received_payout' => true,
            ]);
            $this->fail('Expected direct payout creation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('has_received_payout', $e->errors());
        }

        // Direct creation or update of paid_amount must be rejected
        try {
            RoscaFundMember::create([
                'rosca_fund_id' => $fund->id,
                'member_type' => 'external',
                'full_name' => 'مدفوع مزور',
                'turn_order' => 1,
                'installments_count' => 2,
                'monthly_installment' => 1000,
                'paid_amount' => 500,
            ]);
            $this->fail('Expected direct paid_amount creation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_amount', $e->errors());
        }

        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو نظامي',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        try {
            $member->update(['paid_amount' => 1000]);
            $this->fail('Expected direct paid_amount update to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_amount', $e->errors());
        }

        $member->refresh();

        try {
            $member->update(['has_received_payout' => true, 'payout_date' => '2026-01-15']);
            $this->fail('Expected direct payout update to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('has_received_payout', $e->errors());
        }
    }

    public function test_payout_blocks_ineligible_member_or_fund_status_or_untyped_fund(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        // 1. Untyped legacy fund blocks payout even with sufficient balance
        $untypedFund = RoscaFund::create([
            'fund_name' => 'جمعية بدون نوع',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $mUntyped = RoscaFundService::createMember([
            'rosca_fund_id' => $untypedFund->id,
            'member_type' => 'external',
            'full_name' => 'عضو بدون نوع',
            'turn_order' => 1,
            'installments_count' => 2,
            'monthly_installment' => 1000,
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $untypedFund->id,
            'rosca_fund_member_id' => $mUntyped->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 3000,
            'paid_amount' => 3000,
            'payment_date' => '2026-01-10',
        ]);

        $untypedPreview = RoscaFundCalculator::payoutPreview($mUntyped);
        $this->assertFalse($untypedPreview['can_payout']);
        try {
            RoscaFundService::confirmMemberPayout($mUntyped, '2026-01-20', $untypedPreview['fingerprint'], $admin);
            $this->fail('Expected untyped fund payout rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout', $e->errors());
        }

        // 2. Typed active fund, but legacy dropped member -> blocked
        $typedFund = RoscaFund::create([
            'fund_name' => 'جمعية أهلية',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $droppedMember = RoscaFundService::createMember([
            'rosca_fund_id' => $typedFund->id,
            'member_type' => 'external',
            'full_name' => 'منسحب قديم',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);
        DB::table('rosca_fund_members')->where('id', $droppedMember->id)->update(['status' => 'dropped']);
        $droppedMember->refresh();

        $activeMember = RoscaFundService::createMember([
            'rosca_fund_id' => $typedFund->id,
            'member_type' => 'external',
            'full_name' => 'نشط',
            'turn_order' => 2,
            'installments_count' => 2,
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $typedFund->id,
            'rosca_fund_member_id' => $activeMember->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 3000,
            'paid_amount' => 3000,
            'payment_date' => '2026-01-10',
        ]);

        $droppedPreview = RoscaFundCalculator::payoutPreview($droppedMember);
        $this->assertFalse($droppedPreview['can_payout']);
        try {
            RoscaFundService::confirmMemberPayout($droppedMember, '2026-01-20', $droppedPreview['fingerprint'], $admin);
            $this->fail('Expected dropped member payout rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout', $e->errors());
        }

        // 3. Closed fund blocks payout even for active member
        $typedFund->update(['status' => 'closed']);
        $closedPreview = RoscaFundCalculator::payoutPreview($activeMember);
        $this->assertFalse($closedPreview['can_payout']);
        try {
            RoscaFundService::confirmMemberPayout($activeMember, '2026-01-20', $closedPreview['fingerprint'], $admin);
            $this->fail('Expected closed fund payout rejection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout', $e->errors());
        }
    }

    public function test_missing_or_empty_fingerprint_rejected_across_all_confirmation_workflows(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية البصمة',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو بصمة',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 2000,
            'paid_amount' => 2000,
            'payment_date' => '2026-01-10',
        ]);

        try {
            RoscaFundService::applyFundTypeOrInstallmentChange($fund, RoscaInstallmentType::VARIABLE, null, '', $admin);
            $this->fail('Expected empty fingerprint rejection on conversion.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('installment_type', $e->errors());
        }

        try {
            RoscaFundService::confirmLegacyPayoutSettlement($fund, '', 'سبب', $admin);
            $this->fail('Expected empty fingerprint rejection on legacy settlement.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('settlement', $e->errors());
        }

        try {
            RoscaFundService::confirmMemberPayout($member, '2026-01-20', '', $admin);
            $this->fail('Expected empty fingerprint rejection on payout.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout', $e->errors());
        }
    }

    public function test_partial_permissions_user_cannot_settle_or_convert_without_member_update_permission(): void
    {
        $fundOnlyUser = $this->createUserWithPermissions(['update_rosca_fund']);
        $bothPermUser = $this->createUserWithPermissions(['update_rosca_fund', 'update_rosca_fund_member']);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية الصلاحيات',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $this->assertFalse(RoscaFundService::canManageFundAndMembers($fundOnlyUser, $fund));
        $this->assertTrue(RoscaFundService::canManageFundAndMembers($bothPermUser, $fund));

        $convPreview = RoscaFundCalculator::conversionPreview($fund, RoscaInstallmentType::VARIABLE);
        try {
            RoscaFundService::applyFundTypeOrInstallmentChange($fund, RoscaInstallmentType::VARIABLE, null, $convPreview['fingerprint'], $fundOnlyUser);
            $this->fail('Expected AuthorizationException for fund-only user on conversion.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $legacyPreview = RoscaFundCalculator::legacyPayoutPreview($fund);
        try {
            RoscaFundService::confirmLegacyPayoutSettlement($fund, $legacyPreview['fingerprint'], 'test', $fundOnlyUser);
            $this->fail('Expected AuthorizationException for fund-only user on legacy settlement.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_cross_fund_payment_mismatch_diagnosed_and_blocks_settlement_and_payout(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fundA = RoscaFund::create([
            'fund_name' => 'جمعية أ',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $fundB = RoscaFund::create([
            'fund_name' => 'جمعية ب',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $memberA = RoscaFundService::createMember([
            'rosca_fund_id' => $fundA->id,
            'member_type' => 'external',
            'full_name' => 'عضو أ',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        $payment = RoscaFundService::savePayment([
            'rosca_fund_id' => $fundA->id,
            'rosca_fund_member_id' => $memberA->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 2000,
            'paid_amount' => 2000,
            'payment_date' => '2026-01-10',
        ]);

        // Corrupt payment's rosca_fund_id directly in DB to simulate legacy cross-fund mismatch
        DB::table('rosca_fund_payments')->where('id', $payment->id)->update(['rosca_fund_id' => $fundB->id]);

        $snapshotA = RoscaFundCalculator::fundSnapshot($fundA->id);
        $this->assertSame(1, $snapshotA['cross_fund_payment_mismatch_count']);
        $this->assertFalse($snapshotA['is_balance_reliable']);

        $statementA = RoscaFundStatementService::buildStatement($fundA);
        $this->assertFalse($statementA['summary']['is_balance_reliable']);
        $this->assertSame(1, $statementA['summary']['cross_fund_payment_mismatch_count']);

        $payoutPreview = RoscaFundCalculator::payoutPreview($memberA);
        $this->assertFalse($payoutPreview['can_payout']);

        try {
            RoscaFundService::confirmMemberPayout($memberA, '2026-01-20', $payoutPreview['fingerprint'], $admin);
            $this->fail('Expected payout rejection on cross-fund payment mismatch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout', $e->errors());
        }

        $convPreview = RoscaFundCalculator::conversionPreview($fundA, RoscaInstallmentType::VARIABLE);
        $this->assertTrue($convPreview['has_conflicts']);
        try {
            RoscaFundService::applyFundTypeOrInstallmentChange($fundA, RoscaInstallmentType::VARIABLE, null, $convPreview['fingerprint'], $admin);
            $this->fail('Expected conversion rejection on cross-fund payment mismatch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('installment_type', $e->errors());
        }

        // Deleting Fund A (which owns memberA whose payment points to Fund B) must also be blocked!
        try {
            RoscaFundService::deleteFunds([$fundA]);
            $this->fail('Expected fund deletion with cross-fund member payment to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delete', $e->errors());
        }
        $this->assertDatabaseHas('rosca_fund_payments', ['id' => $payment->id]);
    }

    public function test_direct_payment_delete_and_reduction_and_unauthenticated_service_calls_rejected(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية القفل المباشر',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو قفل',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        $payment = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 2000,
            'paid_amount' => 2000,
            'payment_date' => '2026-01-10',
        ]);

        // Direct model delete or reduction of payment must be blocked outside RoscaFundService
        try {
            $payment->delete();
            $this->fail('Expected direct payment delete to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delete', $e->errors());
        }

        try {
            $payment->update(['paid_amount' => 500]);
            $this->fail('Expected direct payment reduction to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_amount', $e->errors());
        }

        // Unauthenticated calls without actor must throw AuthorizationException
        $convFp = RoscaFundCalculator::conversionPreview($fund, RoscaInstallmentType::VARIABLE)['fingerprint'];
        $legacyFp = RoscaFundCalculator::legacyPayoutPreview($fund)['fingerprint'];
        $payoutFp = RoscaFundCalculator::payoutPreview($member)['fingerprint'];

        auth()->logout();

        try {
            RoscaFundService::applyFundTypeOrInstallmentChange($fund, RoscaInstallmentType::VARIABLE, null, $convFp);
            $this->fail('Expected AuthorizationException when unauthenticated on conversion.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        try {
            RoscaFundService::confirmLegacyPayoutSettlement($fund, $legacyFp);
            $this->fail('Expected AuthorizationException when unauthenticated on legacy settlement.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        try {
            RoscaFundService::confirmMemberPayout($member, '2026-01-20', $payoutFp);
            $this->fail('Expected AuthorizationException when unauthenticated on payout.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_filament_create_member_form_disables_monthly_installment_for_fixed_fund(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fixedFund = RoscaFund::create([
            'fund_name' => 'جمعية ثابتة للواجهة',
            'start_date' => '2026-01-01',
            'members_count' => 10,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 2500,
            'status' => 'active',
        ]);

        Livewire::test(CreateRoscaFundMember::class)
            ->fillForm([
                'rosca_fund_id' => $fixedFund->id,
                'member_type' => 'external',
                'full_name' => 'عضو من الواجهة',
                'turn_order' => 1,
            ])
            ->assertFormFieldIsDisabled('monthly_installment')
            ->assertFormSet([
                'monthly_installment' => 2500,
                'installments_count' => 10,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('rosca_fund_members', [
            'rosca_fund_id' => $fixedFund->id,
            'full_name' => 'عضو من الواجهة',
            'monthly_installment' => 2500.00,
            'total_final_amount' => 25000.00,
        ]);
    }

    public function test_dropped_status_blocked_for_new_assignment_and_legacy_dropped_preserved(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية الحالة',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        try {
            RoscaFundService::createMember([
                'rosca_fund_id' => $fund->id,
                'member_type' => 'external',
                'full_name' => 'منسحب جديد',
                'turn_order' => 1,
                'installments_count' => 2,
                'status' => 'dropped',
            ]);
            $this->fail('Expected dropped status creation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $legacyDropped = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'منسحب قديم',
            'turn_order' => 2,
            'installments_count' => 2,
        ]);
        DB::table('rosca_fund_members')->where('id', $legacyDropped->id)->update(['status' => 'dropped']);
        $legacyDropped->refresh();

        $updated = RoscaFundService::updateMember($legacyDropped, [
            'phone' => '0500000000',
            'status' => 'dropped',
        ]);
        $this->assertSame('dropped', $updated->status);
        $this->assertSame('0500000000', $updated->phone);
    }

    public function test_statement_session_upgrades_legacy_default_cards_and_preserves_custom(): void
    {
        $this->actingAs($this->createSuperAdmin());

        RoscaFund::create([
            'fund_name' => 'جمعية الجلسة',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $first = Livewire::test(RoscaFundStatement::class);
        $first->set('preset', 'all')
            ->set('summary_cards', RoscaFundStatementService::LEGACY_DEFAULT_SUMMARY_CARDS);

        $remounted = Livewire::test(RoscaFundStatement::class);
        $this->assertEqualsCanonicalizing(
            RoscaFundStatementService::defaultSummaryCards(),
            $remounted->get('summary_cards'),
        );

        $customCards = ['total_pool_amount', 'available_balance'];
        $remounted->set('preset', 'custom')
            ->set('summary_cards', $customCards);

        $customRemounted = Livewire::test(RoscaFundStatement::class);
        $this->assertSame($customCards, $customRemounted->get('summary_cards'));
    }

    public function test_duplicate_turn_order_and_payout_month_rejected_within_same_fund_only(): void
    {
        $this->actingAs($this->createSuperAdmin());

        $fundA = RoscaFund::create([
            'fund_name' => 'جمعية أدوار أ',
            'start_date' => '2026-01-01',
            'members_count' => 4,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $fundB = RoscaFund::create([
            'fund_name' => 'جمعية أدوار ب',
            'start_date' => '2026-01-01',
            'members_count' => 4,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $m1 = RoscaFundService::createMember([
            'rosca_fund_id' => $fundA->id,
            'member_type' => 'external',
            'full_name' => 'عضو أ1',
            'turn_order' => 1,
            'payout_month' => '2026-06-05', // Ignored; derived from fund start_date + turn_order
            'installments_count' => 4,
        ]);
        $this->assertSame('2026-01-01', $m1->payout_month?->toDateString());

        // Same turn_order in same fund => rejected
        try {
            RoscaFundService::createMember([
                'rosca_fund_id' => $fundA->id,
                'member_type' => 'external',
                'full_name' => 'عضو مكرر الدور',
                'turn_order' => 1,
                'installments_count' => 4,
            ]);
            $this->fail('Expected duplicate turn_order to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('turn_order', $e->errors());
        }

        // Direct assertion still guards duplicate payout_month in same fund
        try {
            RoscaFundService::assertUniqueTurnAndPayoutMonth($fundA, 2, '2026-01-28');
            $this->fail('Expected duplicate payout_month to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout_month', $e->errors());
        }

        // Same turn_order in a DIFFERENT fund => allowed and auto-calculated
        $otherFundMember = RoscaFundService::createMember([
            'rosca_fund_id' => $fundB->id,
            'member_type' => 'external',
            'full_name' => 'عضو ب1',
            'turn_order' => 1,
            'installments_count' => 4,
        ]);
        $this->assertSame(1, $otherFundMember->turn_order);
        $this->assertSame('2026-01-01', $otherFundMember->payout_month?->toDateString());

        // Updating m1 keeping its own turn_order ignores manual payout_month
        $updated = RoscaFundService::updateMember($m1, [
            'full_name' => 'عضو أ1 محدث',
            'turn_order' => 1,
            'payout_month' => '2026-09-15',
        ]);
        $this->assertSame('عضو أ1 محدث', $updated->full_name);
        $this->assertSame('2026-01-01', $updated->payout_month?->toDateString());

        // Changing turn_order automatically recalculates payout_month
        $movedTurn = RoscaFundService::updateMember($updated, [
            'turn_order' => 3,
        ]);
        $this->assertSame(3, $movedTurn->turn_order);
        $this->assertSame('2026-03-01', $movedTurn->payout_month?->toDateString());

        // Fund starting mid-month calculates turn 1 as start month and turn 3 as +2 months
        $laterFund = RoscaFund::create([
            'fund_name' => 'جمعية تبدأ مارس',
            'start_date' => '2026-03-15',
            'members_count' => 4,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        // Direct assertion still rejects payout_month earlier than fund start_date month
        try {
            RoscaFundService::assertUniqueTurnAndPayoutMonth($laterFund, 1, '2026-02-28');
            $this->fail('Expected payout_month before fund start month to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout_month', $e->errors());
        }

        $startMonthMember = RoscaFundService::createMember([
            'rosca_fund_id' => $laterFund->id,
            'member_type' => 'external',
            'full_name' => 'عضو شهر البداية',
            'turn_order' => 1,
            'payout_month' => '2026-02-01', // Ignored; auto-computed from start_date + turn_order
            'installments_count' => 4,
        ]);
        $this->assertSame('2026-03-01', $startMonthMember->payout_month?->toDateString());

        $thirdTurnMember = RoscaFundService::createMember([
            'rosca_fund_id' => $laterFund->id,
            'member_type' => 'external',
            'full_name' => 'عضو الدور الثالث',
            'turn_order' => 3,
            'installments_count' => 4,
        ]);
        $this->assertSame('2026-05-01', $thirdTurnMember->payout_month?->toDateString());
    }

    public function test_cancel_legacy_unsettled_payout_resets_only_unsettled_and_blocks_confirmed(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية إلغاء التاريخي',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        $legacyMember = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'مستلم تاريخي بالخطأ',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);
        DB::table('rosca_fund_members')
            ->where('id', $legacyMember->id)
            ->update(['has_received_payout' => true, 'payout_date' => '2026-01-10', 'payout_amount' => null]);
        $legacyMember->refresh();

        $fp = RoscaFundCalculator::payoutPreview($legacyMember)['fingerprint'];
        $cancelled = RoscaFundService::cancelLegacyUnsettledPayout($legacyMember, 'تم التحديد بالخطأ قبل التحديث', $fp, $admin);
        $this->assertFalse($cancelled->has_received_payout);
        $this->assertNull($cancelled->payout_date);
        $this->assertNull($cancelled->payout_amount);
        $this->assertSame(0, RoscaFundCalculator::fundSnapshot($fund->id)['unsettled_legacy_payouts_count']);

        // Confirmed payout cannot be cancelled via cancelLegacyUnsettledPayout
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $cancelled->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 2000,
            'payment_date' => '2026-01-15',
        ]);
        $confirmFp = RoscaFundCalculator::payoutPreview($cancelled->fresh())['fingerprint'];
        $confirmed = RoscaFundService::confirmMemberPayout($cancelled->fresh(), '2026-01-20', $confirmFp, $admin);

        $confirmedFp = RoscaFundCalculator::payoutPreview($confirmed)['fingerprint'];
        try {
            RoscaFundService::cancelLegacyUnsettledPayout($confirmed, 'محاولة عكس صرف مثبت', $confirmedFp, $admin);
            $this->fail('Expected confirmed payout cancellation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payout', $e->errors());
        }
    }

    public function test_member_create_and_edit_pages_surface_service_and_form_validation_errors_with_notifications(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية إشعارات الأخطاء',
            'start_date' => '2026-01-01',
            'members_count' => 14,
            'installment_type' => RoscaInstallmentType::VARIABLE,
            'status' => 'active',
        ]);

        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو مسدد 70 ألف',
            'turn_order' => 6,
            'installments_count' => 14,
            'monthly_installment' => 5000,
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 35000,
            'paid_amount' => 35000,
            'payment_date' => '2026-01-10',
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-02-01',
            'installment_order' => 2,
            'scheduled_amount' => 35000,
            'paid_amount' => 35000,
            'payment_date' => '2026-02-10',
        ]);

        $expectedVariableError = __('funds.rosca_fund_members.validation.obligation_below_paid_variable', [
            'member' => $member->full_name,
            'count' => 14,
            'monthly' => number_format(3500, 2),
            'obligation' => number_format(49000, 2),
            'paid' => number_format(70000, 2),
            'difference' => number_format(21000, 2),
            'vouchers' => 2,
            'min_installments' => 20,
            'min_monthly' => number_format(5000, 2),
        ]);

        // Variable fund obligation shortfall shows clear danger notification + inline monthly_installment error
        Livewire::test(EditRoscaFundMember::class, ['record' => $member->getKey()])
            ->fillForm([
                'installments_count' => 14,
                'monthly_installment' => 3500,
            ])
            ->call('save')
            ->assertHasFormErrors(['monthly_installment' => $expectedVariableError])
            ->assertNotified(__('funds.rosca_fund_members.notifications.save_failed_title'));

        // Fixed fund obligation shortfall highlights editable installments_count + danger notification
        $fixedFund = RoscaFund::create([
            'fund_name' => 'جمعية ثابتة لإشعار الالتزام',
            'start_date' => '2026-01-01',
            'members_count' => 10,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 3500,
            'status' => 'active',
        ]);

        $fixedMember = RoscaFundService::createMember([
            'rosca_fund_id' => $fixedFund->id,
            'member_type' => 'external',
            'full_name' => 'عضو ثابت مسدد',
            'turn_order' => 1,
            'installments_count' => 10,
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fixedFund->id,
            'rosca_fund_member_id' => $fixedMember->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 21000,
            'paid_amount' => 21000,
            'payment_date' => '2026-01-10',
        ]);

        Livewire::test(EditRoscaFundMember::class, ['record' => $fixedMember->getKey()])
            ->fillForm([
                'installments_count' => 4,
            ])
            ->call('save')
            ->assertHasFormErrors(['installments_count'])
            ->assertNotified(__('funds.rosca_fund_members.notifications.save_failed_title'));

        // Form-level validation error on EditRoscaFundMember triggers danger notification
        Livewire::test(EditRoscaFundMember::class, ['record' => $member->getKey()])
            ->fillForm([
                'full_name' => '',
            ])
            ->call('save')
            ->assertHasFormErrors(['full_name'])
            ->assertNotified(__('funds.rosca_fund_members.notifications.save_failed_title'));

        // Duplicate turn_order on CreateRoscaFundMember shows field error and danger notification
        Livewire::test(CreateRoscaFundMember::class)
            ->fillForm([
                'rosca_fund_id' => $fund->id,
                'member_type' => 'external',
                'full_name' => 'عضو جديد',
                'turn_order' => 6,
                'installments_count' => 14,
                'monthly_installment' => 3500,
                'status' => 'active',
            ])
            ->call('create')
            ->assertHasFormErrors(['turn_order'])
            ->assertNotified(__('funds.rosca_fund_members.notifications.save_failed_title'));
    }
}
