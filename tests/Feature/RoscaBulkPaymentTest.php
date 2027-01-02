<?php

namespace Tests\Feature;

use App\Enums\FundPaymentStatus;
use App\Enums\RoscaInstallmentType;
use App\Enums\UserType;
use App\Filament\Resources\RoscaFundPayments\Pages\ListRoscaFundPayments;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\Financial\Funds\BulkPayment\RoscaBulkPaymentInput;
use App\Services\Financial\Funds\BulkPayment\RoscaBulkPaymentPreviewBuilder;
use App\Services\Financial\Funds\BulkPayment\RoscaBulkPaymentService;
use App\Services\Financial\Funds\RoscaFundService;
use App\Services\Financial\Funds\RoscaPaymentBatchService;
use App\Services\Financial\Funds\RoscaPaymentHistory;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RoscaBulkPaymentTest extends TestCase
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

    private function makeService(): RoscaBulkPaymentService
    {
        return new RoscaBulkPaymentService(new RoscaBulkPaymentPreviewBuilder);
    }

    private function createVariableFund(string $name = 'جمعية السداد المجمع', string $status = 'active'): RoscaFund
    {
        return RoscaFund::create([
            'fund_name' => $name,
            'start_date' => '2026-01-01',
            'members_count' => 6,
            'installment_type' => RoscaInstallmentType::VARIABLE,
            'monthly_installment' => 0,
            'status' => $status,
        ]);
    }

    private function createMember(RoscaFund $fund, array $overrides = []): RoscaFundMember
    {
        static $turn = 1;

        return RoscaFundService::createMember(array_merge([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'عضو '.$turn,
            'national_id' => '100000000'.$turn,
            'phone' => '050000000'.$turn,
            'turn_order' => $turn++,
            'installments_count' => 6,
            'monthly_installment' => 1000,
            'status' => 'active',
        ], $overrides));
    }

    private function createVoucher(RoscaFund $fund, RoscaFundMember $member, string $periodMonth, int $order, float $scheduled, float $paid = 0, bool $closed = false, ?string $notes = null): RoscaFundPayment
    {
        $payment = RoscaFundPayment::create([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $member->id,
            'period_month' => $periodMonth,
            'installment_order' => $order,
            'scheduled_amount' => $scheduled,
            'paid_amount' => $paid,
            'is_bond_closed' => $closed,
            'payment_date' => $paid > 0 ? $periodMonth : null,
            'notes' => $notes,
        ]);

        return $payment->fresh();
    }

    public function test_single_member_multi_month_bulk_payment_preserves_notes_uses_shared_batch_id_and_handles_missing_paid_closed(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $service = $this->makeService();

        $fund = $this->createVariableFund();
        $ahmed = $this->createMember($fund, ['full_name' => 'أحمد علي', 'monthly_installment' => 1000, 'installments_count' => 6]);

        $jan = $this->createVoucher($fund, $ahmed, '2026-01-01', 1, 1000, 0, false, 'ملاحظة يناير');
        $febPartial = $this->createVoucher($fund, $ahmed, '2026-02-01', 2, 1000, 400, false, 'ملاحظة فبراير');
        $marPaid = $this->createVoucher($fund, $ahmed, '2026-03-01', 3, 1000, 1000, false);
        $aprClosed = $this->createVoucher($fund, $ahmed, '2026-04-01', 4, 1000, 200, true);
        // 2026-05 has no voucher (missing due month)

        $input = RoscaBulkPaymentInput::validated(
            fundId: $fund->id,
            memberScope: RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER,
            memberId: $ahmed->id,
            monthKeys: ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05'],
            paymentDate: '2026-06-15',
            closeBond: true,
        );

        $preview = $service->preview($input, $admin);

        $this->assertTrue($preview['can_confirm']);
        $this->assertSame(1, $preview['included_members_count']);
        $this->assertSame(2, $preview['included_vouchers_count']);
        $this->assertSame(160000, $preview['total_amount_cents']);
        $this->assertSame(1, $preview['missing_due_vouchers_count']);
        $this->assertSame(2, $preview['auto_excluded_vouchers_count']);

        $result = $service->execute($input, $preview['fingerprint'], $admin);

        $this->assertSame(1, $result['included_members_count']);
        $this->assertSame(2, $result['included_vouchers_count']);
        $this->assertSame(160000, $result['total_amount_cents']);
        $this->assertSame([$jan->id, $febPartial->id], $result['confirmed_payment_ids']);

        $jan->refresh();
        $febPartial->refresh();
        $marPaid->refresh();
        $aprClosed->refresh();
        $ahmed->refresh();

        $this->assertSame(FundPaymentStatus::PAID, $jan->payment_status);
        $this->assertEquals(1000.00, (float) $jan->paid_amount);
        $this->assertSame('2026-06-15', $jan->payment_date?->toDateString());
        $this->assertTrue((bool) $jan->is_bond_closed);
        $this->assertSame('ملاحظة يناير', $jan->notes);

        $this->assertSame(FundPaymentStatus::PAID, $febPartial->payment_status);
        $this->assertEquals(1000.00, (float) $febPartial->paid_amount);
        $this->assertSame('2026-06-15', $febPartial->payment_date?->toDateString());
        $this->assertTrue((bool) $febPartial->is_bond_closed);
        $this->assertSame('ملاحظة فبراير', $febPartial->notes);

        // Payment history keeps prior 400 and adds 600 separately
        $febReceipts = RoscaPaymentHistory::receipts($febPartial);
        $this->assertCount(2, $febReceipts);
        $this->assertSame(40000, $febReceipts[0]['amount_cents']);
        $this->assertSame(60000, $febReceipts[1]['amount_cents']);
        $this->assertSame('2026-06-15', $febReceipts[1]['date']);

        // Shared batch_id in audit log on both confirmed vouchers
        $janAudit = $jan->metadata['audit_log'][0] ?? [];
        $febAudit = $febPartial->metadata['audit_log'][0] ?? [];
        $this->assertSame($result['batch_id'], $janAudit['batch_id'] ?? null);
        $this->assertSame($result['batch_id'], $febAudit['batch_id'] ?? null);

        // Auto-excluded vouchers remain untouched; missing month did NOT create a voucher
        $this->assertEquals(200.00, (float) $aprClosed->paid_amount);
        $this->assertSame(4, RoscaFundPayment::where('rosca_fund_member_id', $ahmed->id)->count());

        // Member total paid reaggregated accurately: 1000 + 1000 + 1000 + 200 = 3200
        $this->assertEquals(3200.00, (float) $ahmed->paid_amount);
    }

    public function test_manual_exclusion_and_reinclusion_matches_proposal_example_and_keeps_excluded_untouched(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $service = $this->makeService();

        $fund = $this->createVariableFund();
        $ahmed = $this->createMember($fund, ['full_name' => 'أحمد', 'monthly_installment' => 1000, 'installments_count' => 6]);
        $mohammed = $this->createMember($fund, ['full_name' => 'محمد', 'monthly_installment' => 500, 'installments_count' => 6]);

        $ahmedJan = $this->createVoucher($fund, $ahmed, '2026-01-01', 1, 1000, 0);
        $ahmedFeb = $this->createVoucher($fund, $ahmed, '2026-02-01', 2, 1000, 400); // remaining 600
        $mohJan = $this->createVoucher($fund, $mohammed, '2026-01-01', 1, 500, 0);
        $mohFeb = $this->createVoucher($fund, $mohammed, '2026-02-01', 2, 500, 0);

        // Initial: both included -> 2,600 SAR, 2 members, 4 vouchers
        $allInput = RoscaBulkPaymentInput::validated($fund->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01', '2026-02'], '2026-02-20', false, []);
        $previewAll = $service->preview($allInput, $admin);
        $this->assertSame(2, $previewAll['included_members_count']);
        $this->assertSame(4, $previewAll['included_vouchers_count']);
        $this->assertSame(260000, $previewAll['total_amount_cents']);

        // Exclude Ahmed -> 1,000 SAR, 1 member, 2 vouchers, 1 manually excluded
        $excludedInput = RoscaBulkPaymentInput::validated($fund->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01', '2026-02'], '2026-02-20', false, [$ahmed->id]);
        $previewExcluded = $service->preview($excludedInput, $admin);
        $this->assertSame(1, $previewExcluded['included_members_count']);
        $this->assertSame(2, $previewExcluded['included_vouchers_count']);
        $this->assertSame(1, $previewExcluded['manually_excluded_members_count']);
        $this->assertSame(100000, $previewExcluded['total_amount_cents']);
        $this->assertNotSame($previewAll['fingerprint'], $previewExcluded['fingerprint']);

        // Search & pagination do NOT change fingerprint or totals
        $page1 = $service->previewBuilder()->paginateMemberGroups($previewExcluded['member_groups'], null, 1, 1);
        $page2 = $service->previewBuilder()->paginateMemberGroups($previewExcluded['member_groups'], null, 2, 1);
        $this->assertSame(2, $page1['last_page']);
        $this->assertCount(1, $page1['groups']);
        $this->assertCount(1, $page2['groups']);

        // Exclude everyone -> cannot confirm
        $noneInput = RoscaBulkPaymentInput::validated($fund->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01', '2026-02'], '2026-02-20', false, [$ahmed->id, $mohammed->id]);
        $previewNone = $service->preview($noneInput, $admin);
        $this->assertFalse($previewNone['can_confirm']);
        $this->assertSame(0, $previewNone['included_vouchers_count']);
        $this->assertSame(2, $previewNone['manually_excluded_members_count']);

        // Execute with Ahmed excluded
        $result = $service->execute($excludedInput, $previewExcluded['fingerprint'], $admin);
        $this->assertSame(100000, $result['total_amount_cents']);
        $this->assertSame([$mohJan->id, $mohFeb->id], $result['confirmed_payment_ids']);

        // Ahmed's vouchers and balance are completely unchanged
        $ahmedJan->refresh();
        $ahmedFeb->refresh();
        $ahmed->refresh();
        $this->assertEquals(0.00, (float) $ahmedJan->paid_amount);
        $this->assertEquals(400.00, (float) $ahmedFeb->paid_amount);
        $this->assertEquals(400.00, (float) $ahmed->paid_amount);

        // Mohammed's vouchers are paid and open (close_bond = false)
        $mohJan->refresh();
        $mohFeb->refresh();
        $mohammed->refresh();
        $this->assertSame(FundPaymentStatus::PAID, $mohJan->payment_status);
        $this->assertSame(FundPaymentStatus::PAID, $mohFeb->payment_status);
        $this->assertFalse((bool) $mohJan->is_bond_closed);
        $this->assertEquals(1000.00, (float) $mohammed->paid_amount);
    }

    public function test_fund_member_eligibility_obligation_cap_zero_scheduled_and_cross_fund_mismatch(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $service = $this->makeService();

        // 1. Closed fund is blocked, completed fund is eligible
        $closedFund = $this->createVariableFund('جمعية مغلقة', 'closed');
        $closedMember = $this->createMember($closedFund, ['monthly_installment' => 500]);
        $this->createVoucher($closedFund, $closedMember, '2026-01-01', 1, 500, 0);

        $closedInput = RoscaBulkPaymentInput::validated($closedFund->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01'], '2026-01-15');
        $closedPreview = $service->preview($closedInput, $admin);
        $this->assertFalse($closedPreview['can_confirm']);
        $this->assertTrue($closedPreview['has_conflicts']);

        $completedFund = $this->createVariableFund('جمعية مكتملة', 'completed');
        $completedMember = $this->createMember($completedFund, ['full_name' => 'عضو مكتمل', 'monthly_installment' => 500, 'status' => 'completed']);
        $droppedMember = $this->createMember($completedFund, ['full_name' => 'عضو منسحب', 'monthly_installment' => 500]);
        DB::table('rosca_fund_members')->where('id', $droppedMember->id)->update(['status' => 'dropped']);

        // Member whose batch exceeds remaining obligation (obligation 1000, already paid 700, voucher remaining 500 -> 700+500=1200 > 1000)
        $overMember = $this->createMember($completedFund, ['full_name' => 'تجاوز التزام', 'monthly_installment' => 500, 'installments_count' => 2]);
        $this->createVoucher($completedFund, $overMember, '2026-01-01', 1, 700, 700);
        $this->createVoucher($completedFund, $overMember, '2026-02-01', 2, 500, 0);

        // Zero scheduled voucher
        $zeroMember = $this->createMember($completedFund, ['full_name' => 'قسط صفري', 'monthly_installment' => 500]);
        $zeroVoucher = $this->createVoucher($completedFund, $zeroMember, '2026-02-01', 1, 500, 0);
        DB::table('rosca_fund_payments')->where('id', $zeroVoucher->id)->update(['scheduled_amount' => 0, 'payment_status' => 'unpaid']);

        $eligibleVoucher = $this->createVoucher($completedFund, $completedMember, '2026-02-01', 1, 500, 0);
        $this->createVoucher($completedFund, $droppedMember, '2026-02-01', 1, 500, 0);

        $input = RoscaBulkPaymentInput::validated($completedFund->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-02'], '2026-02-25');
        $preview = $service->preview($input, $admin);

        $this->assertTrue($preview['can_confirm']);
        $this->assertSame(1, $preview['included_members_count']);
        $this->assertSame(1, $preview['included_vouchers_count']);
        $this->assertSame([$eligibleVoucher->id], array_column($preview['executable_items'], 'payment_id'));

        // Cross-fund mismatch blocks entire batch even if member excluded
        DB::table('rosca_fund_payments')->insert([
            'rosca_fund_id' => $completedFund->id,
            'rosca_fund_member_id' => $closedMember->id,
            'period_month' => '2026-02-01',
            'installment_order' => 9,
            'scheduled_amount' => 500,
            'paid_amount' => 0,
            'payment_status' => 'unpaid',
            'is_bond_closed' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service->clearPreviewCache();
        $mismatchPreview = $service->preview($input, $admin);
        $this->assertFalse($mismatchPreview['can_confirm']);
        $this->assertTrue($mismatchPreview['has_conflicts']);
    }

    public function test_rejects_out_of_scope_excluded_id_stale_fingerprint_and_permission_loss(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $service = $this->makeService();

        $fundA = $this->createVariableFund('جمعية أ');
        $fundB = $this->createVariableFund('جمعية ب');
        $memberA = $this->createMember($fundA, ['monthly_installment' => 500]);
        $memberB = $this->createMember($fundB, ['monthly_installment' => 500]);
        $voucherA = $this->createVoucher($fundA, $memberA, '2026-01-01', 1, 500, 0);

        // 1. Out-of-scope excluded member ID
        $badExcludedInput = RoscaBulkPaymentInput::validated($fundA->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01'], '2026-01-20', false, [$memberB->id]);
        $badPreview = $service->preview($badExcludedInput, $admin);
        $this->assertFalse($badPreview['can_confirm']);
        $this->assertSame([$memberB->id], $badPreview['invalid_excluded_member_ids']);

        try {
            $service->execute($badExcludedInput, $badPreview['fingerprint'], $admin);
            $this->fail('Expected ValidationException for out-of-scope excluded member.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('excluded_member_ids', $e->errors());
        }

        // 2. Stale fingerprint after concurrent single payment confirmation
        $validInput = RoscaBulkPaymentInput::validated($fundA->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01'], '2026-01-20');
        $validPreview = $service->preview($validInput, $admin);

        // Concurrent single confirmation on voucherA (also verify single confirm has NO batch_id!)
        $singleResult = RoscaPaymentBatchService::confirmPayment(
            payment: $voucherA,
            amountToPay: 100.0,
            paymentDate: '2026-01-19',
            closeBond: false,
            notes: null,
            expectedFingerprint: RoscaPaymentBatchService::confirmationFingerprint($voucherA),
            actor: $admin,
        );
        $singleAudit = $singleResult['payment']->metadata['audit_log'][0] ?? [];
        $this->assertArrayNotHasKey('batch_id', $singleAudit);

        try {
            $service->execute($validInput, $validPreview['fingerprint'], $admin);
            $this->fail('Expected ValidationException for stale fingerprint.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fingerprint', $e->errors());
        }

        // 3. Permission revoked between preview and execution
        $staff = $this->createUserWithPermissions(['view_any_rosca_fund_payment', 'update_rosca_fund_payment']);
        $this->actingAs($staff);
        $freshPreview = $service->preview($validInput, $staff);
        $this->assertTrue($freshPreview['can_confirm']);

        $staff->revokePermissionTo('update_rosca_fund_payment');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->expectException(AuthorizationException::class);
        $service->execute($validInput, $freshPreview['fingerprint'], $staff);
    }

    public function test_narrow_internal_entry_point_rejects_unauthorized_caller_and_missing_transaction(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = $this->createVariableFund();
        $member = $this->createMember($fund, ['monthly_installment' => 500]);
        $voucher = $this->createVoucher($fund, $member, '2026-01-01', 1, 500, 0);

        // Without transaction
        try {
            RoscaPaymentBatchService::confirmLockedVoucherForBulkPayment($fund, $member, $voucher, 50000, '2026-01-15', false, 'batch-1', $admin);
            $this->fail('Expected LogicException outside transaction.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        // Inside transaction but wrong caller
        DB::transaction(function () use ($fund, $member, $voucher, $admin): void {
            $this->expectException(LogicException::class);
            RoscaPaymentBatchService::confirmLockedVoucherForBulkPayment($fund, $member, $voucher, 50000, '2026-01-15', false, 'batch-1', $admin);
        });
    }

    public function test_preview_query_count_scales_flat_and_member_reaggregates_once_per_member(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fundSmall = $this->createVariableFund('صغيرة');
        for ($i = 1; $i <= 2; $i++) {
            $m = $this->createMember($fundSmall, ['monthly_installment' => 300]);
            $this->createVoucher($fundSmall, $m, '2026-01-01', 1, 300, 0);
            $this->createVoucher($fundSmall, $m, '2026-02-01', 2, 300, 0);
        }

        $fundLarge = $this->createVariableFund('كبيرة');
        $multiMonthMember = null;
        for ($i = 1; $i <= 12; $i++) {
            $m = $this->createMember($fundLarge, ['monthly_installment' => 300]);
            if ($i === 1) {
                $multiMonthMember = $m;
            }
            $this->createVoucher($fundLarge, $m, '2026-01-01', 1, 300, 0);
            $this->createVoucher($fundLarge, $m, '2026-02-01', 2, 300, 0);
            $this->createVoucher($fundLarge, $m, '2026-03-01', 3, 300, 0);
        }

        // Warm up actor role/permission cache before comparing query counts
        $admin->can('viewAny', RoscaFundPayment::class);

        $service1 = $this->makeService();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $service1->preview(RoscaBulkPaymentInput::validated($fundSmall->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01', '2026-02'], '2026-02-10'), $admin);
        $smallQueries = count(DB::getQueryLog());

        $service2 = $this->makeService();
        DB::flushQueryLog();
        $service2->preview(RoscaBulkPaymentInput::validated($fundLarge->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01', '2026-02', '2026-03'], '2026-03-10'), $admin);
        $largeQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(4, $smallQueries);
        $this->assertSame($smallQueries, $largeQueries);

        // Execute 3 months for 1 member and verify rosca_fund_members is updated exactly ONCE
        $singleInput = RoscaBulkPaymentInput::validated($fundLarge->id, RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER, $multiMonthMember->id, ['2026-01', '2026-02', '2026-03'], '2026-03-15');
        $singlePreview = $service2->preview($singleInput, $admin);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $service2->execute($singleInput, $singlePreview['fingerprint'], $admin);
        $execQueries = DB::getQueryLog();
        DB::disableQueryLog();

        $memberUpdateQueries = array_values(array_filter(
            $execQueries,
            static fn (array $q): bool => str_contains(strtolower($q['query']), 'update "rosca_fund_members"')
                || str_contains(strtolower($q['query']), 'update `rosca_fund_members`'),
        ));

        $this->assertCount(1, $memberUpdateQueries);
    }

    public function test_livewire_table_header_action_prefills_fund_excludes_member_and_preserves_filters(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = $this->createVariableFund('جمعية الواجهة');
        $m1 = $this->createMember($fund, ['full_name' => 'خالد سعد', 'national_id' => '1098765432', 'phone' => '0551112223', 'monthly_installment' => 600]);
        $m2 = $this->createMember($fund, ['full_name' => 'فهد ناصر', 'national_id' => '1011223344', 'phone' => '0554445556', 'monthly_installment' => 400]);

        $v1 = $this->createVoucher($fund, $m1, '2026-01-01', 1, 600, 0);
        $v2 = $this->createVoucher($fund, $m2, '2026-01-01', 1, 400, 0);

        $service = $this->makeService();
        $this->assertArrayHasKey($m1->id, $service->searchFundMembers($fund->id, '1098765432', 10, $admin));
        $this->assertArrayHasKey($m1->id, $service->searchFundMembers($fund->id, '0551112223', 10, $admin));
        $this->assertArrayHasKey($m1->id, $service->searchFundMembers($fund->id, (string) $m1->turn_order, 10, $admin));

        Livewire::test(ListRoscaFundPayments::class)
            ->set('roscaFundId', (string) $fund->id)
            ->mountTableAction('bulkPayRoscaInstallments')
            ->assertTableActionDataSet(['rosca_fund_id' => $fund->id])
            ->set('mountedActions.0.data.month_keys', ['2026-01'])
            ->set('mountedActions.0.data.payment_date', '2026-01-25')
            ->set('mountedActions.0.data.excluded_member_ids', [$m1->id])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertSet('roscaFundId', (string) $fund->id);

        $v1->refresh();
        $v2->refresh();
        $this->assertSame(FundPaymentStatus::UNPAID, $v1->payment_status);
        $this->assertSame(FundPaymentStatus::PAID, $v2->payment_status);
    }

    public function test_auto_excludes_member_with_stored_vs_computed_obligation_mismatch_and_skips_due_notice_on_completed_fund(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $service = $this->makeService();

        $completedFund = $this->createVariableFund('جمعية مكتملة للفحص', 'completed');
        $corruptMember = $this->createMember($completedFund, [
            'full_name' => 'اختلاف التزام تاريخي',
            'installments_count' => 2,
            'monthly_installment' => 500,
            'status' => 'active',
        ]);

        $this->createVoucher($completedFund, $corruptMember, '2026-01-01', 1, 500, 500);
        $v2 = $this->createVoucher($completedFund, $corruptMember, '2026-02-01', 2, 800, 0);

        // Simulate legacy corrupted stored total_final_amount (1500 vs computed 2*500=1000)
        DB::table('rosca_fund_members')
            ->where('id', $corruptMember->id)
            ->update(['total_final_amount' => 1500.00]);

        $healthyMember = $this->createMember($completedFund, [
            'full_name' => 'عضو سليم بلا سند',
            'installments_count' => 6,
            'monthly_installment' => 500,
            'status' => 'active',
        ]);

        $input = RoscaBulkPaymentInput::validated(
            fundId: $completedFund->id,
            memberScope: RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS,
            memberId: null,
            monthKeys: ['2026-02'],
            paymentDate: '2026-02-28',
        );

        $preview = $service->preview($input, $admin);

        // Corrupted member MUST be auto-excluded (cannot overpay by 300 SAR)
        $this->assertFalse($preview['can_confirm']);
        $this->assertSame(0, $preview['included_vouchers_count']);

        $corruptGroup = collect($preview['member_groups'])->firstWhere('member_id', $corruptMember->id);
        $this->assertFalse($corruptGroup['has_eligible_vouchers']);
        $this->assertSame('obligation_mismatch', $corruptGroup['rows'][0]['reason_code']);

        // Completed fund must NOT report missing months as "due for generation"
        $this->assertSame(0, $preview['missing_due_vouchers_count']);
        $healthyGroup = collect($preview['member_groups'])->firstWhere('member_id', $healthyMember->id);
        $this->assertSame('no_voucher_for_month', $healthyGroup['rows'][0]['reason_code']);

        // Legacy data untouched
        $this->assertEquals(1500.00, (float) DB::table('rosca_fund_members')->where('id', $corruptMember->id)->value('total_final_amount'));
        $this->assertEquals(0.00, (float) $v2->fresh()->paid_amount);
    }

    public function test_livewire_action_rejects_submission_when_server_session_fingerprint_is_missing_or_stale(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fund = $this->createVariableFund('جمعية حماية الجلسة');
        $member = $this->createMember($fund, ['full_name' => 'سلمان', 'monthly_installment' => 500]);
        $voucher = $this->createVoucher($fund, $member, '2026-01-01', 1, 500, 0);

        // Tampering with preview_token leaves no matching server-side fingerprint -> rejected
        Livewire::test(ListRoscaFundPayments::class)
            ->set('roscaFundId', (string) $fund->id)
            ->mountTableAction('bulkPayRoscaInstallments')
            ->set('mountedActions.0.data.month_keys', ['2026-01'])
            ->set('mountedActions.0.data.payment_date', '2026-01-25')
            ->set('mountedActions.0.data.preview_token', 'forged-token')
            ->callMountedTableAction()
            ->assertTableActionHalted('bulkPayRoscaInstallments');

        $this->assertSame(FundPaymentStatus::UNPAID, $voucher->fresh()->payment_status);
    }

    public function test_rolls_back_entire_batch_if_one_voucher_fails_mid_transaction(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $service = $this->makeService();

        $fund = $this->createVariableFund('جمعية التراجع');
        $m1 = $this->createMember($fund, ['full_name' => 'عضو أول', 'monthly_installment' => 500]);
        $m2 = $this->createMember($fund, ['full_name' => 'عضو ثان', 'monthly_installment' => 500]);
        $v1 = $this->createVoucher($fund, $m1, '2026-01-01', 1, 500, 0);
        $v2 = $this->createVoucher($fund, $m2, '2026-01-01', 1, 500, 0);

        $input = RoscaBulkPaymentInput::validated($fund->id, RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS, null, ['2026-01'], '2026-01-20');
        $preview = $service->preview($input, $admin);

        RoscaFundPayment::saving(function (RoscaFundPayment $payment) use ($v2): void {
            if ((int) $payment->id === (int) $v2->id) {
                throw new \RuntimeException('Simulated mid-batch failure on second voucher.');
            }
        });

        try {
            $service->execute($input, $preview['fingerprint'], $admin);
            $this->fail('Expected RuntimeException to trigger full rollback.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated mid-batch failure on second voucher.', $e->getMessage());
        } finally {
            RoscaFundPayment::flushEventListeners();
            RoscaFundPayment::boot();
        }

        $v1->refresh();
        $v2->refresh();
        $m1->refresh();
        $m2->refresh();

        $this->assertSame(FundPaymentStatus::UNPAID, $v1->payment_status);
        $this->assertEquals(0.00, (float) $v1->paid_amount);
        $this->assertSame(FundPaymentStatus::UNPAID, $v2->payment_status);
        $this->assertEquals(0.00, (float) $v2->paid_amount);
        $this->assertEquals(0.00, (float) $m1->paid_amount);
        $this->assertEquals(0.00, (float) $m2->paid_amount);
    }

    public function test_month_options_for_fund_follow_unified_rosca_months_and_empty_months_never_pay(): void
    {
        $this->travelTo(Carbon::parse('2027-01-15'));

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);
        $service = $this->makeService();

        $fund = RoscaFund::create([
            'fund_name' => 'جمعية 6 شهور موحدة',
            'start_date' => '2026-12-01',
            'end_date' => '2027-05-01',
            'members_count' => 6,
            'installment_type' => RoscaInstallmentType::VARIABLE,
            'monthly_installment' => 0,
            'status' => 'active',
        ]);

        $m1 = $this->createMember($fund, ['full_name' => 'عضو أ', 'installments_count' => 3, 'monthly_installment' => 1000]);

        $expectedMonths = ['2026-12', '2027-01', '2027-02', '2027-03', '2027-04', '2027-05'];
        $beforeOptions = $service->monthOptionsForFund($fund->id);
        $this->assertSame($expectedMonths, array_keys($beforeOptions));

        $this->createVoucher($fund, $m1, '2026-12-01', 1, 1000, 1000);
        $this->createVoucher($fund, $m1, '2027-01-01', 2, 1000, 0);
        $this->createVoucher($fund, $m1, '2027-02-01', 3, 1000, 0);

        $afterOptions = $service->monthOptionsForFund($fund->id);
        $this->assertSame($expectedMonths, array_keys($afterOptions));

        // Selecting a month inside the unified range that has no due vouchers must not execute any payment
        $emptyMonthInput = RoscaBulkPaymentInput::validated(
            $fund->id,
            RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS,
            null,
            ['2027-03'],
            '2027-03-10',
        );
        $preview = $service->preview($emptyMonthInput, $admin);
        $this->assertFalse($preview['can_confirm']);
        $this->assertSame(0, $preview['included_vouchers_count']);
        $this->assertSame(0, $preview['total_amount_cents']);

        $vouchersBefore = RoscaFundPayment::query()->where('rosca_fund_id', $fund->id)->count();
        $paidBefore = (float) $m1->fresh()->paid_amount;

        try {
            $service->execute($emptyMonthInput, $preview['fingerprint'], $admin);
            $this->fail('Expected ValidationException when executing bulk payment for a month with no due vouchers.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame($vouchersBefore, RoscaFundPayment::query()->where('rosca_fund_id', $fund->id)->count());
        $this->assertEquals($paidBefore, (float) $m1->fresh()->paid_amount);
    }
}
