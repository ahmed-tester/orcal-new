<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DocumentRenewalVisibilityParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RenewalDocumentRegistry::syncPermissionDefinitions();
        Permission::firstOrCreate(['name' => 'update_treasury_transaction', 'guard_name' => 'web']);
    }

    private function createSuperAdmin(string $email = 'super-1d@test.local'): User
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

    private function createCompany(string $name): Company
    {
        return Company::query()->create([
            'trade_name' => $name,
            'status' => GeneralStatus::ACTIVE,
        ]);
    }

    private function createUser(string $name, string $email, UserType $type = UserType::SAUDI_EMPLOYEE, GeneralStatus $status = GeneralStatus::ACTIVE, array $extra = []): User
    {
        return User::query()->create(array_merge([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'user_type' => $type,
            'status' => $status,
        ], $extra));
    }

    private function createEmployee(User $user, Company $company, array $overrides = []): Employee
    {
        return Employee::query()->create(array_merge([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'employment_type' => EmploymentType::FULL_TIME->value,
            'status' => GeneralStatus::ACTIVE,
        ], $overrides));
    }

    /**
     * @param  list<int>  $companyIds
     * @return array{l1: Department, l2: Department, l3: Department}
     */
    private function createDepartmentChain(array $companyIds, ?int $l1ManagerId = null): array
    {
        $previous = auth()->user();
        $this->actingAs($this->createSuperAdmin());

        $l1 = Department::query()->create([
            'name' => 'L1 '.uniqid(),
            'parent_id' => null,
            'manager_id' => $l1ManagerId,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $l2 = Department::query()->create([
            'name' => 'L2 '.uniqid(),
            'parent_id' => $l1->id,
            'is_global' => true,
            'status' => GeneralStatus::ACTIVE,
        ]);

        $l3 = Department::query()->create([
            'name' => 'L3 '.uniqid(),
            'parent_id' => $l2->id,
            'is_global' => count($companyIds) > 1,
            'company_id' => count($companyIds) > 1 ? null : ($companyIds[0] ?? null),
            'status' => GeneralStatus::ACTIVE,
        ]);

        if ($companyIds !== []) {
            $l3->companies()->sync($companyIds);
        }

        if ($previous) {
            $this->actingAs($previous);
        } else {
            auth()->logout();
        }

        return ['l1' => $l1, 'l2' => $l2, 'l3' => $l3];
    }

    public function test_can_access_page_parity_across_roles_and_states(): void
    {
        $company = $this->createCompany('Page Access Co');
        $iqamaPerm = RenewalDocumentRegistry::permissionFor(RenewalDocumentRegistry::TYPE_IQAMA);
        Permission::firstOrCreate(['name' => $iqamaPerm, 'guard_name' => 'web']);

        $superAdmin = $this->createSuperAdmin();
        $inactiveSuper = $this->createUser('Inactive Super', 'inactive-super@test.local', UserType::SUPER_ADMIN, GeneralStatus::INACTIVE);

        $ownerUser = $this->createUser('Owner', 'page-owner@test.local', UserType::OWNER);
        Owner::query()->create(['company_id' => $company->id, 'user_id' => $ownerUser->id, 'name' => 'Owner', 'status' => GeneralStatus::ACTIVE]);

        $chain = $this->createDepartmentChain([$company->id]);
        $supUser = $this->createUser('L3 Sup', 'page-sup@test.local');
        $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $treasuryUser = $this->createUser('Treasury', 'page-tr@test.local');
        $treasuryUser->givePermissionTo('update_treasury_transaction');

        $v1MgrUser = $this->createUser('V1 Mgr', 'page-v1mgr@test.local');
        $v1MgrEmp = $this->createEmployee($v1MgrUser, $company);
        $this->createDepartmentChain([$company->id], $v1MgrEmp->id);

        $plainUser = $this->createUser('Plain Staff', 'page-plain@test.local');
        $this->createEmployee($plainUser, $company);

        $v1AssigneeUser = $this->createUser('V1 Assignee', 'page-v1ass@test.local');
        $v1AssigneeEmp = $this->createEmployee($v1AssigneeUser, $company);
        UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:page-v1-assigned',
            'company_id' => $company->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V1 Assigned',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            'responsible_employee_id' => $v1AssigneeEmp->id,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => null,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
            ],
        ]);

        $this->assertTrue(DocumentRenewalAccessService::canAccessPage($superAdmin));
        $this->assertFalse(DocumentRenewalAccessService::canAccessPage($inactiveSuper));
        $this->assertTrue(DocumentRenewalAccessService::canAccessPage($ownerUser));
        $this->assertTrue(DocumentRenewalAccessService::canAccessPage($supUser));
        $this->assertTrue(DocumentRenewalAccessService::canAccessPage($treasuryUser));
        $this->assertTrue(DocumentRenewalAccessService::canAccessPage($v1MgrUser));
        $this->assertTrue(DocumentRenewalAccessService::canAccessPage($v1AssigneeUser));
        $this->assertFalse(DocumentRenewalAccessService::canAccessPage($plainUser));
    }

    public function test_visibility_and_available_scope_parity_across_v1_null_and_v2(): void
    {
        $companyA = $this->createCompany('Vis Co A');
        $companyB = $this->createCompany('Vis Co B');
        $iqamaPerm = RenewalDocumentRegistry::permissionFor(RenewalDocumentRegistry::TYPE_IQAMA);
        Permission::firstOrCreate(['name' => $iqamaPerm, 'guard_name' => 'web']);

        // V2 manager (Layer 1) managing chain covering companyA
        $v2MgrUser = $this->createUser('V2 Manager', 'vis-v2mgr@test.local');
        $v2MgrEmp = $this->createEmployee($v2MgrUser, $companyA);
        $chainA = $this->createDepartmentChain([$companyA->id], $v2MgrEmp->id);

        // V2 Layer 3 supervisor on companyA
        $supUser = $this->createUser('L3 Sup', 'vis-sup@test.local');
        $supEmp = $this->createEmployee($supUser, $companyA, ['department_id' => $chainA['l3']->id]);

        // Former V2 assignee who lost eligibility (moved out of L3 department)
        $lostEligUser = $this->createUser('Lost Elig', 'vis-lost@test.local');
        $lostEligEmp = $this->createEmployee($lostEligUser, $companyA);

        // V1 manager with iqama permission covering companyA
        $v1MgrUser = $this->createUser('V1 Manager', 'vis-v1mgr@test.local');
        $v1MgrUser->givePermissionTo($iqamaPerm);
        $v1MgrEmp = $this->createEmployee($v1MgrUser, $companyA);
        $this->createDepartmentChain([$companyA->id], $v1MgrEmp->id);

        // Requests:
        $v1NullAvail = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:vis-v1-null-avail',
            'company_id' => $companyA->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V1 Null Avail',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => null,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
            ],
        ]);

        $v2AvailA = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:vis-v2-avail-a',
            'company_id' => $companyA->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V2 Avail A',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
            ],
        ]);

        $v2PendingMgr = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:vis-v2-pending-mgr',
            'company_id' => $companyA->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V2 Pending Mgr',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            'responsible_employee_id' => $supEmp->id,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
                'assignee_department_id' => $chainA['l3']->id,
                'manager_root_department_id' => $chainA['l1']->id,
                'submitted_by_user_id' => $supUser->id,
            ],
        ]);

        $v2CompletedByMgr = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:vis-v2-done-mgr',
            'company_id' => $companyA->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V2 Done Mgr',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
            'responsible_employee_id' => $supEmp->id,
            'resolved_by_user_id' => $v2MgrUser->id,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
                'assignee_department_id' => $chainA['l3']->id,
                'manager_root_department_id' => $chainA['l1']->id,
                'submitted_by_user_id' => $supUser->id,
            ],
        ]);

        $v2LostAssigneeReq = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:vis-v2-lost',
            'company_id' => $companyA->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V2 Lost Assignee',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            'responsible_employee_id' => $lostEligEmp->id,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
            ],
        ]);

        $v2OtherCo = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:vis-v2-other-co',
            'company_id' => $companyB->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V2 Other Co',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
            ],
        ]);

        // V2 Manager sees PENDING_MANAGER and COMPLETED-by-self, not other company or available
        $v2MgrVisibleIds = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $v2MgrUser
        )->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$v2PendingMgr->id, $v2CompletedByMgr->id], $v2MgrVisibleIds);
        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($v2MgrUser, $v2PendingMgr));
        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($v2MgrUser, $v2CompletedByMgr));
        $this->assertFalse(DocumentRenewalAccessService::canViewRequest($v2MgrUser, $v2AvailA));

        // V2 lost-eligibility assignee does NOT see their V2 request
        $lostVisibleIds = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $lostEligUser
        )->pluck('id')->all();
        $this->assertSame([], $lostVisibleIds);
        $this->assertFalse(DocumentRenewalAccessService::canViewRequest($lostEligUser, $v2LostAssigneeReq));

        // scopeAvailableForClaimQuery: L3 supervisor sees v2AvailA; V1 manager sees v1NullAvail
        $supClaimIds = DocumentRenewalAccessService::scopeAvailableForClaimQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $supUser
        )->pluck('id')->all();
        $this->assertSame([$v2AvailA->id], $supClaimIds);
        $this->assertTrue(DocumentRenewalAccessService::canClaim($supUser, $v2AvailA));
        $this->assertFalse(DocumentRenewalAccessService::canClaim($supUser, $v2OtherCo));

        $v1MgrClaimIds = DocumentRenewalAccessService::scopeAvailableForClaimQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $v1MgrUser
        )->pluck('id')->all();
        $this->assertSame([$v1NullAvail->id], $v1MgrClaimIds);
        $this->assertTrue(DocumentRenewalAccessService::canClaim($v1MgrUser, $v1NullAvail));
    }

    /**
     * Characterizes pre-existing baseline differences between Row Access and SQL Scope
     * so 1D refactor preserves them verbatim without silent behavioral changes.
     */
    public function test_characterizes_preexisting_row_vs_sql_differences_without_altering_behavior(): void
    {
        $company = $this->createCompany('Diff Baseline Co');
        $branchA = Branch::query()->create(['company_id' => $company->id, 'name' => 'Branch A', 'status' => GeneralStatus::ACTIVE]);
        $branchB = Branch::query()->create(['company_id' => $company->id, 'name' => 'Branch B', 'status' => GeneralStatus::ACTIVE]);

        // 1. Non-owner treasury reviewer viewing a COMPLETED V1 request:
        //    canViewRequest() allows it, while scopeVisibleRequestsQuery() restricts V1 treasury branch to PENDING_TREASURY.
        $treasuryUser = $this->createUser('NonOwner Treasury', 'diff-tr@test.local', UserType::SAUDI_EMPLOYEE, GeneralStatus::ACTIVE, ['branch_id' => $branchA->id]);
        $treasuryUser->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($treasuryUser, $company, ['branch_id' => $branchA->id]);

        $v1Completed = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:diff-v1-completed',
            'company_id' => $company->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V1 Completed',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
                'branch_id' => $branchA->id,
            ],
        ]);

        $this->assertTrue(DocumentRenewalAccessService::canViewRequest($treasuryUser, $v1Completed));
        $treasuryVisibleIds = DocumentRenewalAccessService::scopeVisibleRequestsQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $treasuryUser
        )->pluck('id')->all();
        $this->assertNotContains($v1Completed->id, $treasuryVisibleIds);

        // 2. Branch-restricted treasury user with Layer 3 supervision on the company (all-branches access for that company):
        //    canViewV1Request passes $companyId to userRestrictedBranchId($user, $companyId) -> null (allowed),
        //    while scopeVisibleRequestsQuery calls userRestrictedBranchId($user) without $companyId -> branchA (restricted for V1/V2 non-managed treasury).
        $v1OtherBranch = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:diff-v1-branch-b',
            'company_id' => $company->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V1 Branch B',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
                'branch_id' => $branchB->id,
            ],
        ]);
        $this->assertFalse(DocumentRenewalAccessService::canViewRequest($treasuryUser, $v1OtherBranch));
        $this->assertNotContains($v1OtherBranch->id, $treasuryVisibleIds);

        // 3. Available V2 request with invalid document_type:
        //    canClaim() returns false, while scopeAvailableForClaimQuery() still returns it for V2 responsible users.
        $chain = $this->createDepartmentChain([$company->id]);
        $supUser = $this->createUser('Diff Sup', 'diff-sup@test.local');
        $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $v2InvalidType = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:diff-v2-invalid-type',
            'company_id' => $company->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V2 Invalid Doc Type',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => 'invalid_nonexistent_type',
            ],
        ]);

        $this->assertFalse(DocumentRenewalAccessService::canClaim($supUser, $v2InvalidType));
        $supClaimIds = DocumentRenewalAccessService::scopeAvailableForClaimQuery(
            UnifiedDeficiencyTask::query()->documentRenewals(),
            $supUser
        )->pluck('id')->all();
        $this->assertContains($v2InvalidType->id, $supClaimIds);
    }
}
