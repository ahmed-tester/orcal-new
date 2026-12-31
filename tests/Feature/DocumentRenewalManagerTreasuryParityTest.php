<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialCashDirection;
use App\Enums\GeneralStatus;
use App\Enums\UserType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DocumentRenewalManagerTreasuryParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RenewalDocumentRegistry::syncPermissionDefinitions();
        Permission::firstOrCreate(['name' => 'update_treasury_transaction', 'guard_name' => 'web']);
    }

    private function createSuperAdmin(string $email = 'super-1c@test.local'): User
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

    public function test_resolve_v2_manager_route_and_can_approve_manager_parity_across_normal_and_current_read(): void
    {
        $company = $this->createCompany('Route Co');
        $otherCompany = $this->createCompany('Other Route Co');

        // Layer 1 manager WITHOUT any of the 9 legacy renewal permissions
        $managerUser = $this->createUser('L1 Manager', 'l1-mgr@test.local');
        $managerEmp = $this->createEmployee($managerUser, $company);

        $chain = $this->createDepartmentChain([$company->id], $managerEmp->id);

        $assigneeUser = $this->createUser('L3 Assignee', 'l3-assignee@test.local');
        $assigneeEmp = $this->createEmployee($assigneeUser, $company, ['department_id' => $chain['l3']->id]);

        $superAdmin = $this->createSuperAdmin();

        $request = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:1c-route-ok',
            'company_id' => $company->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V2 Route Renewal',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
            'responsible_employee_id' => $assigneeEmp->id,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
                'assignee_department_id' => $chain['l3']->id,
                'manager_root_department_id' => $chain['l1']->id,
                'submitted_by_user_id' => $assigneeUser->id,
            ],
        ]);

        foreach ([false, true] as $currentRead) {
            $route = DocumentRenewalAccessService::resolveV2ManagerRoute($request, currentRead: $currentRead);
            $this->assertTrue($route['ok']);
            $this->assertNull($route['error']);
            $this->assertSame($chain['l3']->id, (int) $route['assignee_department']->id);
            $this->assertSame($chain['l1']->id, (int) $route['root_department']->id);
            $this->assertSame($managerEmp->id, (int) $route['manager_employee']->id);
            $this->assertSame($managerUser->id, (int) $route['manager_user']->id);
            $this->assertSame([$chain['l3']->id, $chain['l2']->id, $chain['l1']->id], $route['path_ids']);
            $this->assertTrue($route['manager_employee']->relationLoaded('user'));
            $this->assertTrue($route['manager_employee']->relationLoaded('details'));

            $this->assertTrue(DocumentRenewalAccessService::canApproveManager($managerUser, $request, currentRead: $currentRead));
            // Super admin cannot bypass V2 manager approval
            $this->assertFalse(DocumentRenewalAccessService::canApproveManager($superAdmin, $request, currentRead: $currentRead));
            $this->assertFalse(DocumentRenewalAccessService::canApproveManager($assigneeUser, $request, currentRead: $currentRead));
        }

        // Recorded assignee department changed -> error code parity
        $request->update(['metadata' => array_merge($request->metadata, ['assignee_department_id' => $chain['l2']->id])]);
        $this->assertSame('assignee_department_changed', DocumentRenewalAccessService::resolveV2ManagerRoute($request, false)['error']);
        $this->assertSame('assignee_department_changed', DocumentRenewalAccessService::resolveV2ManagerRoute($request, true)['error']);

        // Recorded root changed -> manager_route_changed
        $request->update(['metadata' => array_merge($request->metadata, [
            'assignee_department_id' => $chain['l3']->id,
            'manager_root_department_id' => 999999,
        ])]);
        $this->assertSame('manager_route_changed', DocumentRenewalAccessService::resolveV2ManagerRoute($request, false)['error']);
        $this->assertSame('manager_route_changed', DocumentRenewalAccessService::resolveV2ManagerRoute($request, true)['error']);

        // Self-approval blocked when submitted_by_user_id === managerUser->id
        $request->update(['metadata' => array_merge($request->metadata, [
            'manager_root_department_id' => $chain['l1']->id,
            'submitted_by_user_id' => $managerUser->id,
        ])]);
        $this->assertSame('manager_is_assignee_self_approval', DocumentRenewalAccessService::resolveV2ManagerRoute($request, false)['error']);
        $this->assertSame('manager_is_assignee_self_approval', DocumentRenewalAccessService::resolveV2ManagerRoute($request, true)['error']);

        // Company not covered by department chain
        $request->update([
            'company_id' => $otherCompany->id,
            'metadata' => array_merge($request->metadata, ['submitted_by_user_id' => $assigneeUser->id]),
        ]);
        $this->assertSame('department_does_not_cover_company', DocumentRenewalAccessService::resolveV2ManagerRoute($request, false)['error']);
        $this->assertSame('department_does_not_cover_company', DocumentRenewalAccessService::resolveV2ManagerRoute($request, true)['error']);
    }

    public function test_v2_managed_department_company_map_for_manager(): void
    {
        $companyA = $this->createCompany('Map Co A');
        $companyB = $this->createCompany('Map Co B');

        $managerUser = $this->createUser('Map Manager', 'map-mgr@test.local');
        $managerEmp = $this->createEmployee($managerUser, $companyA);

        $chainActive = $this->createDepartmentChain([$companyA->id, $companyB->id], $managerEmp->id);
        $chainInactive = $this->createDepartmentChain([$companyA->id], $managerEmp->id);
        $chainInactive['l3']->update(['status' => GeneralStatus::INACTIVE]);

        $map = DocumentRenewalAccessService::v2ManagedDepartmentCompanyMapForManager($managerEmp);

        $this->assertArrayHasKey($chainActive['l3']->id, $map);
        $this->assertArrayNotHasKey($chainInactive['l3']->id, $map);
        $this->assertSame($chainActive['l1']->id, $map[$chainActive['l3']->id]['root_id']);
        $this->assertEqualsCanonicalizing([$companyA->id, $companyB->id], $map[$chainActive['l3']->id]['company_ids']);
    }

    public function test_treasury_approval_eligibility_and_linkable_transactions_parity(): void
    {
        $company = $this->createCompany('Treasury Co');
        $otherCompany = $this->createCompany('Other Treasury Co');
        $branchA = Branch::query()->create(['company_id' => $company->id, 'name' => 'Branch A', 'status' => GeneralStatus::ACTIVE]);
        $branchB = Branch::query()->create(['company_id' => $company->id, 'name' => 'Branch B', 'status' => GeneralStatus::ACTIVE]);

        $assigneeUser = $this->createUser('Assignee', 'tr-assignee@test.local', UserType::OWNER);
        $assigneeEmp = $this->createEmployee($assigneeUser, $company, ['branch_id' => $branchA->id]);
        Owner::query()->create([
            'company_id' => $company->id,
            'user_id' => $assigneeUser->id,
            'name' => 'Assignee',
            'status' => GeneralStatus::ACTIVE,
        ]);

        // Treasury reviewer restricted to Branch A (non-Layer3 staff)
        $treasuryBranchA = $this->createUser('Treasury A', 'tr-a@test.local', UserType::SAUDI_EMPLOYEE, GeneralStatus::ACTIVE, ['branch_id' => $branchA->id]);
        $treasuryBranchA->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($treasuryBranchA, $company, ['branch_id' => $branchA->id]);

        // Treasury reviewer restricted to Branch B (non-Layer3 staff)
        $treasuryBranchB = $this->createUser('Treasury B', 'tr-b@test.local', UserType::SAUDI_EMPLOYEE, GeneralStatus::ACTIVE, ['branch_id' => $branchB->id]);
        $treasuryBranchB->givePermissionTo('update_treasury_transaction');
        $this->createEmployee($treasuryBranchB, $company, ['branch_id' => $branchB->id]);

        $request = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:1c-treasury',
            'company_id' => $company->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'Treasury Check',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
            'responsible_employee_id' => $assigneeEmp->id,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
                'branch_id' => $branchA->id,
                'submitted_by_user_id' => $assigneeUser->id,
            ],
        ]);

        // Self-approval blocked even if assignee had treasury permission
        $assigneeUser->givePermissionTo('update_treasury_transaction');
        $this->assertFalse(DocumentRenewalAccessService::canApproveTreasury($assigneeUser, $request));

        // Branch A reviewer can approve; Branch B reviewer cannot
        $this->assertTrue(DocumentRenewalAccessService::canApproveTreasury($treasuryBranchA, $request));
        $this->assertFalse(DocumentRenewalAccessService::canApproveTreasury($treasuryBranchB, $request));

        // eligibleTreasuryReviewers respects excludeUserId and branchId
        $reviewers = DocumentRenewalAccessService::eligibleTreasuryReviewers($company->id, excludeUserId: $assigneeUser->id, branchId: $branchA->id)
            ->pluck('id')->all();
        $this->assertContains($treasuryBranchA->id, $reviewers);
        $this->assertNotContains($treasuryBranchB->id, $reviewers);
        $this->assertNotContains($assigneeUser->id, $reviewers);

        // linkableTreasuryTransactionOptions: outgoing, matching amount, same company only
        FinancialTreasuryService::post(
            companyId: (int) $company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 5000.00,
            description: 'Initial balance',
        );
        FinancialTreasuryService::post(
            companyId: (int) $otherCompany->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 5000.00,
            description: 'Other initial balance',
        );
        $txMatch = FinancialTreasuryService::post(
            companyId: (int) $company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 500.00,
            description: 'Matching outgoing',
        );
        FinancialTreasuryService::post(
            companyId: (int) $company->id,
            direction: FinancialCashDirection::INCOMING,
            amount: 500.00,
            description: 'Incoming ignored',
        );
        FinancialTreasuryService::post(
            companyId: (int) $otherCompany->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 500.00,
            description: 'Other company ignored',
        );

        $options = DocumentRenewalAccessService::linkableTreasuryTransactionOptions($assigneeUser, $request, 500.00);
        $this->assertSame([$txMatch->id], array_keys($options));
    }
}
