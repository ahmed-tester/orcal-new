<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\GeneralStatus;
use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Owner;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentRenewalClaimantParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RenewalDocumentRegistry::syncPermissionDefinitions();
    }

    private function createSuperAdmin(): User
    {
        return User::query()->firstOrCreate(
            ['email' => 'super-1b-parity@test.local'],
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

    private function createUser(string $name, string $email, UserType $type = UserType::SAUDI_EMPLOYEE, GeneralStatus $status = GeneralStatus::ACTIVE): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'user_type' => $type,
            'status' => $status,
        ]);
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
        $previousUser = auth()->user();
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

        if ($previousUser) {
            $this->actingAs($previousUser);
        } else {
            auth()->logout();
        }

        return ['l1' => $l1, 'l2' => $l2, 'l3' => $l3];
    }

    public function test_v2_three_reads_match_on_owners_and_layer3_supervisors_with_overlap_dedup(): void
    {
        $company = $this->createCompany('Parity Co');
        $otherCompany = $this->createCompany('Other Co');
        $chain = $this->createDepartmentChain([$company->id]);

        // 1. Active owner with Saudi employee
        $ownerUser = $this->createUser('Active Owner', 'owner1@test.local', UserType::OWNER);
        $ownerEmp = $this->createEmployee($ownerUser, $company);
        Owner::query()->create([
            'company_id' => $company->id,
            'user_id' => $ownerUser->id,
            'name' => 'Active Owner',
            'status' => GeneralStatus::ACTIVE,
        ]);

        // 2. Active Layer 3 supervisor (Saudi employee)
        $supUser = $this->createUser('L3 Sup', 'sup1@test.local', UserType::SAUDI_EMPLOYEE);
        $supEmp = $this->createEmployee($supUser, $otherCompany, ['department_id' => $chain['l3']->id]);

        // 3. Dual-role user (both active owner AND Layer 3 supervisor) - must be deduplicated
        $dualUser = $this->createUser('Dual Role', 'dual@test.local', UserType::OWNER);
        $dualEmp = $this->createEmployee($dualUser, $company, ['department_id' => $chain['l3']->id]);
        Owner::query()->create([
            'company_id' => $company->id,
            'user_id' => $dualUser->id,
            'name' => 'Dual Role',
            'status' => GeneralStatus::ACTIVE,
        ]);

        // 4. Generic UserType::EMPLOYEE with Saudi nationality detail in Layer 3 - eligible
        $genericSaudiUser = $this->createUser('Generic Saudi', 'gen-saudi@test.local', UserType::EMPLOYEE);
        $genericSaudiEmp = $this->createEmployee($genericSaudiUser, $company, ['department_id' => $chain['l3']->id]);
        EmployeeDetail::query()->create([
            'employee_id' => $genericSaudiEmp->id,
            'nationality' => 'سعودي',
        ]);

        // 5. Generic UserType::EMPLOYEE with non-Saudi nationality detail in Layer 3 - excluded
        $genericForeignUser = $this->createUser('Generic Foreign', 'gen-foreign@test.local', UserType::EMPLOYEE);
        $genericForeignEmp = $this->createEmployee($genericForeignUser, $company, ['department_id' => $chain['l3']->id]);
        EmployeeDetail::query()->create([
            'employee_id' => $genericForeignEmp->id,
            'nationality' => 'مصري',
        ]);

        // 6. Active owner without employee profile - excluded
        $ownerNoEmp = $this->createUser('Owner No Emp', 'owner-noemp@test.local', UserType::OWNER);
        Owner::query()->create([
            'company_id' => $company->id,
            'user_id' => $ownerNoEmp->id,
            'name' => 'Owner No Emp',
            'status' => GeneralStatus::ACTIVE,
        ]);

        // 7. Inactive owner with Saudi employee - excluded
        $inactiveOwnerUser = $this->createUser('Inactive Owner', 'inactive-owner@test.local', UserType::OWNER);
        $this->createEmployee($inactiveOwnerUser, $company);
        Owner::query()->create([
            'company_id' => $company->id,
            'user_id' => $inactiveOwnerUser->id,
            'name' => 'Inactive Owner',
            'status' => GeneralStatus::INACTIVE,
        ]);

        // 8. Temporary employee in Layer 3 - excluded
        $tempUser = $this->createUser('Temp Sup', 'temp-sup@test.local', UserType::SAUDI_EMPLOYEE);
        $this->createEmployee($tempUser, $company, [
            'department_id' => $chain['l3']->id,
            'employment_type' => EmploymentType::TEMPORARY->value,
        ]);

        $expectedSet = [$ownerEmp->id, $supEmp->id, $dualEmp->id, $genericSaudiEmp->id];
        sort($expectedSet);

        $normal = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, currentRead: false)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $current = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, currentRead: true)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $batchResolver = DocumentRenewalAccessService::buildEligibleClaimantsResolver();
        $batch = $batchResolver($company->id, '')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $normalSorted = $normal;
        $currentSorted = $current;
        $batchSorted = $batch;
        sort($normalSorted);
        sort($currentSorted);
        sort($batchSorted);

        $this->assertSame($expectedSet, $normalSorted);
        $this->assertSame($expectedSet, $currentSorted);
        $this->assertSame($expectedSet, $batchSorted);

        // Normal and current reads return results ordered by employee id ascending
        $this->assertSame($expectedSet, $normal);
        $this->assertSame($expectedSet, $current);

        // Invalid company id returns empty across all three reads
        $this->assertCount(0, DocumentRenewalAccessService::eligibleClaimantsForCompany(0, false));
        $this->assertCount(0, DocumentRenewalAccessService::eligibleClaimantsForCompany(0, true));
        $this->assertCount(0, $batchResolver(0, ''));
    }

    public function test_v2_three_reads_characterize_multiple_employee_records_for_same_user(): void
    {
        $company = $this->createCompany('Multi Emp Co');
        $chain = $this->createDepartmentChain([$company->id]);

        // Owner user with TWO active Saudi employee records
        $multiOwnerUser = $this->createUser('Multi Owner', 'multi-owner@test.local', UserType::OWNER);
        $ownerEmp1 = $this->createEmployee($multiOwnerUser, $company);
        $ownerEmp2 = $this->createEmployee($multiOwnerUser, $company);
        Owner::query()->create([
            'company_id' => $company->id,
            'user_id' => $multiOwnerUser->id,
            'name' => 'Multi Owner',
            'status' => GeneralStatus::ACTIVE,
        ]);

        // Layer 3 supervisor user with TWO active Saudi employee records in the same Layer 3 department
        $multiSupUser = $this->createUser('Multi Sup', 'multi-sup@test.local', UserType::SAUDI_EMPLOYEE);
        $supEmp1 = $this->createEmployee($multiSupUser, $company, ['department_id' => $chain['l3']->id]);
        $supEmp2 = $this->createEmployee($multiSupUser, $company, ['department_id' => $chain['l3']->id]);

        $normalIds = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, currentRead: false)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $currentIds = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, currentRead: true)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $batchIds = DocumentRenewalAccessService::buildEligibleClaimantsResolver()($company->id, '')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Characterize exact baseline behavior without silent unification:
        // - normal read deduplicates by employee_id
        $this->assertSame([$ownerEmp1->id, $ownerEmp2->id, $supEmp1->id, $supEmp2->id], $normalIds);
        // - currentRead deduplicates by user_id keeping first employee ordered by id
        $this->assertSame([$ownerEmp1->id, $supEmp1->id], $currentIds);
        // - batch resolver indexes owner by last employee per user_id and dept by first employee per user_id
        $this->assertSame([$ownerEmp2->id, $supEmp1->id], $batchIds);
    }

    public function test_v2_three_reads_reflect_eligibility_changes_and_attach_relations(): void
    {
        $company = $this->createCompany('Eligibility Change Co');
        $chain = $this->createDepartmentChain([$company->id]);

        $ownerUser = $this->createUser('Owner Live', 'owner-live@test.local', UserType::OWNER);
        $ownerEmp = $this->createEmployee($ownerUser, $company);
        Owner::query()->create([
            'company_id' => $company->id,
            'user_id' => $ownerUser->id,
            'name' => 'Owner Live',
            'status' => GeneralStatus::ACTIVE,
        ]);

        $supUser = $this->createUser('Sup Live', 'sup-live@test.local', UserType::SAUDI_EMPLOYEE);
        $supEmp = $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $genericUser = $this->createUser('Generic Live', 'gen-live@test.local', UserType::EMPLOYEE);
        $genericEmp = $this->createEmployee($genericUser, $company, ['department_id' => $chain['l3']->id]);
        $genericDetail = EmployeeDetail::query()->create([
            'employee_id' => $genericEmp->id,
            'nationality' => 'Saudi',
        ]);

        // Initial state: all 3 eligible
        $currentInitial = DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, currentRead: true);
        $this->assertSame([$ownerEmp->id, $supEmp->id, $genericEmp->id], $currentInitial->pluck('id')->all());
        $this->assertTrue($currentInitial->first()->relationLoaded('user'));
        $this->assertTrue($currentInitial->first()->relationLoaded('details'));

        // Change 1: nationality changes to non-Saudi
        $genericDetail->update(['nationality' => 'Egyptian']);
        app(Layer3CompanySupervisionService::class)->invalidateCache();

        $this->assertSame(
            [$ownerEmp->id, $supEmp->id],
            DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, false)->pluck('id')->all()
        );
        $this->assertSame(
            [$ownerEmp->id, $supEmp->id],
            DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, true)->pluck('id')->all()
        );
        $this->assertSame(
            [$ownerEmp->id, $supEmp->id],
            DocumentRenewalAccessService::buildEligibleClaimantsResolver()($company->id, '')->pluck('id')->all()
        );

        // Change 2: Layer 3 department deactivated
        $chain['l3']->update(['status' => GeneralStatus::INACTIVE]);
        app(Layer3CompanySupervisionService::class)->invalidateCache();

        $this->assertSame(
            [$ownerEmp->id],
            DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, false)->pluck('id')->all()
        );
        $this->assertSame(
            [$ownerEmp->id],
            DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, true)->pluck('id')->all()
        );
        $this->assertSame(
            [$ownerEmp->id],
            DocumentRenewalAccessService::buildEligibleClaimantsResolver()($company->id, '')->pluck('id')->all()
        );

        // Change 3: Owner user deactivated
        $ownerUser->update(['status' => GeneralStatus::INACTIVE]);
        app(Layer3CompanySupervisionService::class)->invalidateCache();

        $this->assertCount(0, DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, false));
        $this->assertCount(0, DocumentRenewalAccessService::eligibleClaimantsForCompany($company->id, true));
        $this->assertCount(0, DocumentRenewalAccessService::buildEligibleClaimantsResolver()($company->id, ''));
    }

    public function test_v1_single_and_batch_manager_resolvers_match_and_deduplicate_multi_admin_manager(): void
    {
        $company = $this->createCompany('V1 Managers Co');
        $iqamaPerm = RenewalDocumentRegistry::permissionFor(RenewalDocumentRegistry::TYPE_IQAMA);
        Permission::firstOrCreate(['name' => $iqamaPerm, 'guard_name' => 'web']);

        // Direct permission manager managing TWO Layer 1 administrations covering the same company
        $mgrDirectUser = $this->createUser('Mgr Direct', 'mgr-direct@test.local', UserType::SAUDI_EMPLOYEE);
        $mgrDirectUser->givePermissionTo($iqamaPerm);
        $mgrDirectEmp = $this->createEmployee($mgrDirectUser, $company);
        $this->createDepartmentChain([$company->id], $mgrDirectEmp->id);
        $this->createDepartmentChain([$company->id], $mgrDirectEmp->id);

        // Role-inherited permission manager
        $role = Role::firstOrCreate(['name' => 'renewal_iqama_role', 'guard_name' => 'web']);
        $role->givePermissionTo($iqamaPerm);
        $mgrRoleUser = $this->createUser('Mgr Role', 'mgr-role@test.local', UserType::SAUDI_EMPLOYEE);
        $mgrRoleUser->assignRole($role);
        $mgrRoleEmp = $this->createEmployee($mgrRoleUser, $company);
        $this->createDepartmentChain([$company->id], $mgrRoleEmp->id);

        // Manager without permission - excluded
        $mgrNoPermUser = $this->createUser('Mgr No Perm', 'mgr-noperm@test.local', UserType::SAUDI_EMPLOYEE);
        $mgrNoPermEmp = $this->createEmployee($mgrNoPermUser, $company);
        $this->createDepartmentChain([$company->id], $mgrNoPermEmp->id);

        // Temporary manager with permission - excluded
        $mgrTempUser = $this->createUser('Mgr Temp', 'mgr-temp@test.local', UserType::SAUDI_EMPLOYEE);
        $mgrTempUser->givePermissionTo($iqamaPerm);
        $mgrTempEmp = $this->createEmployee($mgrTempUser, $company, [
            'employment_type' => EmploymentType::TEMPORARY->value,
        ]);
        $this->createDepartmentChain([$company->id], $mgrTempEmp->id);

        $singleIds = DocumentRenewalAccessService::eligibleManagersFor($company->id, RenewalDocumentRegistry::TYPE_IQAMA)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        $batchResolver = DocumentRenewalAccessService::buildEligibleManagersResolver();
        $batchIds = $batchResolver($company->id, RenewalDocumentRegistry::TYPE_IQAMA)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $this->assertSame([$mgrDirectEmp->id, $mgrRoleEmp->id], $singleIds);
        $this->assertSame([$mgrDirectEmp->id, $mgrRoleEmp->id], $batchIds);

        // Invalid type or company returns empty
        $this->assertCount(0, DocumentRenewalAccessService::eligibleManagersFor($company->id, 'invalid_type'));
        $this->assertCount(0, $batchResolver($company->id, 'invalid_type'));
        $this->assertCount(0, $batchResolver(0, RenewalDocumentRegistry::TYPE_IQAMA));
    }

    public function test_can_be_assigned_as_target_and_reassign_target_options_for_v1_and_v2(): void
    {
        $company = $this->createCompany('Reassign Co');
        $otherCompany = $this->createCompany('Other Reassign Co');
        $iqamaPerm = RenewalDocumentRegistry::permissionFor(RenewalDocumentRegistry::TYPE_IQAMA);
        Permission::firstOrCreate(['name' => $iqamaPerm, 'guard_name' => 'web']);

        $ownerUser = $this->createUser('Owner One', 'reassign-owner@test.local', UserType::OWNER);
        $ownerEmp = $this->createEmployee($ownerUser, $company);
        Owner::query()->create([
            'company_id' => $company->id,
            'user_id' => $ownerUser->id,
            'name' => 'Owner One',
            'status' => GeneralStatus::ACTIVE,
        ]);

        $mgr1User = $this->createUser('Manager One', 'reassign-mgr1@test.local', UserType::SAUDI_EMPLOYEE);
        $mgr1User->givePermissionTo($iqamaPerm);
        $mgr1Emp = $this->createEmployee($mgr1User, $company);
        $chain = $this->createDepartmentChain([$company->id], $mgr1Emp->id);

        $supUser = $this->createUser('Supervisor Two', 'reassign-sup2@test.local', UserType::SAUDI_EMPLOYEE);
        $supEmp = $this->createEmployee($supUser, $company, ['department_id' => $chain['l3']->id]);

        $mgr2User = $this->createUser('Manager Two', 'reassign-mgr2@test.local', UserType::SAUDI_EMPLOYEE);
        $mgr2User->givePermissionTo($iqamaPerm);
        $mgr2Emp = $this->createEmployee($mgr2User, $company);
        $this->createDepartmentChain([$company->id], $mgr2Emp->id);

        $outsiderUser = $this->createUser('Outsider', 'reassign-out@test.local', UserType::SAUDI_EMPLOYEE);
        $outsiderEmp = $this->createEmployee($outsiderUser, $otherCompany);

        // V2 request assigned to ownerEmp
        $v2Request = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:v2-reassign-test',
            'company_id' => $company->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V2 Renewal',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            'responsible_employee_id' => $ownerEmp->id,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
            ],
        ]);

        $this->assertTrue(DocumentRenewalAccessService::canBeAssignedAsTarget($supEmp, $v2Request));
        $this->assertFalse(DocumentRenewalAccessService::canBeAssignedAsTarget($outsiderEmp, $v2Request));
        $this->assertSame(
            [$supEmp->id => 'Supervisor Two'],
            DocumentRenewalAccessService::reassignTargetOptions($v2Request)
        );

        // V1 request assigned to mgr1Emp
        $v1Request = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'doc-renewal:v1-reassign-test',
            'company_id' => $company->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'V1 Renewal',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            'responsible_employee_id' => $mgr1Emp->id,
            'metadata' => [
                'is_document_renewal' => true,
                'workflow_version' => UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1,
                'document_type' => RenewalDocumentRegistry::TYPE_IQAMA,
            ],
        ]);

        $this->assertTrue(DocumentRenewalAccessService::canBeAssignedAsTarget($mgr2Emp, $v1Request));
        $this->assertFalse(DocumentRenewalAccessService::canBeAssignedAsTarget($outsiderEmp, $v1Request));
        $this->assertSame(
            [$mgr2Emp->id => 'Manager Two'],
            DocumentRenewalAccessService::reassignTargetOptions($v1Request)
        );

        // Non-renewal task returns false / empty
        $nonRenewal = UnifiedDeficiencyTask::query()->create([
            'task_key' => 'regular:task-1',
            'company_id' => $company->id,
            'deficiency_type' => 'manual',
            'title' => 'Regular Task',
            'status' => TaskStatus::PENDING->value,
            'metadata' => [],
        ]);

        $this->assertFalse(DocumentRenewalAccessService::canBeAssignedAsTarget($ownerEmp, $nonRenewal));
        $this->assertSame([], DocumentRenewalAccessService::reassignTargetOptions($nonRenewal));
    }
}
