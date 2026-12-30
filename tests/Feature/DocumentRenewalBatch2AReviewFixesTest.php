<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Filament\Pages\DocumentRenewals;
use App\Filament\Pages\MyTasks;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Owner;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DocumentRenewalBatch2AReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RenewalDocumentRegistry::syncPermissionDefinitions();
        Permission::firstOrCreate(['name' => 'update_treasury_transaction', 'guard_name' => 'web']);
    }

    private function createSuperAdmin(string $email = 'super-2a-fix@test.local'): User
    {
        return User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => 'Super Admin',
                'password' => bcrypt('password'),
                'user_type' => UserType::SUPER_ADMIN,
                'status' => GeneralStatus::ACTIVE,
            ]
        );
    }

    private function createCompany(string $name, array $overrides = []): Company
    {
        return Company::query()->create(array_merge([
            'trade_name' => $name,
            'status' => GeneralStatus::ACTIVE,
        ], $overrides));
    }

    private function createSaudiEmployee(
        Company $company,
        string $name,
        string $email,
        array $employeeOverrides = [],
        array $userOverrides = [],
    ): Employee {
        $user = User::query()->create(array_merge([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => GeneralStatus::ACTIVE,
        ], $userOverrides));

        return Employee::query()->create(array_merge([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ], $employeeOverrides));
    }

    private function createLayer3Department(array $companyIds, ?Employee $layer1Manager = null): Department
    {
        $previousUser = auth()->user();
        $this->actingAs($this->createSuperAdmin());

        $layer1 = Department::query()->create([
            'name' => 'Admin L1 '.uniqid(),
            'parent_id' => null,
            'manager_id' => $layer1Manager?->id,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $layer2 = Department::query()->create([
            'name' => 'Main L2 '.uniqid(),
            'parent_id' => $layer1->id,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $layer3 = Department::query()->create([
            'name' => 'Sub L3 '.uniqid(),
            'parent_id' => $layer2->id,
            'is_global' => count($companyIds) > 1,
            'company_id' => count($companyIds) > 1 ? null : ($companyIds[0] ?? null),
            'status' => GeneralStatus::ACTIVE,
        ]);

        if ($companyIds !== []) {
            $layer3->companies()->sync($companyIds);
        }

        if ($previousUser) {
            $this->actingAs($previousUser);
        } else {
            auth()->logout();
        }

        return $layer3;
    }

    // -------------------------------------------------------------------------
    // Issue 1: Live claimant re-check before auto-assign inside transaction
    // -------------------------------------------------------------------------

    public function test_issue1_v2_ensure_request_rechecks_live_claimants_when_precomputed_supervisor_replaced(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('LiveCheck Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);

        $sup1 = $this->createSaudiEmployee($company, 'Sup One', 'sup1-live@test.local', ['department_id' => $layer3->id]);
        $sup2 = $this->createSaudiEmployee($company, 'Sup Two', 'sup2-live@test.local');

        // Scan gathers candidates at start -> sup1 is sole candidate
        $stalePrecomputed = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id);
        $this->assertSame([$sup1->id], $stalePrecomputed->pluck('id')->all());

        // Before ensureRequest creates the task: sup1 leaves department and sup2 enters
        $this->actingAs($this->createSuperAdmin());
        $sup1->update(['department_id' => null]);
        $sup2->update(['department_id' => $layer3->id]);
        auth()->logout();

        $result = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-01',
            sourceLabel: $company->trade_name,
            precomputedEligibleManagers: $stalePrecomputed,
        );

        $request = $result['request']->fresh();
        $this->assertTrue($result['created']);
        $this->assertSame(1, $result['eligible_count']);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $request->status);
        $this->assertSame($sup2->id, (int) $request->responsible_employee_id);
        $this->assertNotSame($sup1->id, (int) $request->responsible_employee_id);
        $this->assertSame(1, (int) ($request->metadata['eligible_claimants_count'] ?? -1));
    }

    public function test_issue1_v2_ensure_request_marks_unassignable_when_sole_precomputed_leaves_without_replacement(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('LiveEmpty Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);
        $sup1 = $this->createSaudiEmployee($company, 'Sole Departing', 'sole-dep@test.local', ['department_id' => $layer3->id]);

        $stalePrecomputed = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id);

        $this->actingAs($this->createSuperAdmin());
        $sup1->update(['department_id' => null]);
        auth()->logout();

        $result = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-01',
            sourceLabel: $company->trade_name,
            precomputedEligibleManagers: $stalePrecomputed,
        );

        $request = $result['request']->fresh();
        $this->assertSame(0, $result['eligible_count']);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $request->status);
        $this->assertNull($request->responsible_employee_id);
        $this->assertTrue((bool) ($request->metadata['unassignable'] ?? false));
        $this->assertSame(0, (int) ($request->metadata['eligible_claimants_count'] ?? -1));
    }

    public function test_issue1_v2_ensure_request_stays_available_when_second_candidate_joins_after_precompute(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('LiveMulti Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);
        $sup1 = $this->createSaudiEmployee($company, 'Sup First', 'sup1-m@test.local', ['department_id' => $layer3->id]);
        $sup2 = $this->createSaudiEmployee($company, 'Sup Second', 'sup2-m@test.local');

        $stalePrecomputed = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id);
        $this->assertCount(1, $stalePrecomputed);

        $this->actingAs($this->createSuperAdmin());
        $sup2->update(['department_id' => $layer3->id]);
        auth()->logout();

        $result = DocumentRenewalRequestService::ensureRequest(
            documentType: RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION,
            source: $company,
            companyId: $company->id,
            branchId: null,
            expiryDate: '2026-12-01',
            sourceLabel: $company->trade_name,
            precomputedEligibleManagers: $stalePrecomputed,
        );

        $request = $result['request']->fresh();
        $this->assertSame(2, $result['eligible_count']);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $request->status);
        $this->assertNull($request->responsible_employee_id);
        $this->assertFalse((bool) ($request->metadata['unassignable'] ?? true));
        $this->assertSame(2, (int) ($request->metadata['eligible_claimants_count'] ?? -1));
    }

    // -------------------------------------------------------------------------
    // Issue 2: Drop V2 access when assignee loses supervision/ownership scope
    // -------------------------------------------------------------------------

    public function test_issue2_v2_supervisor_loses_view_list_mytasks_and_queued_notifications_when_removed_from_department(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2, 'document_renewals.enabled' => true]);

        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany('RevokeScope Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);

        $ownerEmp = $this->createSaudiEmployee($company, 'Owner Keep', 'owner-keep@test.local', [], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $ownerEmp->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);

        $sup = $this->createSaudiEmployee($company, 'Sup Removed', 'sup-removed@test.local', ['department_id' => $layer3->id]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $claimed = DocumentRenewalClaimService::claim($sup->user, $request);
        $claimedReq = $claimed['request'];
        $item = $claimed['item'];

        // Before removal: supervisor can view, edit, and sees it in visible list
        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($sup->user, $claimedReq));
        $this->assertTrue(DocumentRenewalAccessService::canEditRenewalWork($sup->user, $claimedReq));

        // Remove supervisor from Layer 3 department (loses last qualifying role)
        $this->actingAs($superAdmin);
        $sup->update(['department_id' => null]);
        auth()->logout();

        $supUserFresh = $sup->user->fresh();
        $reqFresh = $claimedReq->fresh();

        // 1. Access dropped everywhere for former supervisor
        $this->assertFalse(DocumentRenewalAccessService::canViewRequest($supUserFresh, $reqFresh));
        $this->assertFalse(DocumentRenewalAccessService::canEditRenewalWork($supUserFresh, $reqFresh));
        $this->assertFalse(DocumentRenewalAccessService::canAccessPage($supUserFresh));

        $visibleIds = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $supUserFresh,
        )->pluck('id')->all();
        $this->assertNotContains($reqFresh->id, $visibleIds);

        // 2. Historical record preserved & management can still view and reassign
        $this->assertSame($sup->id, (int) $reqFresh->responsible_employee_id);
        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($ownerEmp->user, $reqFresh));
        $this->assertTrue(DocumentRenewalAccessService::canReassign($ownerEmp->user, $reqFresh));
        $this->assertTrue(DocumentRenewalAccessService::canReassign($superAdmin, $reqFresh));

        // 3. Queued returned/approved notifications MUST be denied for former V2 supervisor
        $reqFresh->update(['status' => UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED]);
        $returnedNotif = new BaseSystemNotification(
            eventKey: 'document_renewal_returned',
            customTitle: 'Returned',
            customMessage: 'Fix',
            recordType: UnifiedDeficiencyTask::class,
            recordId: $reqFresh->id,
            context: [
                'routing_mode' => 'document_renewal_targeted',
                'renewal_event' => 'returned',
                'submission_version' => 0,
                'expected_employee_id' => $sup->id,
            ],
        );
        $this->assertFalse($returnedNotif->shouldSend($supUserFresh, 'database'));

        // Restore claimed status for MyTasks modal test
        $reqFresh->update(['status' => UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED]);

        // 4. Livewire MyTasks: open modal BEFORE revocation, then revoke supervision -> activeRenewalRequest returns null, form resets, submission blocked
        // Temporarily restore department as super admin so supervisor can open modal legitimately
        $this->actingAs($superAdmin);
        $sup->update(['department_id' => $layer3->id]);
        $this->actingAs($sup->user->fresh());

        $component = Livewire::test(MyTasks::class)
            ->call('openRenewalSubmitModal', $item->id)
            ->assertSet('activeRenewalRequestId', $reqFresh->id)
            ->set('renewalNewExpiryDate', '2028-01-01');

        // Revoke supervision while modal is open
        $this->actingAs($superAdmin);
        $sup->update(['department_id' => null]);
        $this->actingAs($sup->user->fresh());

        $component->call('submitRenewalForTreasury')
            ->assertDispatched('close-modal')
            ->assertSet('activeRenewalRequestId', null)
            ->assertSet('renewalNewExpiryDate', null);

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $reqFresh->fresh()->status);
        $this->assertNull($component->instance()->activeRenewalRequest());
        $this->assertFalse($component->instance()->canViewRenewalItem($item->fresh(['renewalRequest'])));

        // 5. Treasury permission alone must NOT grant V2 assignee 'returned' notification after losing supervision
        $sup->user->givePermissionTo('update_treasury_transaction');
        $reqFresh->update(['status' => UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED]);
        $this->assertFalse($returnedNotif->shouldSend($sup->user->fresh(), 'database'));

        // 6. Admin indicator (Section 4.2): DocumentRenewals shows assignee_lost_eligibility to reassigners and clears after reassignment
        $reqFresh->update(['status' => UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED]);
        $this->actingAs($ownerEmp->user);
        $page = new DocumentRenewals;
        $this->assertTrue($page->isV2AssigneeIneligible($reqFresh->fresh()));

        // Reassign to eligible owner -> indicator disappears
        DocumentRenewalClaimService::reassign($ownerEmp->user, $reqFresh->fresh(), $ownerEmp, 'Lost supervision');
        $pageAfter = new DocumentRenewals;
        $this->assertFalse($pageAfter->isV2AssigneeIneligible($reqFresh->fresh()));
    }

    public function test_issue2_v2_owner_who_loses_supervision_retains_access_via_active_ownership(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany('DualRole Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);

        $dualEmp = $this->createSaudiEmployee($company, 'Dual Owner Sup', 'dual@test.local', ['department_id' => $layer3->id], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $dualEmp->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();

        // Remove supervision, keep active ownership -> still has access
        $this->actingAs($superAdmin);
        $dualEmp->update(['department_id' => null]);
        auth()->logout();

        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($dualEmp->user->fresh(), $request->fresh()));
        $this->assertTrue(DocumentRenewalAccessService::canEditRenewalWork($dualEmp->user->fresh(), $request->fresh()));

        // Now also deactivate ownership -> loses access completely
        Owner::query()->where('user_id', $dualEmp->user_id)->update(['status' => GeneralStatus::INACTIVE]);
        $this->assertFalse(DocumentRenewalAccessService::canViewRequest($dualEmp->user->fresh(), $request->fresh()));
        $this->assertFalse(DocumentRenewalAccessService::canEditRenewalWork($dualEmp->user->fresh(), $request->fresh()));
    }

    // -------------------------------------------------------------------------
    // Issue 4: Strict V1 isolation from V2 rules
    // -------------------------------------------------------------------------

    public function test_issue4_v1_requests_follow_baseline_rules_and_exclude_layer3_supervisor(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 1, 'document_renewals.enabled' => true]);

        $company = $this->createCompany('V1Iso Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $branch1 = Branch::query()->create(['company_id' => $company->id, 'name' => 'B1', 'status' => 'active']);
        $branch2 = Branch::query()->create(['company_id' => $company->id, 'name' => 'B2', 'status' => 'active']);

        // Layer 1 manager for V1
        $l1Manager = $this->createSaudiEmployee($company, 'L1 Mgr', 'l1mgr-v1@test.local');
        $l1Manager->user->givePermissionTo(RenewalDocumentRegistry::permissionFor(RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION));
        $layer3 = $this->createLayer3Department([$company->id], $l1Manager);

        // Layer 3 supervisor (NOT owner, NOT super admin, NOT L1 manager)
        $l3Sup = $this->createSaudiEmployee($company, 'L3 Sup V1', 'l3sup-v1@test.local', ['department_id' => $layer3->id]);

        // Scan under V1 -> creates V1 request
        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $v1Request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $this->assertFalse($v1Request->isRenewalV2());

        // Claim by L1 manager
        $claimed = DocumentRenewalClaimService::claim($l1Manager->user, $v1Request);
        $v1Claimed = $claimed['request'];

        // Layer 3 supervisor MUST NOT view or reassign a V1 request claimed by someone else (even when config switches to 2!)
        foreach ([1, 2] as $configuredVersion) {
            config(['document_renewals.workflow_version' => $configuredVersion]);

            $this->assertFalse(
                DocumentRenewalAccessService::canViewRequest($l3Sup->user, $v1Claimed),
                "L3 supervisor must NOT view V1 request when workflow_version={$configuredVersion}"
            );
            $this->assertFalse(
                DocumentRenewalAccessService::canReassign($l3Sup->user, $v1Claimed),
                "L3 supervisor must NOT reassign V1 request when workflow_version={$configuredVersion}"
            );

            $visibleIds = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
                UnifiedDeficiencyTask::query()->documentRenewals(),
                $l3Sup->user,
            )->pluck('id')->all();
            $this->assertNotContains($v1Claimed->id, $visibleIds);
        }

        // Treasury-only user on V1: list query only shows pending_treasury, NOT claimed
        $treasury = $this->createSaudiEmployee($company, 'Treas V1', 'treas-v1@test.local', ['branch_id' => $branch1->id]);
        $treasury->user->givePermissionTo('update_treasury_transaction');
        $v1Claimed->update(['metadata' => array_merge($v1Claimed->metadata ?? [], ['branch_id' => $branch1->id])]);

        $treasuryVisibleIds = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $treasury->user,
        )->pluck('id')->all();
        $this->assertNotContains($v1Claimed->id, $treasuryVisibleIds);
    }

    // -------------------------------------------------------------------------
    // Issue 3: Live (non-dryRun) scan & re-scan performance
    // -------------------------------------------------------------------------

    public function test_issue3_v2_rescan_without_changes_stays_bounded_with_zero_writes(): void
    {
        config(['document_renewals.workflow_version' => 2, 'queue.default' => 'sync']);

        $company = $this->createCompany('PerfLive Corp');
        $layer3 = $this->createLayer3Department([$company->id]);
        $ownerEmp = $this->createSaudiEmployee($company, 'Perf Owner', 'po-live@test.local', [], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $ownerEmp->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);
        $this->createSaudiEmployee($company, 'Perf Sup', 'ps-live@test.local', ['department_id' => $layer3->id]);

        for ($i = 1; $i <= 12; $i++) {
            $emp = $this->createSaudiEmployee($company, "Live Emp {$i}", "liveemp{$i}@test.local");
            EmployeeDetail::query()->create([
                'employee_id' => $emp->id,
                'iqama_number' => '29100000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'iqama_expiry' => '2026-12-01',
            ]);
        }

        // First live scan creates 12 available requests and delivers DB notifications
        $first = DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_IQAMA],
            dryRun: false,
            asOfDate: Carbon::parse('2026-12-20'),
        );
        $this->assertSame(12, $first['created_count']);

        // Measure re-scan with 12 stable requests
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rescan12 = DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_IQAMA],
            dryRun: false,
            asOfDate: Carbon::parse('2026-12-20'),
        );
        $queries12 = DB::getQueryLog();
        DB::disableQueryLog();

        $writeQueries12 = array_filter($queries12, fn (array $q): bool => (bool) preg_match('/^\s*(insert|update|delete)\b/i', $q['query']));

        $this->assertSame(0, $rescan12['created_count']);
        $this->assertCount(0, $writeQueries12, 'Re-scan with no changes must execute ZERO write queries');
        $this->assertLessThanOrEqual(50, count($queries12), 'Expected <= 50 queries on 12-request stable re-scan, got '.count($queries12));

        // Add 12 more (total 24 requests on same company) and verify query growth <= 5
        for ($i = 13; $i <= 24; $i++) {
            $emp = $this->createSaudiEmployee($company, "Live Emp {$i}", "liveemp{$i}@test.local");
            EmployeeDetail::query()->create([
                'employee_id' => $emp->id,
                'iqama_number' => '29100000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'iqama_expiry' => '2026-12-01',
            ]);
        }

        $secondCreate = DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_IQAMA],
            dryRun: false,
            asOfDate: Carbon::parse('2026-12-20'),
        );
        $this->assertSame(12, $secondCreate['created_count']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $rescan24 = DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_IQAMA],
            dryRun: false,
            asOfDate: Carbon::parse('2026-12-20'),
        );
        $queries24 = DB::getQueryLog();
        DB::disableQueryLog();

        $writeQueries24 = array_filter($queries24, fn (array $q): bool => (bool) preg_match('/^\s*(insert|update|delete)\b/i', $q['query']));
        $this->assertSame(0, $rescan24['created_count']);
        $this->assertCount(0, $writeQueries24);
        $this->assertLessThanOrEqual(
            count($queries12) + 5,
            count($queries24),
            '24-request re-scan must add at most 5 queries over 12-request re-scan (12='.count($queries12).', 24='.count($queries24).')'
        );
    }

    public function test_issue3_candidate_swap_notifies_only_newcomer_and_source_conflict_clears_on_fix(): void
    {
        config(['document_renewals.workflow_version' => 2, 'queue.default' => 'sync']);

        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany('SwapConflict Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);

        $ownerEmp = $this->createSaudiEmployee($company, 'Owner Swap', 'oswap@test.local', [], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $ownerEmp->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);
        $sup1 = $this->createSaudiEmployee($company, 'Sup Swap 1', 'sswap1@test.local', ['department_id' => $layer3->id]);
        $sup2 = $this->createSaudiEmployee($company, 'Sup Swap 2', 'sswap2@test.local');

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $this->assertSame(1, $ownerEmp->user->notifications()->count());
        $this->assertSame(1, $sup1->user->notifications()->count());
        $this->assertSame(0, $sup2->user->notifications()->count());

        // Swap sup1 -> sup2 atomically (count stays 2): reevaluation must notify ONLY sup2, no duplicate to owner!
        $this->actingAs($superAdmin);
        DB::transaction(function () use ($sup1, $sup2, $layer3): void {
            $sup1->update(['department_id' => null]);
            $sup2->update(['department_id' => $layer3->id]);
        });
        auth()->logout();
        DocumentRenewalRequestService::reevaluateAvailableRequests([$company->id]);

        $this->assertSame(1, $ownerEmp->user->notifications()->count(), 'Owner must not get duplicate notification');
        $this->assertSame(1, $sup2->user->notifications()->count(), 'New supervisor must receive available notification');

        // Source conflict then fix with sole candidate:
        // Change CR expiry outside workflow -> remove sup2 so ownerEmp is sole candidate -> source_conflict flagged
        $company->update(['commercial_registration_expiry' => '2026-12-15']);
        $this->actingAs($superAdmin);
        $sup2->update(['department_id' => null]);
        auth()->logout();

        $freshConflict = $request->fresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $freshConflict->status);
        $this->assertTrue((bool) ($freshConflict->metadata['source_conflict'] ?? false));

        // New supervisor joins while source is STILL conflicted -> conflict MUST remain, NO available notification sent!
        $sup3 = $this->createSaudiEmployee($company, 'Sup Conflict Join', 'sconflict3@test.local');
        $this->actingAs($superAdmin);
        $sup3->update(['department_id' => $layer3->id]);
        auth()->logout();

        $afterJoin = $request->fresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $afterJoin->status);
        $this->assertTrue((bool) ($afterJoin->metadata['source_conflict'] ?? false), 'source_conflict must NOT be cleared when a new supervisor joins without fixing the source');
        $this->assertSame(2, (int) ($afterJoin->metadata['eligible_claimants_count'] ?? -1));
        $this->assertSame(0, $sup3->user->notifications()->count(), 'New supervisor must NOT receive available notification while source_conflict is active');

        // Remove sup3 so ownerEmp is sole candidate again, then fix source expiry -> clears conflict and auto-assigns
        $this->actingAs($superAdmin);
        $sup3->update(['department_id' => null]);
        auth()->logout();

        $company->update(['commercial_registration_expiry' => '2026-12-01']);
        DocumentRenewalRequestService::reevaluateAvailableRequests([$company->id]);

        $freshResolved = $request->fresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $freshResolved->status);
        $this->assertSame($ownerEmp->id, (int) $freshResolved->responsible_employee_id);
        $this->assertArrayNotHasKey('source_conflict', $freshResolved->metadata ?? []);
    }
}
