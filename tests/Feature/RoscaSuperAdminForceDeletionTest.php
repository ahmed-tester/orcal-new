<?php

namespace Tests\Feature;

use App\Enums\RoscaAllocationMethod;
use App\Enums\RoscaInstallmentType;
use App\Enums\UserType;
use App\Filament\Resources\RoscaFundPayments\Pages\ListRoscaFundPayments;
use App\Filament\Resources\RoscaFunds\Pages\EditRoscaFund;
use App\Filament\Resources\RoscaFunds\Pages\ListRoscaFunds;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\UnifiedAuditLog;
use App\Models\User;
use App\Services\Financial\Funds\Deletion\RoscaDeletionPreviewBuilder;
use App\Services\Financial\Funds\Deletion\RoscaDeletionService;
use App\Services\Financial\Funds\RoscaFundService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RoscaSuperAdminForceDeletionTest extends TestCase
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
            'update_rosca_fund',
            'delete_rosca_fund',
            'view_any_rosca_fund_member',
            'update_rosca_fund_member',
            'delete_rosca_fund_member',
            'view_any_rosca_fund_payment',
            'update_rosca_fund_payment',
            'delete_rosca_fund_payment',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        if ($panel = Filament::getPanel('admin')) {
            Filament::setCurrentPanel($panel);
        }
    }

    private function createSuperAdmin(string $status = 'active'): User
    {
        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'user_type' => UserType::SUPER_ADMIN,
            'status' => $status,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function createStandardStaff(): User
    {
        $user = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        foreach ([
            'view_any_rosca_fund',
            'update_rosca_fund',
            'delete_rosca_fund',
            'view_any_rosca_fund_member',
            'update_rosca_fund_member',
            'delete_rosca_fund_member',
            'view_any_rosca_fund_payment',
            'update_rosca_fund_payment',
            'delete_rosca_fund_payment',
        ] as $perm) {
            $user->givePermissionTo($perm);
        }

        return $user;
    }

    /**
     * @return array{fund: RoscaFund, members: array<int, RoscaFundMember>, payments: array<int, RoscaFundPayment>}
     */
    private function seedFundWithTransactions(
        string $name = 'Test Fund',
        RoscaInstallmentType $type = RoscaInstallmentType::FIXED,
        float $monthly = 1000.0,
        int $memberCount = 2,
    ): array {
        $fund = RoscaFund::create([
            'fund_name' => $name,
            'start_date' => '2026-01-01',
            'members_count' => $memberCount,
            'installment_type' => $type,
            'monthly_installment' => $type === RoscaInstallmentType::FIXED ? $monthly : 0,
            'allocation_method' => RoscaAllocationMethod::CONSENSUS,
            'status' => 'active',
        ]);

        $members = [];
        $payments = [];

        for ($i = 1; $i <= $memberCount; $i++) {
            $member = RoscaFundService::createMember([
                'rosca_fund_id' => $fund->id,
                'member_type' => 'external',
                'full_name' => $name.' Member '.$i,
                'turn_order' => $i,
                'installments_count' => 6,
                'monthly_installment' => $type === RoscaInstallmentType::VARIABLE ? ($monthly * $i) : $monthly,
                'status' => 'active',
            ]);
            $members[] = $member;

            $payments[] = RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => '2026-01-01',
                'installment_order' => 1,
                'scheduled_amount' => (float) $member->monthly_installment,
                'paid_amount' => (float) $member->monthly_installment,
                'payment_date' => '2026-01-05',
            ]);
        }

        return ['fund' => $fund->fresh(), 'members' => $members, 'payments' => $payments];
    }

    public function test_authorization_blocks_non_super_admin_inactive_super_admin_and_revoked_actor(): void
    {
        $activeAdmin = $this->createSuperAdmin('active');
        $inactiveAdmin = $this->createSuperAdmin('inactive');
        $staff = $this->createStandardStaff();

        $this->actingAs($activeAdmin);
        $seeded = $this->seedFundWithTransactions();
        $fund = $seeded['fund'];

        // Gate checks directly against all 3 policies
        foreach ([RoscaFund::class, RoscaFundMember::class, RoscaFundPayment::class] as $modelClass) {
            $this->assertTrue(Gate::forUser($activeAdmin)->allows('deletePermanently', $modelClass));
            $this->assertFalse(Gate::forUser($inactiveAdmin)->allows('deletePermanently', $modelClass));
            $this->assertFalse(Gate::forUser($staff)->allows('deletePermanently', $modelClass));
        }

        // Non-super-admin cannot preview or execute
        $this->actingAs($staff);
        $this->assertFalse(RoscaDeletionService::canForceDelete($staff));
        try {
            RoscaDeletionService::previewFunds([$fund->id]);
            $this->fail('Expected AuthorizationException for staff preview.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Inactive super admin cannot preview or execute
        $this->actingAs($inactiveAdmin);
        $this->assertFalse(RoscaDeletionService::canForceDelete($inactiveAdmin));
        try {
            RoscaDeletionService::previewFunds([$fund->id]);
            $this->fail('Expected AuthorizationException for inactive super admin preview.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Deactivate super admin AFTER preview and BEFORE execute
        $this->actingAs($activeAdmin);
        $preview = RoscaDeletionService::previewFunds([$fund->id]);
        DB::table('users')->where('id', $activeAdmin->id)->update(['status' => 'inactive']);

        try {
            RoscaDeletionService::deleteFunds([$fund->id], 'Cleanup', $preview['fingerprint'], true);
            $this->fail('Expected AuthorizationException after deactivation.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        // Restore active, then test actor mismatch with authenticated session
        DB::table('users')->where('id', $activeAdmin->id)->update(['status' => 'active']);
        try {
            RoscaDeletionService::deleteFunds([$fund->id], 'Cleanup', $preview['fingerprint'], true, $staff);
            $this->fail('Expected AuthorizationException for actor mismatch.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertDatabaseHas('rosca_funds', ['id' => $fund->id]);
    }

    public function test_force_delete_fund_removes_entire_fund_hierarchy_preserves_other_fund_and_writes_audit_log(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $target = $this->seedFundWithTransactions('Target Fund', RoscaInstallmentType::FIXED, 1000.0, 2);
        $other = $this->seedFundWithTransactions('Untouched Fund', RoscaInstallmentType::FIXED, 500.0, 1);

        // Give member 1 a confirmed payout so normal delete is blocked
        DB::table('rosca_fund_members')
            ->where('id', $target['members'][0]->id)
            ->update(['has_received_payout' => true, 'payout_date' => '2026-01-10', 'payout_amount' => 1500.00]);

        // Normal delete must still be blocked
        try {
            RoscaFundService::deleteFunds([$target['fund']]);
            $this->fail('Normal delete should remain blocked.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $preview = RoscaDeletionService::previewFunds([$target['fund']->id]);
        $this->assertTrue($preview['can_execute']);
        $this->assertSame(1, $preview['counts']['funds_count']);
        $this->assertSame(2, $preview['counts']['members_count']);
        $this->assertSame(2, $preview['counts']['payments_count']);
        $this->assertSame(1, $preview['counts']['payout_members_count']);
        $this->assertSame('deleted', $preview['financial']['impacts_by_fund'][0]['after']['status']);

        $result = RoscaDeletionService::deleteFunds([$target['fund']->id], 'Test full fund removal', $preview['fingerprint'], true);
        $this->assertStringStartsWith('rosca-del:', $result['operation_id']);

        $this->assertDatabaseMissing('rosca_funds', ['id' => $target['fund']->id]);
        $this->assertSame(0, RoscaFundMember::where('rosca_fund_id', $target['fund']->id)->count());
        $this->assertSame(0, RoscaFundPayment::where('rosca_fund_id', $target['fund']->id)->count());

        // Unrelated fund untouched
        $this->assertDatabaseHas('rosca_funds', ['id' => $other['fund']->id]);
        $this->assertSame(1, RoscaFundMember::where('rosca_fund_id', $other['fund']->id)->count());
        $this->assertSame(1, RoscaFundPayment::where('rosca_fund_id', $other['fund']->id)->count());

        // Immutable audit log written with company_id = 0
        $audit = UnifiedAuditLog::where('action_type', 'rosca_force_delete_fund')
            ->where('auditable_id', $target['fund']->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame(0, (int) $audit->company_id);
        $this->assertSame($admin->id, (int) $audit->user_id);
        $this->assertSame('Test full fund removal', $audit->payload['reason']);
        $this->assertSame(1500.0, (float) $audit->payload['affected_payouts'][0]['payout_amount']);
    }

    public function test_clear_fund_payments_matches_plan_balance_table_with_and_without_reset_payouts(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        // Plan Section 3.4 example: collected 10,000, disbursed 6,000 -> before 4,000
        $fund = RoscaFund::create([
            'fund_name' => 'Balance Example Fund',
            'start_date' => '2026-01-01',
            'members_count' => 2,
            'installment_type' => RoscaInstallmentType::FIXED,
            'monthly_installment' => 5000.00,
            'allocation_method' => RoscaAllocationMethod::CONSENSUS,
            'status' => 'active',
        ]);

        $m1 = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'Member One',
            'turn_order' => 1,
            'installments_count' => 2,
            'monthly_installment' => 5000.00,
        ]);
        $m2 = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'Member Two',
            'turn_order' => 2,
            'installments_count' => 2,
            'monthly_installment' => 5000.00,
        ]);

        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m1->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 5000.00,
            'paid_amount' => 5000.00,
            'payment_date' => '2026-01-05',
        ]);
        RoscaFundService::savePayment([
            'rosca_fund_id' => $fund->id,
            'rosca_fund_member_id' => $m2->id,
            'period_month' => '2026-01-01',
            'installment_order' => 1,
            'scheduled_amount' => 5000.00,
            'paid_amount' => 5000.00,
            'payment_date' => '2026-01-05',
        ]);

        DB::table('rosca_fund_members')
            ->where('id', $m1->id)
            ->update(['has_received_payout' => true, 'payout_date' => '2026-01-15', 'payout_amount' => 6000.00]);

        // Preview without reset: before 4,000, after -6,000 (deficit)
        $previewKeep = RoscaDeletionService::previewFundPayments($fund->id, false);
        $impactKeep = $previewKeep['financial']['impacts_by_fund'][0];
        $this->assertSame(10000.0, (float) $impactKeep['before']['collected']);
        $this->assertSame(6000.0, (float) $impactKeep['before']['disbursed']);
        $this->assertSame(4000.0, (float) $impactKeep['before']['balance']);
        $this->assertSame(0.0, (float) $impactKeep['after']['collected']);
        $this->assertSame(6000.0, (float) $impactKeep['after']['disbursed']);
        $this->assertSame(-6000.0, (float) $impactKeep['after']['balance']);
        $this->assertTrue($impactKeep['creates_deficit']);

        // Preview with reset: after 0 / 0 / 0
        $previewReset = RoscaDeletionService::previewFundPayments($fund->id, true);
        $impactReset = $previewReset['financial']['impacts_by_fund'][0];
        $this->assertNotSame($previewKeep['fingerprint'], $previewReset['fingerprint']);
        $this->assertSame(0.0, (float) $impactReset['after']['collected']);
        $this->assertSame(0.0, (float) $impactReset['after']['disbursed']);
        $this->assertSame(0.0, (float) $impactReset['after']['balance']);
        $this->assertFalse($impactReset['creates_deficit']);

        // Execute with reset_payouts = true
        RoscaDeletionService::deleteFundPayments($fund->id, true, 'Reset vouchers and payouts', $previewReset['fingerprint'], true);

        $this->assertSame(0, RoscaFundPayment::where('rosca_fund_id', $fund->id)->count());
        $m1->refresh();
        $m2->refresh();
        $this->assertSame(0.0, (float) $m1->paid_amount);
        $this->assertSame(10000.0, (float) $m1->remaining_amount);
        $this->assertFalse((bool) $m1->has_received_payout);
        $this->assertNull($m1->payout_date);
        $this->assertNull($m1->payout_amount);
        $this->assertSame(0.0, (float) $m2->paid_amount);

        // Clearing a fund with 0 payments is blocked (cannot reset payouts alone)
        $emptyPreview = RoscaDeletionService::previewFundPayments($fund->id, false);
        $this->assertFalse($emptyPreview['has_targets']);
        $this->assertFalse($emptyPreview['can_execute']);
    }

    public function test_force_delete_member_syncs_variable_fund_pool_and_force_delete_payment_reaggregates(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $seeded = $this->seedFundWithTransactions('Variable Fund', RoscaInstallmentType::VARIABLE, 1000.0, 2);
        $fund = $seeded['fund'];
        $m1 = $seeded['members'][0]; // 1000/mo
        $m2 = $seeded['members'][1]; // 2000/mo

        // Pool before = 3000
        $this->assertSame(3000.0, (float) $fund->fresh()->total_pool_amount);

        // Give m1 a payout so normal delete is blocked
        DB::table('rosca_fund_members')
            ->where('id', $m1->id)
            ->update(['has_received_payout' => true, 'payout_date' => '2026-01-20', 'payout_amount' => 2500.00]);

        // Force delete m1
        $mPreview = RoscaDeletionService::previewMembers([$m1->id]);
        $this->assertTrue($mPreview['can_execute']);
        RoscaDeletionService::deleteMembers([$m1->id], 'Remove member with payout', $mPreview['fingerprint'], true);

        $this->assertDatabaseMissing('rosca_fund_members', ['id' => $m1->id]);
        $this->assertSame(0, RoscaFundPayment::where('rosca_fund_member_id', $m1->id)->count());
        $this->assertSame(2000.0, (float) $fund->fresh()->total_pool_amount);

        // Give m2 a payout exceeding remaining collected, then force delete m2's payment
        DB::table('rosca_fund_members')
            ->where('id', $m2->id)
            ->update(['has_received_payout' => true, 'payout_date' => '2026-01-25', 'payout_amount' => 1500.00]);

        $p2 = $seeded['payments'][1];
        $pPreview = RoscaDeletionService::previewPayments([$p2->id]);
        $this->assertTrue($pPreview['can_execute']);
        $this->assertTrue($pPreview['financial']['creates_deficit']);

        RoscaDeletionService::deletePayments([$p2->id], 'Force delete payment despite payout', $pPreview['fingerprint'], true);

        $this->assertDatabaseMissing('rosca_fund_payments', ['id' => $p2->id]);
        $m2->refresh();
        $this->assertSame(0.0, (float) $m2->paid_amount);
        $this->assertSame((float) $m2->total_final_amount, (float) $m2->remaining_amount);
    }

    public function test_cross_fund_mismatch_blocks_all_four_scopes_and_mixed_batch(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $fundA = $this->seedFundWithTransactions('Fund A', RoscaInstallmentType::FIXED, 1000.0, 1);
        $fundB = $this->seedFundWithTransactions('Fund B', RoscaInstallmentType::FIXED, 1000.0, 1);
        $healthy = $this->seedFundWithTransactions('Healthy Fund', RoscaInstallmentType::FIXED, 1000.0, 1);

        // Corrupt a payment so its rosca_fund_id is Fund A while its member belongs to Fund B
        $corruptPaymentId = $fundB['payments'][0]->id;
        DB::table('rosca_fund_payments')
            ->where('id', $corruptPaymentId)
            ->update(['rosca_fund_id' => $fundA['fund']->id]);

        // All 4 scopes involving A or B must be blocked
        $pFunds = RoscaDeletionService::previewFunds([$fundA['fund']->id, $healthy['fund']->id]);
        $this->assertFalse($pFunds['can_execute']);
        $this->assertSame(1, $pFunds['mismatches']['count']);

        $pBoth = RoscaDeletionService::previewFunds([$fundA['fund']->id, $fundB['fund']->id]);
        $this->assertFalse($pBoth['can_execute']);

        $pClearA = RoscaDeletionService::previewFundPayments($fundA['fund']->id, false);
        $this->assertFalse($pClearA['can_execute']);

        $pClearB = RoscaDeletionService::previewFundPayments($fundB['fund']->id, false);
        $this->assertFalse($pClearB['can_execute']);

        $pMemberB = RoscaDeletionService::previewMembers([$fundB['members'][0]->id]);
        $this->assertFalse($pMemberB['can_execute']);

        $pPayment = RoscaDeletionService::previewPayments([$corruptPaymentId]);
        $this->assertFalse($pPayment['can_execute']);

        // Attempting execution throws ValidationException and leaves healthy fund untouched
        try {
            RoscaDeletionService::deleteFunds([$fundA['fund']->id, $healthy['fund']->id], 'Should fail', $pFunds['fingerprint'], true);
            $this->fail('Expected ValidationException on cross-fund mismatch.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertDatabaseHas('rosca_funds', ['id' => $healthy['fund']->id]);
        $this->assertSame(0, UnifiedAuditLog::count());
    }

    public function test_fingerprint_rejects_swapped_amounts_and_changes_beyond_preview_slice(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $seeded = $this->seedFundWithTransactions('Large Fund', RoscaInstallmentType::FIXED, 100.0, 1);
        $fund = $seeded['fund'];
        $member = $seeded['members'][0];

        // Create 24 more payments (total 25 > PREVIEW_ITEMS_LIMIT of 20)
        $allPayments = [$seeded['payments'][0]];
        for ($order = 2; $order <= 25; $order++) {
            $allPayments[] = RoscaFundService::savePayment([
                'rosca_fund_id' => $fund->id,
                'rosca_fund_member_id' => $member->id,
                'period_month' => Carbon::parse('2026-01-01')->addMonths($order - 1)->format('Y-m-01'),
                'installment_order' => $order,
                'scheduled_amount' => 100.0,
                'paid_amount' => $order === 2 ? 40.0 : ($order === 3 ? 60.0 : 100.0),
                'payment_date' => '2026-01-05',
            ]);
        }

        $preview = RoscaDeletionService::previewFundPayments($fund->id, false);
        $this->assertSame(RoscaDeletionPreviewBuilder::PREVIEW_ITEMS_LIMIT, count($preview['items']));
        $this->assertSame(5, $preview['items_remaining']);

        // Swap two amounts keeping total identical (40 <-> 60)
        DB::table('rosca_fund_payments')->where('id', $allPayments[1]->id)->update(['paid_amount' => 60.0]);
        DB::table('rosca_fund_payments')->where('id', $allPayments[2]->id)->update(['paid_amount' => 40.0]);

        $afterSwap = RoscaDeletionService::previewFundPayments($fund->id, false);
        $this->assertNotSame($preview['fingerprint'], $afterSwap['fingerprint']);

        // Modify record #25 (outside first 20 preview slice)
        DB::table('rosca_fund_payments')->where('id', $allPayments[24]->id)->update(['paid_amount' => 50.0]);
        $afterTailEdit = RoscaDeletionService::previewFundPayments($fund->id, false);
        $this->assertNotSame($afterSwap['fingerprint'], $afterTailEdit['fingerprint']);

        // Stale fingerprint is rejected
        try {
            RoscaDeletionService::deleteFundPayments($fund->id, false, 'Stale attempt', $afterSwap['fingerprint'], true);
            $this->fail('Expected ValidationException for stale fingerprint.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_unsettled_legacy_payout_marks_balance_unreliable_and_preserves_null_in_audit_log(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $seeded = $this->seedFundWithTransactions('Legacy Fund', RoscaInstallmentType::FIXED, 1000.0, 1);
        $fund = $seeded['fund'];
        $member = $seeded['members'][0];

        DB::table('rosca_fund_members')
            ->where('id', $member->id)
            ->update(['has_received_payout' => true, 'payout_date' => '2026-01-10', 'payout_amount' => null]);

        $preview = RoscaDeletionService::previewFundPayments($fund->id, false);
        $impact = $preview['financial']['impacts_by_fund'][0];
        $this->assertFalse($impact['before']['is_balance_reliable']);
        $this->assertNull($impact['before']['balance']);
        $this->assertFalse($impact['after']['is_balance_reliable']);
        $this->assertNull($impact['after']['balance']);
        $this->assertTrue($preview['can_execute']);
        $this->assertNotEmpty($preview['warnings']);

        // Execute with reset_payouts = true and verify null payout_amount is preserved in audit payload
        $previewReset = RoscaDeletionService::previewFundPayments($fund->id, true);
        RoscaDeletionService::deleteFundPayments($fund->id, true, 'Clear legacy fund', $previewReset['fingerprint'], true);

        $audit = UnifiedAuditLog::where('action_type', 'rosca_force_delete_fund_payments')->first();
        $this->assertNotNull($audit);
        $this->assertArrayHasKey('payout_amount', $audit->payload['affected_payouts'][0]);
        $this->assertNull($audit->payload['affected_payouts'][0]['payout_amount']);
    }

    public function test_atomic_rollback_on_audit_failure_leaves_all_tables_intact(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $seeded = $this->seedFundWithTransactions('Rollback Fund', RoscaInstallmentType::FIXED, 500.0, 2);
        $preview = RoscaDeletionService::previewFunds([$seeded['fund']->id]);

        UnifiedAuditLog::creating(static function (): void {
            throw new RuntimeException('Simulated audit failure');
        });

        try {
            RoscaDeletionService::deleteFunds([$seeded['fund']->id], 'Trigger rollback', $preview['fingerprint'], true);
            $this->fail('Expected RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated audit failure', $e->getMessage());
        } finally {
            UnifiedAuditLog::flushEventListeners();
            UnifiedAuditLog::boot();
        }

        $this->assertDatabaseHas('rosca_funds', ['id' => $seeded['fund']->id]);
        $this->assertSame(2, RoscaFundMember::where('rosca_fund_id', $seeded['fund']->id)->count());
        $this->assertSame(2, RoscaFundPayment::where('rosca_fund_id', $seeded['fund']->id)->count());
        $this->assertSame(0, UnifiedAuditLog::count());
    }

    public function test_audit_creating_returning_false_rolls_back_all_deletions(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $seeded = $this->seedFundWithTransactions('Silent Audit Cancel Fund', RoscaInstallmentType::FIXED, 500.0, 1);
        $preview = RoscaDeletionService::previewFundPayments($seeded['fund']->id, false);

        UnifiedAuditLog::creating(static fn (): bool => false);

        try {
            RoscaDeletionService::deleteFundPayments($seeded['fund']->id, false, 'Cancel audit silently', $preview['fingerprint'], true);
            $this->fail('Expected RuntimeException when audit log is not persisted.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        } finally {
            UnifiedAuditLog::flushEventListeners();
            UnifiedAuditLog::boot();
        }

        $this->assertSame(1, RoscaFundPayment::where('rosca_fund_id', $seeded['fund']->id)->count());
        $this->assertSame(0, UnifiedAuditLog::count());
    }

    public function test_clear_fund_payments_reaggregates_stale_member_without_vouchers_and_clears_hijri_payout_date(): void
    {
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        $seeded = $this->seedFundWithTransactions('Stale Member Fund', RoscaInstallmentType::FIXED, 1000.0, 1);
        $fund = $seeded['fund'];

        // Member with NO vouchers but stale historical paid_amount = 1000 and Hijri payout_date in metadata
        $staleMember = RoscaFundService::createMember([
            'rosca_fund_id' => $fund->id,
            'member_type' => 'external',
            'full_name' => 'Stale Paid Member',
            'turn_order' => 2,
            'installments_count' => 6,
            'monthly_installment' => 1000.0,
        ]);

        DB::table('rosca_fund_members')->where('id', $staleMember->id)->update([
            'paid_amount' => 1000.00,
            'remaining_amount' => 5000.00,
            'has_received_payout' => true,
            'payout_date' => '2026-02-01',
            'payout_amount' => 6000.00,
            'metadata' => json_encode([
                'hijri_dates' => [
                    'payout_month' => '1447-08-13',
                    'payout_date' => '1447-08-13',
                ],
            ]),
        ]);

        $preview = RoscaDeletionService::previewFundPayments($fund->id, true);
        RoscaDeletionService::deleteFundPayments($fund->id, true, 'Clear all + reset hijri', $preview['fingerprint'], true);

        $staleMember->refresh();
        $this->assertSame(0.0, (float) $staleMember->paid_amount);
        $this->assertSame(6000.0, (float) $staleMember->remaining_amount);
        $this->assertFalse((bool) $staleMember->has_received_payout);
        $this->assertNull($staleMember->payout_date);
        $this->assertNull($staleMember->payout_amount);
        $this->assertArrayNotHasKey('payout_date', $staleMember->metadata['hijri_dates'] ?? []);
        $this->assertSame('1447-08-13', $staleMember->metadata['hijri_dates']['payout_month'] ?? null);
    }

    public function test_confirmation_is_mandatory_and_fingerprint_is_bound_to_actor(): void
    {
        $adminA = $this->createSuperAdmin();
        $adminB = $this->createSuperAdmin();

        $this->actingAs($adminA);
        $seeded = $this->seedFundWithTransactions('Actor Bound Fund', RoscaInstallmentType::FIXED, 500.0, 1);
        $previewA = RoscaDeletionService::previewFunds([$seeded['fund']->id]);

        // Omitting confirmed (defaults to false) must fail
        try {
            RoscaDeletionService::deleteFunds([$seeded['fund']->id], 'No confirm', $previewA['fingerprint']);
            $this->fail('Expected ValidationException when confirmed is not explicitly true.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Super Admin B gets a different fingerprint and cannot execute with Admin A's fingerprint
        $this->actingAs($adminB);
        $previewB = RoscaDeletionService::previewFunds([$seeded['fund']->id]);
        $this->assertNotSame($previewA['fingerprint'], $previewB['fingerprint']);

        try {
            RoscaDeletionService::deleteFunds([$seeded['fund']->id], 'Cross actor attempt', $previewA['fingerprint'], true);
            $this->fail('Expected ValidationException when executing with another actor fingerprint.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $this->assertDatabaseHas('rosca_funds', ['id' => $seeded['fund']->id]);
    }

    public function test_translation_keys_match_between_arabic_and_english(): void
    {
        $ar = require base_path('lang/ar/funds.php');
        $en = require base_path('lang/en/funds.php');

        $flatten = static function (array $array, string $prefix = '') use (&$flatten): array {
            $keys = [];
            foreach ($array as $k => $v) {
                $full = $prefix === '' ? (string) $k : $prefix.'.'.$k;
                if (is_array($v)) {
                    $keys = array_merge($keys, $flatten($v, $full));
                } else {
                    $keys[] = $full;
                }
            }
            sort($keys);

            return $keys;
        };

        $this->assertSame(
            $flatten($ar['force_deletion'] ?? []),
            $flatten($en['force_deletion'] ?? []),
        );
    }

    public function test_livewire_actions_visibility_and_execution_for_super_admin_only(): void
    {
        $admin = $this->createSuperAdmin();
        $staff = $this->createStandardStaff();

        $this->actingAs($admin);
        $seeded = $this->seedFundWithTransactions('UI Fund', RoscaInstallmentType::FIXED, 1000.0, 1);

        // Staff cannot see force delete header actions
        $this->actingAs($staff);
        Livewire::test(ListRoscaFundPayments::class)
            ->assertActionHidden('forceClearFundPaymentsFromList');
        Livewire::test(EditRoscaFund::class, ['record' => $seeded['fund']->getRouteKey()])
            ->assertActionHidden('forceDeleteFund')
            ->assertActionHidden('forceClearFundPayments');

        // Super Admin sees and executes forceClearFundPaymentsFromList
        $this->actingAs($admin);
        Livewire::test(ListRoscaFunds::class)
            ->assertTableActionVisible('forceDeleteFund', $seeded['fund'])
            ->assertTableActionVisible('forceClearFundPayments', $seeded['fund']);

        $preview = RoscaDeletionService::previewFundPayments($seeded['fund']->id, false);

        Livewire::test(ListRoscaFundPayments::class)
            ->assertActionVisible('forceClearFundPaymentsFromList')
            ->callAction('forceClearFundPaymentsFromList', data: [
                'rosca_fund_id' => $seeded['fund']->id,
                'reset_payouts' => false,
                'fingerprint' => $preview['fingerprint'],
                'deletion_reason' => 'Livewire UI clear test',
                'confirm_permanent_deletion' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(0, RoscaFundPayment::where('rosca_fund_id', $seeded['fund']->id)->count());

        // Super Admin can also force delete fund directly from EditRoscaFund header action
        $fundPreview = RoscaDeletionService::previewFunds([$seeded['fund']->id]);
        Livewire::test(EditRoscaFund::class, ['record' => $seeded['fund']->getRouteKey()])
            ->assertActionVisible('forceDeleteFund')
            ->assertActionVisible('forceClearFundPayments')
            ->callAction('forceDeleteFund', data: [
                'fingerprint' => $fundPreview['fingerprint'],
                'deletion_reason' => 'Delete from EditRoscaFund header',
                'confirm_permanent_deletion' => true,
            ])
            ->assertHasNoActionErrors();

        $this->assertDatabaseMissing('rosca_funds', ['id' => $seeded['fund']->id]);
    }
}
