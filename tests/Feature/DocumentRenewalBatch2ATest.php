<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialCashDirection;
use App\Enums\GeneralStatus;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Filament\Pages\DocumentRenewals;
use App\Filament\Pages\MyTasks;
use App\Filament\Resources\SaudiEmployees\Pages\EmployeePerformance as SaudiEmployeePerformance;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Tasks\EmployeePerformanceAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalApprovalService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use App\Services\Tasks\TaskAssignmentItemReviewService;
use App\Services\Tasks\TaskAssignmentSummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DocumentRenewalBatch2ATest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RenewalDocumentRegistry::syncPermissionDefinitions();
        Permission::firstOrCreate(['name' => 'update_treasury_transaction', 'guard_name' => 'web']);
    }

    private function createSuperAdmin(string $email = 'super-2a@test.local'): User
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

    private function createLayer3Department(array $companyIds): Department
    {
        $previousUser = auth()->user();
        $this->actingAs($this->createSuperAdmin());

        $layer1 = Department::query()->create([
            'name' => 'Admin L1 '.uniqid(),
            'parent_id' => null,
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

    public function test_default_config_keeps_v2_inactive_and_v2_requests_cannot_close_directly_in_treasury(): void
    {
        Notification::fake();

        // Batch 2A must NOT activate v2 by default before Batch 2B is completed.
        $this->assertSame(1, RenewalDocumentRegistry::configuredWorkflowVersion());
        $this->assertFalse(RenewalDocumentRegistry::isV2WorkflowEnabled());

        config(['document_renewals.workflow_version' => 2]);
        $this->assertTrue(RenewalDocumentRegistry::isV2WorkflowEnabled());

        $company = $this->createCompany('Guard Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        FinancialTreasuryService::post(
            companyId: $company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 3000,
            description: 'Opening',
        );

        $layer3 = $this->createLayer3Department([$company->id]);
        $sup = $this->createSaudiEmployee($company, 'Sole Sup', 'solesup@test.local', ['department_id' => $layer3->id]);

        $treasury = $this->createSaudiEmployee($company, 'Treasury', 'tr2a@test.local');
        $treasury->user->givePermissionTo('update_treasury_transaction');

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $this->assertTrue($request->isRenewalV2());
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $request->status);
        $this->assertSame($sup->id, $request->responsible_employee_id);

        $submitted = DocumentRenewalApprovalService::submitForTreasury($sup->user, $request, [
            'fee_mode' => Invoice::RENEWAL_FEE_WITH_FEE,
            'amount' => 500,
            'new_expiry_date' => '2027-12-01',
        ]);

        // Even if workflow_version config is rolled back to 1, an existing v2 request MUST NOT close via v1 treasury approval!
        config(['document_renewals.workflow_version' => 1]);

        $this->assertThrows(
            fn () => DocumentRenewalApprovalService::approve($treasury->user, $submitted, 1),
            ValidationException::class
        );

        $this->assertSame(3000.0, FinancialTreasuryService::balance($company->id));
        $this->assertSame('2026-12-01', $company->fresh()->commercial_registration_expiry->toDateString());
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY, $submitted->fresh()->status);
    }

    public function test_v2_shared_owner_and_layer3_supervisor_equal_claim_deduplication_and_zero_one_many_rules(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        // Scenario A: 0 eligible claimants (only foreign + temporary Saudi in L3 + active owner with no employee record)
        $companyZero = $this->createCompany('Zero Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3Zero = $this->createLayer3Department([$companyZero->id]);

        $foreignUser = User::query()->create([
            'name' => 'Foreign Member',
            'email' => 'foreign-2a@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::FOREIGN_EMPLOYEE,
            'status' => GeneralStatus::ACTIVE,
        ]);
        Employee::query()->create([
            'user_id' => $foreignUser->id,
            'company_id' => $companyZero->id,
            'department_id' => $layer3Zero->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $tempSaudi = $this->createSaudiEmployee($companyZero, 'Temp Saudi', 'tempsaudi-2a@test.local', [
            'department_id' => $layer3Zero->id,
            'employment_type' => EmploymentType::TEMPORARY->value,
        ]);

        $ownerNoEmp = User::query()->create([
            'name' => 'Owner No Emp',
            'email' => 'ownernoemp-2a@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => GeneralStatus::ACTIVE,
        ]);
        Owner::query()->create([
            'user_id' => $ownerNoEmp->id,
            'company_id' => $companyZero->id,
            'status' => GeneralStatus::ACTIVE,
        ]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $zeroReq = UnifiedDeficiencyTask::documentRenewals()->where('company_id', $companyZero->id)->firstOrFail();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $zeroReq->status);
        $this->assertNull($zeroReq->responsible_employee_id);
        $this->assertNull($zeroReq->due_date);
        $this->assertTrue((bool) ($zeroReq->metadata['unassignable'] ?? false));
        $this->assertSame(0, TaskAssignment::count());

        // Owner without employee record CAN view the request and gets an explicit ineligibility reason
        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($ownerNoEmp, $zeroReq));
        $this->assertFalse(DocumentRenewalAccessService::canClaim($ownerNoEmp, $zeroReq));
        $this->assertSame('missing_employee_profile', DocumentRenewalAccessService::claimIneligibilityReason($ownerNoEmp, $zeroReq));
        $this->assertFalse(DocumentRenewalAccessService::canClaim($foreignUser, $zeroReq));
        $this->assertFalse(DocumentRenewalAccessService::canClaim($tempSaudi->user, $zeroReq));

        // Scenario B: 1 eligible claimant who holds BOTH active ownership AND Layer 3 supervision (must deduplicate to 1 and auto-assign!)
        $companyDual = $this->createCompany('Dual Corp', [
            'municipality_license_expiry' => '2026-12-01',
        ]);
        $layer3Dual = $this->createLayer3Department([$companyDual->id]);
        $dualEmp = $this->createSaudiEmployee(
            $companyDual,
            'Dual Owner Sup',
            'dual-2a@test.local',
            ['department_id' => $layer3Dual->id],
            ['user_type' => UserType::OWNER],
        );
        Owner::query()->create([
            'user_id' => $dualEmp->user_id,
            'company_id' => $companyDual->id,
            'status' => GeneralStatus::ACTIVE,
        ]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_MUNICIPALITY],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $dualReq = UnifiedDeficiencyTask::documentRenewals()->where('company_id', $companyDual->id)->firstOrFail();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $dualReq->status);
        $this->assertSame($dualEmp->id, $dualReq->responsible_employee_id);
        $this->assertNull($dualReq->assigned_by_user_id);
        $this->assertSame('auto_sole_candidate', $dualReq->metadata['assignment_mode'] ?? null);
        $dualAssignment = TaskAssignment::findOrFail($dualReq->metadata['task_assignment_id']);
        $this->assertNull($dualAssignment->created_by);

        // Scenario C: 2 eligible claimants (Active Owner NOT in Layer 3 + Eligible Layer 3 Supervisor) -> simultaneous equal claim
        $companyTwo = $this->createCompany('Two Claimants Corp', [
            'civil_defense_license_expiry' => '2026-12-01',
        ]);
        $layer3Two = $this->createLayer3Department([$companyTwo->id]);

        // Owner has NO Layer 3 department and NO renewal permissions — still fully eligible by active ownership!
        $ownerEmp = $this->createSaudiEmployee(
            $companyTwo,
            'Actual Owner',
            'owner-two@test.local',
            ['department_id' => null],
            ['user_type' => UserType::OWNER],
        );
        Owner::query()->create([
            'user_id' => $ownerEmp->user_id,
            'company_id' => $companyTwo->id,
            'status' => GeneralStatus::ACTIVE,
        ]);

        // Layer 3 supervisor has NO Layer 1 manager role and NO renewal permissions — still fully eligible!
        $supEmp = $this->createSaudiEmployee($companyTwo, 'L3 Supervisor', 'sup-two@test.local', [
            'department_id' => $layer3Two->id,
        ]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_CIVIL_DEFENSE],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $twoReq = UnifiedDeficiencyTask::documentRenewals()->where('company_id', $companyTwo->id)->firstOrFail();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $twoReq->status);
        $this->assertNull($twoReq->responsible_employee_id);
        $this->assertTrue(DocumentRenewalAccessService::canClaim($ownerEmp->user, $twoReq));
        $this->assertTrue(DocumentRenewalAccessService::canClaim($supEmp->user, $twoReq));

        // Owner claims first -> becomes sole assignee; supervisor cannot claim, but still views the request
        $claimed = DocumentRenewalClaimService::claim($ownerEmp->user, $twoReq);
        $this->assertFalse($claimed['already_claimed_by_user']);
        $this->assertSame($ownerEmp->id, $claimed['request']->responsible_employee_id);
        $this->assertSame($ownerEmp->user_id, $claimed['request']->assigned_by_user_id);
        $this->assertSame('manual_claim', $claimed['request']->metadata['assignment_mode'] ?? null);

        $this->assertFalse(DocumentRenewalAccessService::canClaim($supEmp->user, $claimed['request']));
        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($supEmp->user, $claimed['request']));
        $this->assertFalse(DocumentRenewalAccessService::canEditRenewalWork($supEmp->user, $claimed['request']));
        $this->assertTrue(DocumentRenewalAccessService::canEditRenewalWork($ownerEmp->user, $claimed['request']));

        $this->assertThrows(
            fn () => DocumentRenewalClaimService::claim($supEmp->user, $claimed['request']),
            ValidationException::class
        );
    }

    public function test_v2_owner_status_strict_active_only_and_null_status_inventory(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('Owner Status Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);

        $activeOwner = $this->createSaudiEmployee($company, 'Active Owner', 'ao@test.local', [], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $activeOwner->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);

        $inactiveOwner = $this->createSaudiEmployee($company, 'Inactive Owner', 'io@test.local', [], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $inactiveOwner->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::INACTIVE]);

        $blankStatusOwner = $this->createSaudiEmployee($company, 'Blank Owner', 'no@test.local', [], ['user_type' => UserType::OWNER]);
        $blankOwnerRow = Owner::query()->create(['user_id' => $blankStatusOwner->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);
        DB::table('owners')->where('id', $blankOwnerRow->id)->update(['status' => '']);

        // Only activeOwner is eligible (1 candidate -> auto-assigned!)
        $claimants = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id);
        $this->assertCount(1, $claimants);
        $this->assertSame($activeOwner->id, $claimants->first()->id);

        // Audit preview inventories NULL/blank status owners without mutating DB
        $preview = Layer3CompanySupervisionService::buildAuditPreview();
        $this->assertSame(1, $preview['totals']['active_owners_count']);
        $this->assertSame(1, $preview['totals']['inactive_owners_count']);
        $this->assertSame(1, $preview['totals']['null_status_owners_count']);
        $this->assertCount(1, $preview['owners_inventory']['null_status_owner_records']);
        $this->assertSame($blankOwnerRow->id, $preview['owners_inventory']['null_status_owner_records'][0]['owner_id']);
    }

    public function test_v2_after_commit_reevaluation_transitions_and_database_notification_deduplication(): void
    {
        config(['document_renewals.workflow_version' => 2]);
        config(['queue.default' => 'sync']);

        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany('Reeval Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);

        $ownerEmp = $this->createSaudiEmployee($company, 'Owner R', 'owner-r@test.local', [], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $ownerEmp->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);

        $supEmp = $this->createSaudiEmployee($company, 'Sup R', 'sup-r@test.local', ['department_id' => $layer3->id]);

        // Initial scan -> 2 eligible claimants -> available, each gets exactly 1 DB notification
        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $request->status);
        $this->assertSame(1, $ownerEmp->user->notifications()->count());
        $this->assertSame(1, $supEmp->user->notifications()->count());

        // Re-running scan must produce ZERO duplicate notifications
        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );
        $this->assertSame(1, $ownerEmp->user->notifications()->count());
        $this->assertSame(1, $supEmp->user->notifications()->count());

        // Admin deactivates supervisor -> afterCommit re-evaluation transitions 2 -> 1 -> auto-assigns to ownerEmp WITHOUT attributing created_by to admin!
        $this->actingAs($superAdmin);
        $supEmp->update(['status' => GeneralStatus::INACTIVE]);
        auth()->logout();

        $fresh = $request->fresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $fresh->status);
        $this->assertSame($ownerEmp->id, $fresh->responsible_employee_id);
        $this->assertNull($fresh->assigned_by_user_id);
        $this->assertSame('auto_sole_candidate', $fresh->metadata['assignment_mode'] ?? null);
        $assignment = TaskAssignment::findOrFail($fresh->metadata['task_assignment_id']);
        $this->assertNull($assignment->created_by);

        // Owner receives 1 auto_assigned notification; supervisor does NOT receive another
        $this->assertSame(2, $ownerEmp->user->notifications()->count());
        $this->assertSame(1, $supEmp->user->notifications()->count());

        // Queued stale 'available' notification must be denied by shouldSend() now that request is claimed
        $staleAvailNotif = new BaseSystemNotification(
            eventKey: 'document_renewal_available',
            customTitle: 't',
            customMessage: 'm',
            recordType: UnifiedDeficiencyTask::class,
            recordId: $fresh->id,
            context: [
                'routing_mode' => 'document_renewal_targeted',
                'renewal_event' => 'available',
            ],
        );
        $this->assertFalse($staleAvailNotif->shouldSend($supEmp->user->fresh(), 'database'));

        // Revoking access also strips action URL in NotificationDispatcher
        $this->assertNull(NotificationDispatcher::resolveActionUrlForRecipient($staleAvailNotif, $supEmp->user->fresh()));
    }

    public function test_v2_task_assignment_and_invoice_hard_guards_even_for_super_admin(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $superAdmin = $this->createSuperAdmin();
        $companyA = $this->createCompany('Home Co A');
        $companyB = $this->createCompany('Doc Co B', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$companyB->id]);

        // Supervisor lives in Company A, supervises Company B (cross-company!)
        $sup = $this->createSaudiEmployee($companyA, 'Cross Sup', 'crosssup@test.local', ['department_id' => $layer3->id]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $invoice = Invoice::findOrFail($request->metadata['invoice_id']);
        $assignment = TaskAssignment::findOrFail($request->metadata['task_assignment_id']);
        $item = TaskAssignmentItem::findOrFail($request->metadata['task_assignment_item_id']);

        // 1. Hard-deny InvoicePolicy even for Super Admin
        $this->assertFalse(Gate::forUser($superAdmin)->allows('update', $invoice));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $invoice));

        // 2. Hard-deny TaskAssignmentPolicy even for Super Admin
        $this->assertFalse(Gate::forUser($superAdmin)->allows('update', $assignment));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $assignment));

        // 3. Observer blocks deleting or mutating renewal TaskAssignment directly
        $this->assertThrows(fn () => $assignment->delete(), ValidationException::class);
        $this->assertThrows(fn () => $assignment->update(['employee_id' => $sup->id + 999]), ValidationException::class);

        // 4. Observer blocks postponing, changing due_date, weight, or deleting renewal TaskAssignmentItem
        $originalDueDate = $item->due_date->toDateString();
        $this->assertThrows(function () use ($item): void {
            $item->status = TaskStatus::POSTPONED;
            $item->metadata = array_merge($item->metadata ?? [], ['postponed_to_date' => '2027-01-15']);
            $item->save();
        }, ValidationException::class);
        $this->assertSame($originalDueDate, $item->fresh()->due_date->toDateString());

        $this->assertThrows(fn () => $item->update(['weight' => 99]), ValidationException::class);
        $this->assertThrows(fn () => $item->delete(), ValidationException::class);

        // 5. General due-date extension service blocks renewal items
        $this->assertFalse(TaskAssignmentItemReviewService::canExtendDueDate($superAdmin, $item));

        // 6. Cross-company authorizationCompanyId resolves to document company B (not null and not home company A!)
        $this->assertSame($companyB->id, $item->authorizationCompanyId(fresh: true));
    }

    public function test_v2_cross_company_numbering_no_home_owner_notification_and_employee_transfer_guard(): void
    {
        config(['document_renewals.workflow_version' => 2]);
        config(['queue.default' => 'sync']);

        $companyA = $this->createCompany('Home Co A2');
        $companyB = $this->createCompany('Doc Co B2');
        $companyC = $this->createCompany('Target Co C2');

        $ownerAUser = User::query()->create([
            'name' => 'Owner A',
            'email' => 'ownera-2a@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => GeneralStatus::ACTIVE,
        ]);
        Owner::query()->create(['user_id' => $ownerAUser->id, 'company_id' => $companyA->id, 'status' => GeneralStatus::ACTIVE]);

        $layer3B = $this->createLayer3Department([$companyB->id]);
        $supInA = $this->createSaudiEmployee($companyA, 'Sup Home A', 'suphomea@test.local', ['department_id' => $layer3B->id]);

        $workerInB = $this->createSaudiEmployee($companyB, 'Worker B', 'workerb@test.local');
        EmployeeDetail::query()->create([
            'employee_id' => $workerInB->id,
            'iqama_number' => '2555555555',
            'iqama_expiry' => '2026-12-01',
        ]);

        // Run scan with NO authenticated user (scheduled/console mode)
        auth()->logout();
        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_IQAMA],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $assignment = TaskAssignment::findOrFail($request->metadata['task_assignment_id']);

        // Transaction number uses Document Company B's company_id, NOT Home Company A!
        $this->assertStringContainsString("ASN-C{$companyB->id}-", $assignment->transaction_number);
        // Owner of Home Company A received ZERO notifications!
        $this->assertSame(0, $ownerAUser->notifications()->count());

        // Transfer workerInB to Company C -> submitting renewal on Company B MUST fail!
        $this->actingAs($this->createSuperAdmin());
        $workerInB->update(['company_id' => $companyC->id]);
        auth()->logout();

        $this->assertThrows(
            fn () => DocumentRenewalApprovalService::submitForTreasury($supInA->user, $request, [
                'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
                'amount' => 0,
                'new_expiry_date' => '2027-12-01',
            ]),
            ValidationException::class
        );
    }

    public function test_v2_unified_reassignment_before_and_after_claim_by_owner_and_supervisor(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany('Reassign Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);

        $ownerEmp = $this->createSaudiEmployee($company, 'Owner Reassign', 'oreassign@test.local', [], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $ownerEmp->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);

        $sup1 = $this->createSaudiEmployee($company, 'Sup 1', 'sup1-r@test.local', ['department_id' => $layer3->id]);
        $sup2 = $this->createSaudiEmployee($company, 'Sup 2', 'sup2-r@test.local', ['department_id' => $layer3->id]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();

        // Unified check: BEFORE claim, canReassign() MUST return false for everyone!
        $this->assertFalse(DocumentRenewalAccessService::canReassign($superAdmin, $request));
        $this->assertFalse(DocumentRenewalAccessService::canReassign($ownerEmp->user, $request));
        $this->assertFalse(DocumentRenewalAccessService::canReassign($sup1->user, $request));

        // Claim by sup1, then submit to treasury
        $claimed = DocumentRenewalClaimService::claim($sup1->user, $request);
        $submitted = DocumentRenewalApprovalService::submitForTreasury($sup1->user, $claimed['request'], [
            'fee_mode' => Invoice::RENEWAL_FEE_NO_FEE,
            'amount' => 0,
            'new_expiry_date' => '2027-12-01',
        ]);

        // After claim, Owner AND Layer 3 Supervisor can both reassign within the company
        $this->assertTrue(DocumentRenewalAccessService::canReassign($ownerEmp->user, $submitted));
        $this->assertTrue(DocumentRenewalAccessService::canReassign($sup2->user, $submitted));

        // Reassign by sup2 (Layer 3 supervisor) to ownerEmp -> resets pending_treasury back to claimed, preserves item & due_date!
        $originalItemId = $claimed['item']->id;
        $originalDueDate = $claimed['item']->due_date->toDateString();

        $reassignedItem = DocumentRenewalClaimService::reassign($sup2->user, $submitted, $ownerEmp, 'Coverage transfer');
        $this->assertSame($originalItemId, $reassignedItem->id);
        $this->assertSame($originalDueDate, $reassignedItem->due_date->toDateString());
        $this->assertSame(TaskStatus::IN_PROGRESS, $reassignedItem->status);
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED, $submitted->fresh()->status);
        $this->assertSame($ownerEmp->id, $submitted->fresh()->responsible_employee_id);
    }

    public function test_v2_my_tasks_owner_cross_company_access_and_document_renewals_branch_scope_fix(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $companyA = $this->createCompany('NonOwned Home A');
        $branchA1 = Branch::query()->create(['company_id' => $companyA->id, 'name' => 'A-B1', 'status' => 'active']);
        $branchA2 = Branch::query()->create(['company_id' => $companyA->id, 'name' => 'A-B2', 'status' => 'active']);

        $companyB = $this->createCompany('Owned Supervised B');
        $branchB1 = Branch::query()->create(['company_id' => $companyB->id, 'name' => 'B-B1', 'status' => 'active']);
        $branchB2 = Branch::query()->create(['company_id' => $companyB->id, 'name' => 'B-B2', 'status' => 'active']);

        // Owner owns Company B, but their own Employee record sits in Company A (not owned!)
        $ownerEmp = $this->createSaudiEmployee(
            $companyA,
            'Cross Owner',
            'crossowner@test.local',
            ['branch_id' => $branchA1->id],
            ['user_type' => UserType::OWNER],
        );
        Owner::query()->create(['user_id' => $ownerEmp->user_id, 'company_id' => $companyB->id, 'status' => GeneralStatus::ACTIVE]);

        $this->actingAs($ownerEmp->user);
        $this->assertTrue(MyTasks::canAccess());
        $this->assertTrue(EmployeePerformanceAccessService::canViewEmployeeRecord($ownerEmp->user, $ownerEmp));
        $row = TaskAssignmentSummaryService::employeeRow($ownerEmp->id, [
            'month' => now()->format('Y-m'),
            'self_employee_id' => $ownerEmp->id,
        ]);
        $this->assertNotNull($row);

        // Only MyTasks enables renewal self-service, NOT HR EmployeePerformance page
        $this->assertTrue((new MyTasks)->supportsRenewalSelfService());
        $this->assertFalse((new SaudiEmployeePerformance)->supportsRenewalSelfService());

        auth()->logout();

        // Branch-restricted Layer 3 supervisor of Company B (restricted to branchA1 in Company A) + update_treasury_transaction
        $layer3B = $this->createLayer3Department([$companyB->id]);
        $branchRestrictedSup = $this->createSaudiEmployee($companyA, 'Branch Sup', 'branchsup@test.local', [
            'branch_id' => $branchA1->id,
            'department_id' => $layer3B->id,
        ]);
        $branchRestrictedSup->user->givePermissionTo('update_treasury_transaction');

        $workerB2 = $this->createSaudiEmployee($companyB, 'Worker B2', 'wb2@test.local', ['branch_id' => $branchB2->id]);
        EmployeeDetail::query()->create(['employee_id' => $workerB2->id, 'iqama_number' => '2666666661', 'iqama_expiry' => '2026-12-01']);

        $workerA2 = $this->createSaudiEmployee($companyA, 'Worker A2', 'wa2@test.local', ['branch_id' => $branchA2->id]);
        EmployeeDetail::query()->create(['employee_id' => $workerA2->id, 'iqama_number' => '2666666662', 'iqama_expiry' => '2026-12-01']);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_IQAMA],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $reqB2 = UnifiedDeficiencyTask::documentRenewals()->where('company_id', $companyB->id)->firstOrFail();
        $reqA2 = UnifiedDeficiencyTask::documentRenewals()->where('company_id', $companyA->id)->firstOrFail();

        $this->actingAs($branchRestrictedSup->user);
        $this->assertTrue(DocumentRenewals::canAccess());

        $visibleIds = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $branchRestrictedSup->user,
        )->pluck('id')->all();

        // Must see Company B Branch 2 (supervised all-branches), must NOT see Company A Branch 2 (restricted to A-B1)!
        $this->assertContains($reqB2->id, $visibleIds);
        $this->assertNotContains($reqA2->id, $visibleIds);
    }

    public function test_v2_scan_avoids_n_plus_one_queries(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $company = $this->createCompany('Perf V2 Corp');
        $layer3 = $this->createLayer3Department([$company->id]);
        $ownerEmp = $this->createSaudiEmployee($company, 'Perf Owner', 'po@test.local', [], ['user_type' => UserType::OWNER]);
        Owner::query()->create(['user_id' => $ownerEmp->user_id, 'company_id' => $company->id, 'status' => GeneralStatus::ACTIVE]);
        $this->createSaudiEmployee($company, 'Perf Sup', 'ps@test.local', ['department_id' => $layer3->id]);

        for ($i = 1; $i <= 12; $i++) {
            $emp = $this->createSaudiEmployee($company, "V2 Emp {$i}", "v2emp{$i}@test.local");
            EmployeeDetail::query()->create([
                'employee_id' => $emp->id,
                'iqama_number' => '29000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'iqama_expiry' => '2026-12-01',
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $summary = DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_IQAMA],
            dryRun: true,
            asOfDate: Carbon::parse('2026-12-20'),
        );
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(12, $summary['due_count']);
        $this->assertSame(12, $summary['created_count']);
        $this->assertLessThan(20, $queryCount, "Expected batched v2 scan without N+1, got {$queryCount}");
    }

    public function test_v2_reevaluation_two_to_zero_and_zero_to_two_transitions(): void
    {
        config(['document_renewals.workflow_version' => 2]);
        config(['queue.default' => 'sync']);

        $superAdmin = $this->createSuperAdmin();
        $company = $this->createCompany('Zero Two Corp', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3 = $this->createLayer3Department([$company->id]);

        $sup1 = $this->createSaudiEmployee($company, 'Sup Z1', 'supz1@test.local', ['department_id' => $layer3->id]);
        $sup2 = $this->createSaudiEmployee($company, 'Sup Z2', 'supz2@test.local', ['department_id' => $layer3->id]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $request->status);
        $this->assertFalse((bool) ($request->metadata['unassignable'] ?? false));

        // Transition 2 -> 0 inside one transaction so afterCommit runs once with 0 candidates
        $this->actingAs($superAdmin);
        DB::transaction(function () use ($sup1, $sup2): void {
            $sup1->update(['status' => GeneralStatus::INACTIVE]);
            $sup2->update(['status' => GeneralStatus::INACTIVE]);
        });
        auth()->logout();

        $freshZero = $request->fresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $freshZero->status);
        $this->assertNull($freshZero->responsible_employee_id);
        $this->assertTrue((bool) ($freshZero->metadata['unassignable'] ?? false));
        $this->assertSame(1, $superAdmin->notifications()->where('data->event_key', 'document_renewal_unassignable')->count());

        // Transition 0 -> 2 inside one transaction -> clears unassignable and notifies the 2 new claimants once each
        $sup3 = $this->createSaudiEmployee($company, 'Sup Z3', 'supz3@test.local');
        $sup4 = $this->createSaudiEmployee($company, 'Sup Z4', 'supz4@test.local');

        $this->actingAs($superAdmin);
        DB::transaction(function () use ($sup3, $sup4, $layer3): void {
            $sup3->update(['department_id' => $layer3->id]);
            $sup4->update(['department_id' => $layer3->id]);
        });
        auth()->logout();

        $freshTwo = $request->fresh();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $freshTwo->status);
        $this->assertFalse((bool) ($freshTwo->metadata['unassignable'] ?? true));
        $this->assertSame(2, (int) ($freshTwo->metadata['eligible_claimants_count'] ?? 0));
        $this->assertSame(1, $sup3->user->notifications()->where('data->event_key', 'document_renewal_available')->count());
        $this->assertSame(1, $sup4->user->notifications()->where('data->event_key', 'document_renewal_available')->count());
    }

    public function test_v2_my_tasks_claim_and_submit_renewal_end_to_end(): void
    {
        Notification::fake();
        config(['document_renewals.workflow_version' => 2]);

        $companyA = $this->createCompany('MT Home A');
        $companyB = $this->createCompany('MT Doc B', [
            'commercial_registration_expiry' => '2026-12-01',
        ]);
        $layer3B = $this->createLayer3Department([$companyB->id]);

        $ownerEmp = $this->createSaudiEmployee(
            $companyA,
            'MT Owner',
            'mtowner@test.local',
            [],
            ['user_type' => UserType::OWNER],
        );
        Owner::query()->create(['user_id' => $ownerEmp->user_id, 'company_id' => $companyB->id, 'status' => GeneralStatus::ACTIVE]);
        $supEmp = $this->createSaudiEmployee($companyA, 'MT Sup', 'mtsup@test.local', ['department_id' => $layer3B->id]);

        DocumentRenewalRequestService::scan(
            types: [RenewalDocumentRegistry::TYPE_COMMERCIAL_REGISTRATION],
            asOfDate: Carbon::parse('2026-12-20'),
        );

        $request = UnifiedDeficiencyTask::documentRenewals()->firstOrFail();
        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE, $request->status);

        $this->actingAs($ownerEmp->user);
        $page = new MyTasks;
        $page->mountHasTaskPerformanceDashboard();

        $this->assertCount(1, $page->availableRenewalRequests);
        $this->assertSame($request->id, $page->availableRenewalRequests->first()->id);

        // Claim from MyTasks
        $page->claimRenewalRequest($request->id);
        $this->assertCount(0, $page->availableRenewalRequests);
        $this->assertSame($ownerEmp->id, $request->fresh()->responsible_employee_id);

        // Claimed item is visible in MyTasks performanceItems and submittable
        $item = TaskAssignmentItem::where('renewal_request_id', $request->id)->firstOrFail();
        $this->assertTrue($page->canSubmitRenewalItem($item->fresh(['renewalRequest'])));

        // Submit renewal for treasury from MyTasks
        $page->activeRenewalRequestId = $request->id;
        $page->renewalFeeMode = Invoice::RENEWAL_FEE_NO_FEE;
        $page->renewalNewExpiryDate = '2027-12-01';
        $page->renewalNotes = 'Renewed without fee via MyTasks';
        $page->submitRenewalForTreasury();

        $this->assertSame(UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY, $request->fresh()->status);
        $this->assertSame(TaskStatus::PENDING_REVIEW, $item->fresh()->status);

        // Supervisor can no longer see it as available in MyTasks
        $this->actingAs($supEmp->user);
        $supPage = new MyTasks;
        $supPage->mountHasTaskPerformanceDashboard();
        $this->assertCount(0, $supPage->availableRenewalRequests);
    }
}
