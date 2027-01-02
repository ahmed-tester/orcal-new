<?php

namespace Tests\Feature;

use App\Enums\FundPaymentStatus;
use App\Enums\RoscaAllocationMethod;
use App\Enums\RoscaInstallmentType;
use App\Enums\UserType;
use App\Filament\Resources\RoscaFundPayments\Pages\CreateRoscaFundPayment;
use App\Filament\Resources\RoscaFundPayments\Pages\EditRoscaFundPayment;
use App\Filament\Resources\RoscaFundPayments\Pages\ListRoscaFundPayments;
use App\Filament\Resources\RoscaFunds\Pages\EditRoscaFund;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use App\Services\Financial\Funds\RoscaFundStatementService;
use App\Services\Financial\Funds\RoscaPaymentBatchService;
use App\Services\Financial\Funds\RoscaPaymentHistory;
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

class RoscaBulkPaymentsAndConfirmTest extends TestCase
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

        foreach ([
            'view_any_rosca_fund',
            'view_any_rosca_fund_member',
            'view_any_rosca_fund_payment',
            'create_rosca_fund_payment',
            'update_rosca_fund_payment',
            'delete_rosca_fund_payment',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        if ($panel = Filament::getPanel('admin')) {
            Filament::setCurrentPanel($panel);
        }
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

    public function test_bulk_monthly_generation_creates_unpaid_records_skips_ineligible_and_avoids_n_plus_one(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية التوليد الشهري',
            'start_date' => '2026-01-01',
            'members_count' => 7,
            'installment_type' => RoscaInstallmentType::VARIABLE,
            'monthly_installment' => 0,
            'status' => 'active',
        ]);

        // 1. Eligible active member with 1 previous payment in Nov
        $eligible = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو مستحق',
            'turn_order' => 1,
            'installments_count' => 6,
            'monthly_installment' => 3500,
        ]);
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $eligible->id,
            'period_month' => '2026-11-01',
            'installment_order' => 1,
            'scheduled_amount' => 3500,
            'paid_amount' => 3500,
            'payment_date' => '2026-11-05',
        ]);

        // 2. Legacy member with total_final_amount = 0.00 in DB but positive monthly_installment (must NOT be falsely skipped)
        $legacyZeroTotal = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو تاريخي بلا إجمالي',
            'turn_order' => 2,
            'installments_count' => 6,
            'monthly_installment' => 1500,
        ]);
        DB::table('rosca_fund_members')->where('id', $legacyZeroTotal->id)->update(['total_final_amount' => 0.00]);

        // 3. Member who already has a record in Dec 2026 (must be skipped)
        $alreadyInMonth = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو لديه سجل ديسمبر',
            'turn_order' => 3,
            'installments_count' => 6,
            'monthly_installment' => 2000,
        ]);
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $alreadyInMonth->id,
            'period_month' => '2026-12-15',
            'installment_order' => 1,
            'scheduled_amount' => 2000,
            'paid_amount' => 0,
            'payment_date' => null,
        ]);

        // 4. Active member whose obligation is already fully paid (must be skipped)
        $fullyPaid = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو مكتمل السداد',
            'turn_order' => 4,
            'installments_count' => 2,
            'monthly_installment' => 1000,
        ]);
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $fullyPaid->id,
            'period_month' => '2026-10-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 1000,
            'payment_date' => '2026-10-05',
        ]);
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $fullyPaid->id,
            'period_month' => '2026-11-01',
            'installment_order' => 2,
            'scheduled_amount' => 1000,
            'paid_amount' => 1000,
            'payment_date' => '2026-11-05',
        ]);

        // 5. Member who reached max installments_count even though still unpaid
        $maxedCount = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو استوفى عدد الأقساط',
            'turn_order' => 5,
            'installments_count' => 1,
            'monthly_installment' => 1500,
        ]);
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $maxedCount->id,
            'period_month' => '2026-11-01',
            'installment_order' => 1,
            'scheduled_amount' => 1500,
            'paid_amount' => 500,
            'payment_date' => '2026-11-10',
        ]);

        // 6. Completed status member (must be skipped)
        RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو مكتمل الحالة',
            'turn_order' => 6,
            'installments_count' => 6,
            'monthly_installment' => 1000,
            'status' => 'completed',
        ]);

        $snapshotBefore = RoscaFundCalculator::fundSnapshot($fund->id);

        $preview = RoscaPaymentBatchService::previewGeneration($fund, '2026-12-20');
        $this->assertTrue($preview['can_generate']);
        $this->assertSame('2026-12-20', $preview['period_month']);
        $this->assertSame(2, $preview['to_create_count']);
        $this->assertSame(4, $preview['skipped_count']);
        $this->assertSame(1, $preview['skipped_breakdown']['existing_month']);
        $this->assertSame(1, $preview['skipped_breakdown']['completed_obligation']);
        $this->assertSame(1, $preview['skipped_breakdown']['max_installments_reached']);
        $this->assertSame(1, $preview['skipped_breakdown']['inactive']);
        $this->assertEquals(5000.00, $preview['total_scheduled_amount']);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $result = RoscaPaymentBatchService::generateForFund(
            fund: $fund,
            periodMonth: '2026-12-20',
            notes: 'دفعة ديسمبر',
            expectedFingerprint: $preview['fingerprint'],
            actor: $admin,
        );

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Only 1 locked SELECT on rosca_fund_members (no per-member N+1 inside creating() hook)
        $memberSelectQueries = collect($queries)->filter(
            fn (array $q) => str_contains(strtolower($q['query']), 'from "rosca_fund_members"')
                && ! str_contains(strtolower($q['query']), 'join "rosca_fund_members"')
        );
        $this->assertCount(1, $memberSelectQueries);

        $this->assertSame(2, $result['created_count']);
        $this->assertSame(4, $result['skipped_count']);
        $this->assertEquals(5000.00, $result['total_scheduled_amount']);

        $generated = RoscaFundPayment::findOrFail($result['created_ids'][0]);
        $this->assertSame($eligible->id, (int) $generated->rosca_fund_member_id);
        $this->assertSame('2026-12-20', $generated->period_month->toDateString());
        $this->assertSame(2, (int) $generated->installment_order);
        $this->assertEquals(3500.00, (float) $generated->scheduled_amount);
        $this->assertEquals(0.00, (float) $generated->paid_amount);
        $this->assertSame(FundPaymentStatus::UNPAID, $generated->payment_status);
        $this->assertNull($generated->payment_date);
        $this->assertNull($generated->received_by);
        $this->assertFalse($generated->is_bond_closed);

        // Unpaid generated records must NOT affect fund available balance or member paid totals
        $snapshotAfter = RoscaFundCalculator::fundSnapshot($fund->id);
        $this->assertSame($snapshotBefore['total_collected_cents'], $snapshotAfter['total_collected_cents']);
        $this->assertSame($snapshotBefore['available_balance_cents'], $snapshotAfter['available_balance_cents']);
        $this->assertEquals(3500.00, (float) $eligible->fresh()->paid_amount);

        // Re-running with stale fingerprint fails
        try {
            RoscaPaymentBatchService::generateForFund($fund, '2026-12-01', null, $preview['fingerprint'], $admin);
            $this->fail('Expected stale fingerprint to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rosca_fund_id', $e->errors());
        }

        // Re-running with fresh preview has 0 eligible members and fails cleanly
        $secondPreview = RoscaPaymentBatchService::previewGeneration($fund, '2026-12-01');
        $this->assertFalse($secondPreview['can_generate']);
        $this->assertSame(0, $secondPreview['to_create_count']);

        try {
            RoscaPaymentBatchService::generateForFund($fund, '2026-12-01', null, $secondPreview['fingerprint'], $admin);
            $this->fail('Expected empty generation to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rosca_fund_id', $e->errors());
        }

        // Inactive fund blocks generation
        DB::table('rosca_funds')->where('id', $fund->id)->update(['status' => 'closed']);
        $closedPreview = RoscaPaymentBatchService::previewGeneration($fund->fresh(), '2027-01-01');
        $this->assertFalse($closedPreview['can_generate']);
        $this->assertTrue($closedPreview['has_conflicts']);
        try {
            RoscaPaymentBatchService::generateForFund($fund->fresh(), '2027-01-01', null, $closedPreview['fingerprint'], $admin);
            $this->fail('Expected inactive fund generation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rosca_fund_id', $e->errors());
        }
    }

    public function test_confirm_payment_supports_partial_full_notes_preservation_and_deleted_record_guard(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية تأكيد السداد',
            'start_date' => '2026-01-01',
            'members_count' => 4,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 3000,
            'status' => 'active',
        ]);

        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو السداد الجزئي',
            'turn_order' => 1,
            'installments_count' => 4,
        ]);

        $preview = RoscaPaymentBatchService::previewGeneration($fund, '2026-12-01');
        $gen = RoscaPaymentBatchService::generateForFund($fund, '2026-12-01', 'ملاحظة التوليد الأصلية', $preview['fingerprint'], $admin);
        $payment = RoscaFundPayment::findOrFail($gen['created_ids'][0]);

        $fpInitial = RoscaPaymentBatchService::confirmationFingerprint($payment);

        // Zero amount rejected
        try {
            RoscaPaymentBatchService::confirmPayment($payment, 0, '2026-12-05', false, null, $fpInitial, $admin);
            $this->fail('Expected zero amount to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount_to_pay', $e->errors());
        }

        // Missing date rejected
        try {
            RoscaPaymentBatchService::confirmPayment($payment, 1000, '', false, null, $fpInitial, $admin);
            $this->fail('Expected empty payment_date to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_date', $e->errors());
        }

        // Cannot close bond on partial payment
        try {
            RoscaPaymentBatchService::confirmPayment($payment, 1000, '2026-12-05', true, null, $fpInitial, $admin);
            $this->fail('Expected closing partial bond to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('is_bond_closed', $e->errors());
        }

        // Partial payment with updateNotes = false preserves existing notes
        $partialResult = RoscaPaymentBatchService::confirmPayment($payment, 1000, '2026-12-05', false, null, $fpInitial, $admin);
        $afterPartial = $partialResult['payment'];
        $this->assertSame(FundPaymentStatus::PARTIAL, $afterPartial->payment_status);
        $this->assertEquals(1000.00, (float) $afterPartial->paid_amount);
        $this->assertEquals(1000.00, $partialResult['confirmed_amount']);
        $this->assertSame('ملاحظة التوليد الأصلية', $afterPartial->notes);
        $this->assertSame('2026-12-05', $afterPartial->payment_date->toDateString());
        $this->assertSame($admin->id, (int) $afterPartial->received_by);
        $this->assertEquals(1000.00, (float) $member->fresh()->paid_amount);
        $this->assertEquals(11000.00, (float) $member->fresh()->remaining_amount);

        // Stale fingerprint (double-click / concurrent tab) MUST fail without double-counting
        try {
            RoscaPaymentBatchService::confirmPayment($payment, 1000, '2026-12-05', false, null, $fpInitial, $admin);
            $this->fail('Expected stale confirmation fingerprint to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount_to_pay', $e->errors());
        }
        $this->assertEquals(1000.00, (float) $payment->fresh()->paid_amount);

        // Complete remaining 2,000 with bond closure and explicit notes update
        $fpPartial = RoscaPaymentBatchService::confirmationFingerprint($afterPartial);
        $fullResult = RoscaPaymentBatchService::confirmPayment($afterPartial, 2000, '2026-12-10', true, 'سداد الباقي', $fpPartial, $admin, updateNotes: true);
        $afterFull = $fullResult['payment'];
        $this->assertSame(FundPaymentStatus::PAID, $afterFull->payment_status);
        $this->assertEquals(3000.00, (float) $afterFull->paid_amount);
        $this->assertSame('سداد الباقي', $afterFull->notes);
        $this->assertTrue($afterFull->is_bond_closed);
        $this->assertEquals(3000.00, (float) $member->fresh()->paid_amount);
        $this->assertEquals(9000.00, (float) $member->fresh()->remaining_amount);
        $this->assertSame(300000, RoscaFundCalculator::fundSnapshot($fund->id)['available_balance_cents']);

        // Cannot confirm again after PAID/closed
        $fpFull = RoscaPaymentBatchService::confirmationFingerprint($afterFull);
        try {
            RoscaPaymentBatchService::confirmPayment($afterFull, 500, '2026-12-11', false, null, $fpFull, $admin);
            $this->fail('Expected confirming already-paid closed voucher to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount_to_pay', $e->errors());
        }

        // Concurrently deleted payment returns ValidationException (never ModelNotFoundException)
        $previewNext = RoscaPaymentBatchService::previewGeneration($fund, '2027-01-01');
        $genNext = RoscaPaymentBatchService::generateForFund($fund, '2027-01-01', null, $previewNext['fingerprint'], $admin);
        $deletedPayment = RoscaFundPayment::findOrFail($genNext['created_ids'][0]);
        $deletedFp = RoscaPaymentBatchService::confirmationFingerprint($deletedPayment);
        RoscaFundService::deletePayments([$deletedPayment]);

        try {
            RoscaPaymentBatchService::confirmPayment($deletedPayment, 3000, '2027-01-05', false, null, $deletedFp, $admin);
            $this->fail('Expected deleted payment confirmation to fail with ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount_to_pay', $e->errors());
        }
    }

    public function test_authorization_is_enforced_at_service_and_livewire_boundaries(): void
    {
        $admin = $this->createSuperAdmin();
        $viewerOnly = $this->createUserWithPermissions(['view_any_rosca_fund_payment']);

        $this->actingAs($admin);
        $fund = RoscaFund::create([
            'fund_name' => 'جمعية الصلاحيات',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو الصلاحية',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        $preview = RoscaPaymentBatchService::previewGeneration($fund, '2026-12-01');

        // Viewer without create_rosca_fund_payment cannot generate
        $this->actingAs($viewerOnly);
        try {
            RoscaPaymentBatchService::generateForFund($fund, '2026-12-01', null, $preview['fingerprint'], $viewerOnly);
            $this->fail('Expected unauthorized generate to fail.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Generate as admin, then confirm as viewerOnly => must fail
        $this->actingAs($admin);
        $gen = RoscaPaymentBatchService::generateForFund($fund, '2026-12-01', null, $preview['fingerprint'], $admin);
        $payment = RoscaFundPayment::findOrFail($gen['created_ids'][0]);
        $fp = RoscaPaymentBatchService::confirmationFingerprint($payment);

        $this->actingAs($viewerOnly);
        try {
            RoscaPaymentBatchService::confirmPayment($payment, 1000, '2026-12-05', false, null, $fp, $viewerOnly);
            $this->fail('Expected unauthorized confirm to fail.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        Livewire::test(ListRoscaFundPayments::class)
            ->assertActionHidden('generateFundPayments')
            ->assertTableActionHidden('confirmPayment', $payment);
    }

    public function test_livewire_modals_populate_and_refresh_fingerprint_automatically_and_halt_on_error(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية اختبار الواجهة',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 2500,
            'status' => 'active',
        ]);
        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو المودال',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        // Pre-filter page by single fund: mountAction must auto-fill rosca_fund_id & fingerprint,
        // and changing period_month must auto-refresh fingerprint via afterStateUpdated without manual injection!
        Livewire::test(ListRoscaFundPayments::class)
            ->set('roscaFundId', (string) $fund->id)
            ->assertActionVisible('generateFundPayments')
            ->mountAction('generateFundPayments')
            ->assertActionDataSet(['rosca_fund_id' => $fund->id])
            ->setActionData([
                'period_month' => '2026-12-01',
                'notes' => 'توليد واجهة تلقائي',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionNotMounted('generateFundPayments');

        $payment = RoscaFundPayment::query()->where('rosca_fund_member_id', $member->id)->firstOrFail();
        $this->assertSame(FundPaymentStatus::UNPAID, $payment->payment_status);
        $this->assertSame('2026-12-01', $payment->period_month->toDateString());

        // Re-mounting for same month with 0 eligible members must HALT modal cleanly with danger notification
        Livewire::test(ListRoscaFundPayments::class)
            ->set('roscaFundId', (string) $fund->id)
            ->mountAction('generateFundPayments')
            ->setActionData(['period_month' => '2026-12-01'])
            ->callMountedAction()
            ->assertActionHalted('generateFundPayments')
            ->assertNotified(__('funds.rosca_fund_payments.validation.nothing_to_generate'));

        // Partial confirmation via mounted table action WITHOUT manual fingerprint injection
        Livewire::test(ListRoscaFundPayments::class)
            ->assertTableActionVisible('confirmPayment', $payment)
            ->mountTableAction('confirmPayment', $payment)
            ->assertTableActionDataSet(['amount_to_pay' => 2500.0])
            ->setTableActionData([
                'amount_to_pay' => 1000,
                'payment_date' => '2026-12-10',
                'notes' => 'دفعة أولى من الواجهة',
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $payment->refresh();
        $this->assertSame(FundPaymentStatus::PARTIAL, $payment->payment_status);
        $this->assertEquals(1000.00, (float) $payment->paid_amount);

        // Second confirmation pre-fills remaining 1,500 automatically and completes to PAID
        Livewire::test(ListRoscaFundPayments::class)
            ->assertTableActionVisible('confirmPayment', $payment)
            ->assertTableActionVisible('edit', $payment)
            ->mountTableAction('confirmPayment', $payment)
            ->assertTableActionDataSet(['amount_to_pay' => 1500.0])
            ->setTableActionData([
                'payment_date' => '2026-12-12',
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $payment->refresh();
        $this->assertSame(FundPaymentStatus::PAID, $payment->payment_status);
        $this->assertEquals(2500.00, (float) $payment->paid_amount);
        $this->assertFalse($payment->is_bond_closed);
        $this->assertSame($admin->id, (int) $payment->received_by);

        // Both confirm and edit buttons hide once PAID
        Livewire::test(ListRoscaFundPayments::class)
            ->assertTableActionHidden('confirmPayment', $payment)
            ->assertTableActionHidden('edit', $payment);

        // Cross-fund mismatch blocks generation
        $otherFund = RoscaFund::create([
            'fund_name' => 'جمعية ثانية',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        DB::table('rosca_fund_payments')->where('id', $payment->id)->update(['rosca_fund_id' => $otherFund->id]);
        $mismatchPreview = RoscaPaymentBatchService::previewGeneration($fund, '2027-01-01');
        $this->assertFalse($mismatchPreview['can_generate']);
        $this->assertTrue($mismatchPreview['has_conflicts']);
    }

    public function test_partial_payments_across_months_preserve_separate_receipts_receivers_and_statement_periods(): void
    {
        $collectorA = $this->createUserWithPermissions([
            'view_any_rosca_fund_payment',
            'create_rosca_fund_payment',
            'update_rosca_fund_payment',
        ]);
        $collectorB = $this->createUserWithPermissions([
            'view_any_rosca_fund_payment',
            'update_rosca_fund_payment',
        ]);

        $this->actingAs($collectorA);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية الفترات الجزئية',
            'start_date' => '2026-12-01',
            'members_count' => 3,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 3000,
            'status' => 'active',
        ]);
        RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو الدفعتين',
            'turn_order' => 1,
            'installments_count' => 3,
        ]);

        $preview = RoscaPaymentBatchService::previewGeneration($fund, '2026-12-01');
        $gen = RoscaPaymentBatchService::generateForFund($fund, '2026-12-01', null, $preview['fingerprint'], $collectorA);
        $payment = RoscaFundPayment::findOrFail($gen['created_ids'][0]);

        // Collector A collects 1,000 on Dec 28
        $fp1 = RoscaPaymentBatchService::confirmationFingerprint($payment);
        $afterDec = RoscaPaymentBatchService::confirmPayment($payment, 1000, '2026-12-28', false, null, $fp1, $collectorA)['payment'];

        // Collector B collects remaining 2,000 on Jan 5
        $this->actingAs($collectorB);
        $fp2 = RoscaPaymentBatchService::confirmationFingerprint($afterDec);
        $afterJan = RoscaPaymentBatchService::confirmPayment($afterDec, 2000, '2027-01-05', false, null, $fp2, $collectorB)['payment'];

        $receipts = RoscaPaymentHistory::receipts($afterJan);
        $this->assertCount(2, $receipts);
        $this->assertSame(100000, $receipts[0]['amount_cents']);
        $this->assertSame('2026-12-28', $receipts[0]['date']);
        $this->assertSame($collectorA->id, $receipts[0]['received_by']);
        $this->assertSame(200000, $receipts[1]['amount_cents']);
        $this->assertSame('2027-01-05', $receipts[1]['date']);
        $this->assertSame($collectorB->id, $receipts[1]['received_by']);

        // December statement sees ONLY 1,000 on Dec 28
        $decStatement = RoscaFundStatementService::buildStatement($fund, [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]);
        $this->assertEquals(1000.00, $decStatement['summary']['period_collected']);
        $this->assertCount(1, $decStatement['payments']);
        $this->assertEquals(1000.00, $decStatement['payments'][0]['paid_amount']);
        $this->assertSame('2026-12-28', $decStatement['payments'][0]['payment_date']);

        // January statement sees ONLY 2,000 on Jan 5
        $janStatement = RoscaFundStatementService::buildStatement($fund, [
            'date_from' => '2027-01-01',
            'date_to' => '2027-01-31',
        ]);
        $this->assertEquals(2000.00, $janStatement['summary']['period_collected']);
        $this->assertCount(1, $janStatement['payments']);
        $this->assertEquals(2000.00, $janStatement['payments'][0]['paid_amount']);
        $this->assertSame('2027-01-05', $janStatement['payments'][0]['payment_date']);

        // Full fund balance equals 3,000
        $this->assertSame(300000, RoscaFundCalculator::fundSnapshot($fund->id)['available_balance_cents']);
    }

    public function test_manual_create_and_edit_pages_surface_validation_errors_guard_duplicates_fingerprint_receiver_and_zeroing(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية التعديل اليدوي',
            'start_date' => '2026-12-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 2000,
            'status' => 'active',
        ]);
        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو التعديل',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        $preview = RoscaPaymentBatchService::previewGeneration($fund, '2026-12-01');
        $gen = RoscaPaymentBatchService::generateForFund($fund, '2026-12-01', null, $preview['fingerprint'], $admin);
        $payment = RoscaFundPayment::findOrFail($gen['created_ids'][0]);

        // Duplicate manual creation for same month is rejected WITH visible form error + notification
        Livewire::test(CreateRoscaFundPayment::class)
            ->fillForm([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-12-10',
                'installment_order' => 2,
                'scheduled_amount' => 2000,
                'paid_amount' => 2000,
                'payment_date' => '2026-12-10',
            ])
            ->call('create')
            ->assertHasFormErrors(['period_month'])
            ->assertNotified(__('funds.rosca_fund_payments.validation.installment_already_exists'));

        // Paying generated unpaid voucher via EditRoscaFundPayment records received_by and appends receipt
        Livewire::test(EditRoscaFundPayment::class, ['record' => $payment->getKey()])
            ->fillForm([
                'paid_amount' => 1000,
                'payment_date' => '2026-12-15',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $payment->refresh();
        $this->assertSame($admin->id, (int) $payment->received_by);
        $this->assertSame(FundPaymentStatus::PARTIAL, $payment->payment_status);
        $this->assertCount(1, RoscaPaymentHistory::receipts($payment));

        // Stale fingerprint on EditRoscaFundPayment (after concurrent note change) is rejected VISIBLY
        $editComponent = Livewire::test(EditRoscaFundPayment::class, ['record' => $payment->getKey()]);
        $fp = RoscaPaymentBatchService::confirmationFingerprint($payment);
        RoscaPaymentBatchService::confirmPayment($payment, 1000, '2026-12-20', false, 'تأكيد متزامن', $fp, $admin, updateNotes: true);

        $editComponent
            ->fillForm(['notes' => 'تعديل قديم متعارض'])
            ->call('save')
            ->assertHasFormErrors(['paid_amount'])
            ->assertNotified(__('funds.rosca_funds.validation.preview_stale'));

        // Multi-receipt voucher blocks amount/date edits with visible error, but allows notes-only edit
        $payment->refresh();
        $this->assertCount(2, RoscaPaymentHistory::receipts($payment));

        Livewire::test(EditRoscaFundPayment::class, ['record' => $payment->getKey()])
            ->fillForm(['paid_amount' => 1500])
            ->call('save')
            ->assertHasFormErrors(['paid_amount'])
            ->assertNotified(__('funds.rosca_fund_payments.validation.multiple_receipts_immutable'));

        Livewire::test(EditRoscaFundPayment::class, ['record' => $payment->getKey()])
            ->fillForm(['notes' => 'ملاحظة محدثة بأمان'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('ملاحظة محدثة بأمان', $payment->fresh()->notes);

        // Zeroing a single-receipt voucher clears BOTH received_by and payment_date so period statements ignore it
        $nextPreview = RoscaPaymentBatchService::previewGeneration($fund, '2027-01-01');
        $nextGen = RoscaPaymentBatchService::generateForFund($fund, '2027-01-01', null, $nextPreview['fingerprint'], $admin);
        $singlePayment = RoscaFundPayment::findOrFail($nextGen['created_ids'][0]);
        $singleFp = RoscaPaymentBatchService::confirmationFingerprint($singlePayment);
        $singlePayment = RoscaPaymentBatchService::confirmPayment($singlePayment, 2000, '2027-01-10', false, null, $singleFp, $admin)['payment'];

        Livewire::test(EditRoscaFundPayment::class, ['record' => $singlePayment->getKey()])
            ->fillForm(['paid_amount' => 0])
            ->call('save')
            ->assertHasNoFormErrors();

        $singlePayment->refresh();
        $this->assertEquals(0.00, (float) $singlePayment->paid_amount);
        $this->assertNull($singlePayment->received_by);
        $this->assertNull($singlePayment->payment_date);
        $this->assertSame([], RoscaPaymentHistory::receipts($singlePayment));

        $janStatement = RoscaFundStatementService::buildStatement($fund, [
            'date_from' => '2027-01-01',
            'date_to' => '2027-01-31',
        ]);
        $this->assertEquals(0.00, $janStatement['summary']['period_collected']);
        $this->assertCount(0, $janStatement['payments']);
    }

    public function test_internal_write_guard_period_before_start_overpayment_warning_and_modal_submit_disable(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        // Unauthorized caller cannot invoke RoscaFundService::runInternalWrite even inside a transaction
        $threw = false;
        try {
            DB::transaction(fn () => RoscaFundService::runInternalWrite(fn () => null));
        } catch (\LogicException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'Expected LogicException for unauthorized runInternalWrite caller.');

        // Period before fund start_date is rejected with translated message
        $futureFund = RoscaFund::create([
            'fund_name' => 'جمعية مستقبلية',
            'start_date' => '2027-03-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $futureFund->id,
            'member_type' => 'external',
            'full_name' => 'عضو مستقبلي',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        $earlyPreview = RoscaPaymentBatchService::previewGeneration($futureFund, '2027-02-01');
        $this->assertFalse($earlyPreview['can_generate']);
        $this->assertContains(
            __('funds.rosca_fund_payments.validation.period_before_fund_start', ['start' => '2027-03-01']),
            $earlyPreview['conflicts'],
        );

        // Generate valid March record, then verify overpayment above voucher scheduled amount is rejected
        $marchPreview = RoscaPaymentBatchService::previewGeneration($futureFund, '2027-03-01');
        $this->assertTrue($marchPreview['can_generate']);
        $gen = RoscaPaymentBatchService::generateForFund($futureFund, '2027-03-01', null, $marchPreview['fingerprint'], $admin);
        $payment = RoscaFundPayment::findOrFail($gen['created_ids'][0]);

        $overPreview = RoscaPaymentBatchService::previewConfirmation($payment, 2500.0);
        $this->assertTrue($overPreview['exceeds_voucher_scheduled']);
        $this->assertTrue($overPreview['exceeds_member_obligation']);
        $this->assertEquals(500.00, $overPreview['member_projected_excess']);

        try {
            RoscaPaymentBatchService::confirmPayment(
                $payment,
                2500.0,
                '2027-03-05',
                false,
                null,
                $overPreview['fingerprint'],
                $admin,
            );
            $this->fail('Expected overpayment above voucher scheduled amount to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount_to_pay', $e->errors());
        }
        $this->assertEquals(0.00, (float) $payment->fresh()->paid_amount);
        $this->assertEquals(0.00, (float) $member->fresh()->paid_amount);

        // Modal submit action is disabled when fund has 0 eligible members (e.g. already generated for 2027-03)
        $emptyFund = RoscaFund::create([
            'fund_name' => 'جمعية بلا أعضاء',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        $component = Livewire::test(ListRoscaFundPayments::class)
            ->set('roscaFundId', (string) $emptyFund->id)
            ->mountAction('generateFundPayments');

        $submitAction = $component->instance()->getMountedAction()?->getModalSubmitAction();
        $this->assertNotNull($submitAction);
        $this->assertTrue($submitAction->isDisabled());
    }

    public function test_manual_payment_auto_fills_next_installment_order_and_blocks_duplicate_order_across_months(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية منع تكرار رقم القسط',
            'start_date' => '2026-12-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 500,
            'status' => 'active',
        ]);
        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو رقم القسط',
            'turn_order' => 1,
            'installments_count' => 2,
        ]);

        // First payment in 2026-12 with installment_order = 1
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-12-01',
            'installment_order' => 1,
            'scheduled_amount' => 500,
            'paid_amount' => 500,
            'payment_date' => '2026-12-05',
        ]);

        // Selecting member in CreateRoscaFundPayment auto-fills installment_order = 2,
        // and forcing installment_order = 1 in a DIFFERENT month (2027-01) is blocked by form validation!
        Livewire::test(CreateRoscaFundPayment::class)
            ->fillForm([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
            ])
            ->assertFormSet(['installment_order' => 2])
            ->fillForm([
                'period_month' => '2027-01-01',
                'installment_order' => 1,
                'paid_amount' => 500,
                'payment_date' => '2027-01-05',
            ])
            ->call('create')
            ->assertHasFormErrors(['installment_order']);

        // Direct service call with duplicate installment_order = 1 in 2027-01 is also rejected
        try {
            RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2027-01-01',
                'installment_order' => 1,
                'scheduled_amount' => 500,
                'paid_amount' => 500,
                'payment_date' => '2027-01-05',
            ]);
            $this->fail('Expected duplicate installment_order across months to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('installment_order', $e->errors());
        }

        // Creating 2027-01 with installment_order = 2 succeeds (even if > installments_count = 3 is also allowed)
        $second = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2027-01-01',
            'installment_order' => 2,
            'scheduled_amount' => 500,
            'paid_amount' => 500,
            'payment_date' => '2027-01-05',
        ]);
        $this->assertSame(2, (int) $second->installment_order);

        $third = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2027-02-01',
            'installment_order' => 3,
            'scheduled_amount' => 500,
            'paid_amount' => 500,
            'payment_date' => '2027-02-05',
        ]);
        $this->assertSame(3, (int) $third->installment_order);
    }

    public function test_full_fund_generation_creates_all_months_from_start_date_skips_existing_and_works_in_modal(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        // 4-month fixed fund: 2026-01 through 2026-04
        $fund = RoscaFund::create([
            'fund_name' => 'جمعية التوليد الكامل',
            'start_date' => '2026-01-01',
            'members_count' => 4,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        // Member A: 4 installments, no existing records -> should create 4 (2026-01..2026-04, orders 1..4)
        $memberA = RoscaFundMember::create([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو كامل المدة',
            'turn_order' => 1,
            'installments_count' => 4,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        // Member B: 4 installments, already has 2026-01 (#1) and 2026-02 (#2) -> should create 2 (2026-03..2026-04, orders 3..4)
        $memberB = RoscaFundMember::create([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو بسجلين سابقين',
            'turn_order' => 2,
            'installments_count' => 4,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $memberB->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 1000,
            'payment_date' => '2026-01-05',
        ]);
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $memberB->id,
            'period_month' => '2026-02-01',
            'installment_order' => 2,
            'scheduled_amount' => 1000,
            'paid_amount' => 0,
        ]);

        // Member C: only 2 installments_count in a 4-month fund -> should create 2 (2026-01..2026-02, orders 1..2)
        $memberC = RoscaFundMember::create([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو بقسطين فقط',
            'turn_order' => 3,
            'installments_count' => 2,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        // Member D: inactive -> skipped across all 4 months
        RoscaFundMember::create([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو غير نشط',
            'turn_order' => 4,
            'installments_count' => 4,
            'monthly_installment' => 1000,
            'status' => 'inactive',
        ]);

        $preview = RoscaPaymentBatchService::previewGeneration($fund, null, RoscaPaymentBatchService::SCOPE_FULL_FUND);

        $this->assertSame(RoscaPaymentBatchService::SCOPE_FULL_FUND, $preview['scope']);
        $this->assertSame(4, $preview['months_count']);
        $this->assertSame('2026-01-01 → 2026-04-01', $preview['period_label']);
        $this->assertSame(4, count($preview['rows'])); // 1 summary row per member
        $this->assertSame(8, $preview['to_create_count']); // 4 + 2 + 2 + 0
        $this->assertSame(8, $preview['skipped_count']); // 0 + 2 + 2 + 4
        $this->assertEquals(8000.00, $preview['total_scheduled_amount']);
        $this->assertTrue($preview['can_generate']);

        // Execute through Livewire modal with generation_scope = full_fund
        Livewire::test(ListRoscaFundPayments::class)
            ->set('roscaFundId', (string) $fund->id)
            ->mountAction('generateFundPayments')
            ->setActionData([
                'generation_scope' => RoscaPaymentBatchService::SCOPE_FULL_FUND,
                'notes' => 'توليد كامل الجمعية',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertActionNotMounted('generateFundPayments');

        // Verify Member A got 4 unpaid records (2026-01..2026-04, orders 1..4)
        $aPayments = RoscaFundPayment::query()
            ->where('rosca_fund_member_id', $memberA->id)
            ->orderBy('installment_order')
            ->get();
        $this->assertCount(4, $aPayments);
        $this->assertSame(['2026-01', '2026-02', '2026-03', '2026-04'], $aPayments->map(fn ($p) => $p->period_month->format('Y-m'))->all());
        $this->assertSame([1, 2, 3, 4], $aPayments->pluck('installment_order')->all());
        $this->assertTrue($aPayments->every(fn ($p) => $p->payment_status === FundPaymentStatus::UNPAID && (float) $p->paid_amount === 0.0));

        // Verify Member B kept existing 2 and got 2026-03 (#3) and 2026-04 (#4)
        $bPayments = RoscaFundPayment::query()
            ->where('rosca_fund_member_id', $memberB->id)
            ->orderBy('installment_order')
            ->get();
        $this->assertCount(4, $bPayments);
        $this->assertSame(['2026-01', '2026-02', '2026-03', '2026-04'], $bPayments->map(fn ($p) => $p->period_month->format('Y-m'))->all());
        $this->assertSame([1, 2, 3, 4], $bPayments->pluck('installment_order')->all());

        // Verify Member C stopped at installments_count = 2
        $cPayments = RoscaFundPayment::query()
            ->where('rosca_fund_member_id', $memberC->id)
            ->orderBy('installment_order')
            ->get();
        $this->assertCount(2, $cPayments);
        $this->assertSame(['2026-01', '2026-02'], $cPayments->map(fn ($p) => $p->period_month->format('Y-m'))->all());

        // Second full-fund preview has nothing left to generate
        $secondPreview = RoscaPaymentBatchService::previewGeneration($fund, null, RoscaPaymentBatchService::SCOPE_FULL_FUND);
        $this->assertSame(0, $secondPreview['to_create_count']);
        $this->assertFalse($secondPreview['can_generate']);
    }

    public function test_full_fund_fills_missing_orders_without_changing_existing_records(): void
    {
        $this->actingAs($this->createSuperAdmin());
        $fund = RoscaFund::create([
            'fund_name' => 'Gaps',
            'start_date' => '2026-01-01',
            'members_count' => 4,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        $members = [];
        $originals = [];
        foreach ([1 => [1, 3], 2 => [4]] as $turn => $orders) {
            $member = RoscaFundMember::create([
                'rosca_fund_id' => $fund->id,
                'member_type' => 'external',
                'full_name' => 'Member '.$turn,
                'turn_order' => $turn,
                'installments_count' => 4,
                'monthly_installment' => 1000,
                'status' => 'active',
            ]);
            $members[] = $member;
            foreach ($orders as $order) {
                $originals[] = RoscaFundService::savePayment([
                    'rosca_fund_id' => $fund->id,
                    'rosca_fund_member_id' => $member->id,
                    'period_month' => "2026-0{$order}-01",
                    'installment_order' => $order,
                    'scheduled_amount' => 1000,
                    'paid_amount' => 0,
                ])->fresh();
            }
        }

        $scope = RoscaPaymentBatchService::SCOPE_FULL_FUND;
        $plan = RoscaPaymentBatchService::previewGeneration($fund, null, $scope);
        $this->assertSame([2, 4, 1, 2, 3], array_column($plan['items'], 'installment_order'));
        $this->assertEquals(5000, $plan['total_scheduled_amount']);
        $result = RoscaPaymentBatchService::generateForFund($fund, null, null, $plan['fingerprint'], scope: $scope);
        $this->assertSame(5, $result['created_count']);
        foreach ($members as $member) {
            $payments = RoscaFundPayment::where('rosca_fund_member_id', $member->id)->orderBy('period_month')->get();
            $this->assertSame([1, 2, 3, 4], $payments->pluck('installment_order')->all());
            $this->assertSame(['01', '02', '03', '04'], $payments->map(fn ($p) => $p->period_month->format('m'))->all());
        }
        foreach ($originals as $original) {
            $this->assertSame($original->getAttributes(), $original->fresh()->getAttributes());
        }
        $this->assertFalse(RoscaPaymentBatchService::previewGeneration($fund, null, $scope)['can_generate']);
    }

    public function test_generation_preserves_selected_day_clamps_short_months_and_rejects_dates_before_fund_start(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        // Non-leap year fund: 2027-01-01 (4 months)
        $fund = RoscaFund::create([
            'fund_name' => 'جمعية تثبيت اليوم 2027',
            'start_date' => '2027-01-01',
            'members_count' => 4,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        $member = RoscaFundMember::create([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو اليوم 29',
            'turn_order' => 1,
            'installments_count' => 4,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);

        // Reject 2026-12-29 (< 2027-01-01) in BOTH single_month and full_fund
        $beforeSingle = RoscaPaymentBatchService::previewGeneration($fund, '2026-12-29', RoscaPaymentBatchService::SCOPE_SINGLE_MONTH);
        $this->assertFalse($beforeSingle['can_generate']);
        $this->assertTrue($beforeSingle['has_conflicts']);

        $beforeFull = RoscaPaymentBatchService::previewGeneration($fund, '2026-12-29', RoscaPaymentBatchService::SCOPE_FULL_FUND);
        $this->assertFalse($beforeFull['can_generate']);
        $this->assertTrue($beforeFull['has_conflicts']);

        // Full-fund with day 29 chosen from 2027-02-28? No, choose 2027-01-29 -> 2027-01-29, 2027-02-28, 2027-03-29, 2027-04-29
        $plan29 = RoscaPaymentBatchService::previewGeneration($fund, '2027-03-29', RoscaPaymentBatchService::SCOPE_FULL_FUND);
        $this->assertTrue($plan29['can_generate']);
        $this->assertSame('2027-01-29 → 2027-04-29', $plan29['period_label']);
        $this->assertSame(
            ['2027-01-29', '2027-02-28', '2027-03-29', '2027-04-29'],
            array_column($plan29['items'], 'period_month'),
        );

        // Full-fund with day 31 -> 2027-01-31, 2027-02-28, 2027-03-31, 2027-04-30
        $plan31 = RoscaPaymentBatchService::previewGeneration($fund, '2027-01-31', RoscaPaymentBatchService::SCOPE_FULL_FUND);
        $this->assertSame(
            ['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'],
            array_column($plan31['items'], 'period_month'),
        );
        $this->assertNotSame($plan29['fingerprint'], $plan31['fingerprint']);

        // Generate using day 29 and verify persisted dates
        $res = RoscaPaymentBatchService::generateForFund(
            fund: $fund,
            periodMonth: '2027-03-29',
            notes: null,
            expectedFingerprint: $plan29['fingerprint'],
            actor: $admin,
            scope: RoscaPaymentBatchService::SCOPE_FULL_FUND,
        );
        $this->assertSame(4, $res['created_count']);
        $savedDates = RoscaFundPayment::where('rosca_fund_member_id', $member->id)
            ->orderBy('installment_order')
            ->get()
            ->map(fn ($p) => $p->period_month->toDateString())
            ->all();
        $this->assertSame(['2027-01-29', '2027-02-28', '2027-03-29', '2027-04-29'], $savedDates);

        // Leap year 2028: Feb gets 29
        $leapFund = RoscaFund::create([
            'fund_name' => 'جمعية سنة كبيسة 2028',
            'start_date' => '2028-01-15',
            'members_count' => 3,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 500,
            'status' => 'active',
        ]);
        RoscaFundMember::create([
            'rosca_fund_id' => $leapFund->id,
            'member_type' => 'external',
            'full_name' => 'عضو كبيس',
            'turn_order' => 1,
            'installments_count' => 3,
            'monthly_installment' => 500,
            'status' => 'active',
        ]);

        $leapPlan = RoscaPaymentBatchService::previewGeneration($leapFund, '2028-01-29', RoscaPaymentBatchService::SCOPE_FULL_FUND);
        $this->assertSame(
            ['2028-01-29', '2028-02-29', '2028-03-29'],
            array_column($leapPlan['items'], 'period_month'),
        );

        // First month clamped to start_date when chosen date is in month 2 with smaller day (2028-02-10 vs start 2028-01-15)
        $clampedPlan = RoscaPaymentBatchService::previewGeneration($leapFund, '2028-02-10', RoscaPaymentBatchService::SCOPE_FULL_FUND);
        $this->assertTrue($clampedPlan['can_generate']);
        $this->assertSame(
            ['2028-01-15', '2028-02-10', '2028-03-10'],
            array_column($clampedPlan['items'], 'period_month'),
        );
    }

    public function test_edit_keeps_existing_legacy_allocation_methods(): void
    {
        $this->actingAs($this->createSuperAdmin());
        foreach ([RoscaAllocationMethod::LOTTERY, RoscaAllocationMethod::PREARRANGED] as $method) {
            $fund = RoscaFund::create([
                'fund_name' => $method->value,
                'start_date' => '2026-01-01',
                'members_count' => 4,
                'installment_type' => RoscaInstallmentType::FIXED,
                'monthly_installment' => 1000,
                'allocation_method' => $method,
                'status' => 'active',
            ]);
            Livewire::test(EditRoscaFund::class, ['record' => $fund->getRouteKey()])
                ->fillForm(['notes' => 'Updated'])
                ->call('save')
                ->assertHasNoFormErrors();
            $this->assertSame('Updated', $fund->refresh()->notes);
            $this->assertSame($method, $fund->allocation_method);
        }
    }

    public function test_duplicate_month_is_blocked_across_manual_different_days_and_edit_while_different_year_succeeds(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية منع تكرار الشهر',
            'start_date' => '2026-05-01',
            'members_count' => 14,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو شهر واحد',
            'turn_order' => 1,
            'installments_count' => 14,
        ]);

        // Date before fund start_date is rejected on manual creation
        try {
            RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-04-20',
                'installment_order' => 1,
                'scheduled_amount' => 1000,
                'paid_amount' => 1000,
                'payment_date' => '2026-04-20',
            ]);
            $this->fail('Expected period before fund start to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('period_month', $e->errors());
        }

        // First manual payment in May 2026 succeeds
        $may2026 = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-05-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 500,
            'payment_date' => '2026-05-02',
        ]);

        // Second manual payment in same month (different day & different order) MUST fail
        try {
            RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-05-20',
                'installment_order' => 2,
                'scheduled_amount' => 1000,
                'paid_amount' => 500,
                'payment_date' => '2026-05-20',
            ]);
            $this->fail('Expected second manual payment in same month to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('period_month', $e->errors());
        }

        // Livewire CreateRoscaFundPayment also blocks same month on a different day
        Livewire::test(CreateRoscaFundPayment::class)
            ->fillForm([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-05-15',
                'installment_order' => 2,
                'scheduled_amount' => 1000,
                'paid_amount' => 1000,
                'payment_date' => '2026-05-15',
            ])
            ->call('create')
            ->assertHasFormErrors(['period_month']);

        // Same calendar month in a different year (May 2027) succeeds
        $may2027 = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2027-05-01',
            'installment_order' => 2,
            'scheduled_amount' => 1000,
            'paid_amount' => 0,
        ]);
        $this->assertSame('2027-05-01', $may2027->period_month->toDateString());

        // Editing May 2027 to move into May 2026 is blocked
        try {
            RoscaFundService::savePayment([
                'period_month' => '2026-05-18',
                'payment_fingerprint' => RoscaPaymentBatchService::confirmationFingerprint($may2027),
            ], $may2027);
            $this->fail('Expected moving voucher into occupied month to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('period_month', $e->errors());
        }

        // Editing May 2026 to another day inside the SAME month succeeds (excludes itself)
        $updatedMay = RoscaFundService::savePayment([
            'period_month' => '2026-05-10',
            'payment_fingerprint' => RoscaPaymentBatchService::confirmationFingerprint($may2026),
        ], $may2026);
        $this->assertSame('2026-05-10', $updatedMay->period_month->toDateString());

        // Inactive member cannot receive a new manual voucher
        $inactiveMember = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو غير نشط',
            'turn_order' => 2,
            'installments_count' => 14,
            'status' => 'completed',
        ]);
        try {
            RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $inactiveMember->id,
                'period_month' => '2026-06-01',
                'installment_order' => 1,
                'scheduled_amount' => 1000,
                'paid_amount' => 1000,
                'payment_date' => '2026-06-01',
            ]);
            $this->fail('Expected inactive member payment creation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rosca_fund_member_id', $e->errors());
        }

        // Inactive fund cannot receive a new manual voucher
        DB::table('rosca_funds')->where('id', $fund->id)->update(['status' => 'closed']);
        try {
            RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-06-01',
                'installment_order' => 3,
                'scheduled_amount' => 1000,
                'paid_amount' => 1000,
                'payment_date' => '2026-06-01',
            ]);
            $this->fail('Expected inactive fund payment creation to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rosca_fund_id', $e->errors());
        }
    }

    public function test_single_month_generation_and_manual_form_fill_order_gaps_and_block_historical_duplicate_months(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية فجوات الأقساط والتكرار التاريخي',
            'start_date' => '2026-01-01',
            'members_count' => 3,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 1000,
            'status' => 'active',
        ]);
        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو الفجوة',
            'turn_order' => 1,
            'installments_count' => 3,
        ]);

        // Existing orders 1 and 3 (gap at order 2)
        $first = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 1000,
            'paid_amount' => 0,
        ]);
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-03-01',
            'installment_order' => 3,
            'scheduled_amount' => 1000,
            'paid_amount' => 0,
        ]);

        // Manual form auto-fills the missing order 2 instead of max+1 (4)
        $this->assertSame(2, RoscaFundService::nextAvailableInstallmentOrder($fund->id, $member->id));
        Livewire::test(CreateRoscaFundPayment::class)
            ->fillForm([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
            ])
            ->assertFormSet(['installment_order' => 2]);

        // Single-month generation for Feb 2026 fills order 2 instead of falsely hitting max_installments_reached
        $singlePreview = RoscaPaymentBatchService::previewGeneration($fund, '2026-02-01', RoscaPaymentBatchService::SCOPE_SINGLE_MONTH);
        $this->assertTrue($singlePreview['can_generate']);
        $this->assertSame(1, $singlePreview['to_create_count']);
        $this->assertSame(2, $singlePreview['items'][0]['installment_order']);

        $generated = RoscaPaymentBatchService::generateForFund(
            fund: $fund,
            periodMonth: '2026-02-01',
            notes: null,
            expectedFingerprint: $singlePreview['fingerprint'],
            actor: $admin,
            scope: RoscaPaymentBatchService::SCOPE_SINGLE_MONTH,
        );
        $this->assertSame(1, $generated['created_count']);
        $this->assertSame(2, (int) RoscaFundPayment::findOrFail($generated['created_ids'][0])->installment_order);

        // Simulate a historical duplicate month already present in DB (two vouchers in 2026-01)
        DB::table('rosca_fund_payments')->insert([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-01-15',
            'installment_order' => 4,
            'scheduled_amount' => 1000,
            'paid_amount' => 0,
            'payment_status' => FundPaymentStatus::UNPAID->value,
            'is_bond_closed' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Batch generation flags historical duplicate month as conflict and blocks execution
        $conflictPreview = RoscaPaymentBatchService::previewGeneration($fund, '2026-04-01', RoscaPaymentBatchService::SCOPE_SINGLE_MONTH);
        $this->assertTrue($conflictPreview['has_conflicts']);
        $this->assertFalse($conflictPreview['can_generate']);
        $this->assertContains(
            __('funds.rosca_fund_payments.validation.historical_duplicate_months', ['count' => 1]),
            $conflictPreview['conflicts'],
        );

        try {
            RoscaPaymentBatchService::generateForFund($fund, '2026-04-01', null, $conflictPreview['fingerprint'], $admin);
            $this->fail('Expected generation to be blocked when historical duplicate months exist.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('rosca_fund_id', $e->errors());
        }

        // Editing a voucher inside a historically duplicated month is blocked without auto-merging/deleting
        try {
            RoscaFundService::savePayment([
                'notes' => 'تعديل على شهر مكرر تاريخياً',
                'payment_fingerprint' => RoscaPaymentBatchService::confirmationFingerprint($first->fresh()),
            ], $first->fresh());
            $this->fail('Expected editing voucher with historical duplicate month to be blocked.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('period_month', $e->errors());
        }
    }

    public function test_payment_amount_cannot_exceed_voucher_scheduled_while_historical_overpayments_remain_editable(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية سقف القسط',
            'start_date' => '2026-01-01',
            'members_count' => 3,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 2000,
            'status' => 'active',
        ]);
        $member = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو سقف القسط',
            'turn_order' => 1,
            'installments_count' => 3,
        ]);

        // 1. Manual creation above scheduled_amount is rejected at service boundary
        try {
            RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-01-01',
                'installment_order' => 1,
                'scheduled_amount' => 2000,
                'paid_amount' => 2500,
                'payment_date' => '2026-01-05',
            ]);
            $this->fail('Expected paid_amount > scheduled_amount on create to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_amount', $e->errors());
        }

        // 1b. Tampered scheduled_amount = 3000 with paid_amount = 3000 for a 2000-installment member MUST be rejected
        try {
            RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-01-01',
                'installment_order' => 1,
                'scheduled_amount' => 3000,
                'paid_amount' => 3000,
                'payment_date' => '2026-01-05',
            ]);
            $this->fail('Expected tampered scheduled_amount + paid_amount above member monthly_installment to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_amount', $e->errors());
        }

        // 1c. Tampered scheduled_amount = 3000 with valid paid_amount = 500 saves authoritative scheduled_amount = 2000
        $authoritativeVoucher = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-03-01',
            'installment_order' => 3,
            'scheduled_amount' => 3000,
            'paid_amount' => 500,
            'payment_date' => '2026-03-05',
        ]);
        $this->assertEquals(2000.00, (float) $authoritativeVoucher->scheduled_amount);
        $this->assertEquals(500.00, (float) $authoritativeVoucher->paid_amount);
        RoscaFundService::deletePayments([$authoritativeVoucher]);

        // 2. Livewire CreateRoscaFundPayment also blocks paid_amount > scheduled_amount
        Livewire::test(CreateRoscaFundPayment::class)
            ->fillForm([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-01-01',
                'installment_order' => 1,
                'scheduled_amount' => 2000,
                'paid_amount' => 3000,
                'payment_date' => '2026-01-05',
            ])
            ->call('create')
            ->assertHasFormErrors(['paid_amount']);

        // 3. Partial voucher cannot be confirmed or edited above remaining / scheduled amount
        $partial = RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 2000,
            'paid_amount' => 1200,
            'payment_date' => '2026-01-05',
        ]);

        try {
            RoscaPaymentBatchService::confirmPayment(
                $partial,
                900.0,
                '2026-01-10',
                false,
                null,
                RoscaPaymentBatchService::confirmationFingerprint($partial),
                $admin,
            );
            $this->fail('Expected confirmPayment exceeding remaining balance (800) to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount_to_pay', $e->errors());
        }

        try {
            RoscaFundService::savePayment([
                'paid_amount' => 2100,
                'payment_date' => '2026-01-10',
                'payment_fingerprint' => RoscaPaymentBatchService::confirmationFingerprint($partial->fresh()),
            ], $partial->fresh());
            $this->fail('Expected manual edit increasing paid_amount above scheduled_amount to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_amount', $e->errors());
        }

        // Confirming exact remaining 800 succeeds
        $completed = RoscaPaymentBatchService::confirmPayment(
            $partial->fresh(),
            800.0,
            '2026-01-10',
            false,
            null,
            RoscaPaymentBatchService::confirmationFingerprint($partial->fresh()),
            $admin,
        )['payment'];
        $this->assertEquals(2000.00, (float) $completed->paid_amount);
        $this->assertSame(FundPaymentStatus::PAID, $completed->payment_status);

        // 4. Historical overpaid voucher in DB can still have its notes edited, but cannot be increased further
        $historicalId = DB::table('rosca_fund_payments')->insertGetId([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => '2026-02-01',
            'installment_order' => 2,
            'scheduled_amount' => 2000,
            'paid_amount' => 3000,
            'payment_status' => FundPaymentStatus::PAID->value,
            'is_bond_closed' => false,
            'payment_date' => '2026-02-05',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $historical = RoscaFundPayment::findOrFail($historicalId);

        $editedHistorical = RoscaFundService::savePayment([
            'notes' => 'ملاحظة على سند تاريخي زائد',
            'payment_fingerprint' => RoscaPaymentBatchService::confirmationFingerprint($historical),
        ], $historical);
        $this->assertSame('ملاحظة على سند تاريخي زائد', $editedHistorical->notes);
        $this->assertEquals(3000.00, (float) $editedHistorical->paid_amount);

        try {
            RoscaFundService::savePayment([
                'paid_amount' => 3500,
                'payment_date' => '2026-02-06',
                'payment_fingerprint' => RoscaPaymentBatchService::confirmationFingerprint($editedHistorical),
            ], $editedHistorical);
            $this->fail('Expected increasing historical overpaid voucher further to fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_amount', $e->errors());
        }
    }
}
