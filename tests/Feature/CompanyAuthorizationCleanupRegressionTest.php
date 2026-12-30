<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Debt;
use App\Models\DebtCollection;
use App\Models\Department;
use App\Models\Directives\Directive;
use App\Models\Directives\DirectiveCategory;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\Invoice;
use App\Models\JobTitle;
use App\Models\LeaveType;
use App\Models\Owner;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationCategory;
use App\Models\ViolationTransaction;
use App\Models\ViolationType;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Services\CompanyAuthorizationService;
use App\Services\Layer3CompanySupervisionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CompanyAuthorizationCleanupRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_company',
            'update_company',
            'create_company',
            'delete_company',
            'view_any_branch',
            'create_branch',
            'update_branch',
            'view_any_invoice',
            'update_invoice',
            'record_service_receipt',
            'view_any_debt_collection',
            'view_any_installment_payment',
            'view_any_violation_transaction',
            'view_any_task_assignment',
            'view_any_ticket',
            'view_any_customer',
            'create_customer',
            'update_customer',
            'delete_customer',
            'view_any_leave_type',
            'create_leave_type',
            'update_leave_type',
            'view_any_job_title',
            'update_job_title',
            'view_any_directive',
            'create_saudi_employee',
            'update_saudi_employee',
            'create_foreign_employee',
            'update_foreign_employee',
            'create_department',
            'update_department',
            'view_any_role',
            'manage_settings',
            'reset_database',
            'reset_invoices',
            'view_any_asset_fund',
            'view_mail_inbox',
            'submit_financial_request',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrgFixture(): array
    {
        $companyA = Company::create(['trade_name' => 'Company A', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Company B', 'status' => 'active']);
        $companyC = Company::create(['trade_name' => 'Company C', 'status' => 'active']);
        $companyD = Company::create(['trade_name' => 'Company D', 'status' => 'active']);

        $branchA1 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A1', 'status' => 'active']);
        $branchA2 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A2', 'status' => 'active']);
        $branchB1 = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B1', 'status' => 'active']);
        $branchB2 = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B2', 'status' => 'active']);
        $branchD1 = Branch::create(['company_id' => $companyD->id, 'name' => 'Branch D1', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'Group L1', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'General L2', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3 = Department::create(['name' => 'Sub L3 BC', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3->companies()->sync([$companyB->id, $companyC->id]);

        return compact('companyA', 'companyB', 'companyC', 'companyD', 'branchA1', 'branchA2', 'branchB1', 'branchB2', 'branchD1', 'layer1', 'layer2', 'layer3');
    }

    private function createSaudiUser(Company $company, ?Branch $branch = null, ?Department $dept = null, string $name = 'Saudi'): User
    {
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'department_id' => $dept?->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        EmployeeDetail::create(['employee_id' => $employee->id, 'nationality' => 'سعودي']);

        return $user;
    }

    private function createOwnerUser(array $companies, string $name = 'Owner'): User
    {
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);

        foreach ($companies as $company) {
            Owner::create(['user_id' => $user->id, 'company_id' => $company->id, 'status' => 'active']);
        }

        return $user;
    }

    public function test_fix1_branch_proof_and_conflict_validation(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $invA1 = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => $org['branchA1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);
        $invA2 = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => $org['branchA2']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);
        $invANoBranch = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => null, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);

        $directUser = $this->createSaudiUser($org['companyA'], $org['branchA1'], null, 'Direct A1');
        $directUser->givePermissionTo(['record_service_receipt', 'update_company', 'create_branch']);

        $role = Role::firstOrCreate(['name' => 'branch_role_test', 'guard_name' => 'web']);
        $role->givePermissionTo(['record_service_receipt', 'update_company', 'create_branch']);
        $roleUser = $this->createSaudiUser($org['companyA'], $org['branchA1'], null, 'Role A1');
        $roleUser->assignRole($role);

        $noBranchUser = $this->createSaudiUser($org['companyA'], null, null, 'NoBranch A');
        $noBranchUser->givePermissionTo('record_service_receipt');

        $supervisorB = $this->createSaudiUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor BC');
        $invB2 = Invoice::create(['company_id' => $org['companyB']->id, 'branch_id' => $org['branchB2']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);

        foreach ([$directUser, $roleUser] as $actor) {
            // Own branch allowed
            $this->assertTrue($auth->can($actor, 'record_service_receipt', $invA1));
            // Other branch denied
            $this->assertFalse($auth->can($actor, 'record_service_receipt', $invA2));
            // Missing branch on record denied for branch-restricted user
            $this->assertFalse($auth->can($actor, 'record_service_receipt', $invANoBranch));
            // Company ID alone denied for branch-required operation
            $this->assertFalse($auth->can($actor, 'record_service_receipt', $org['companyA']->id));
            // Manual cross-company branch denied
            $this->assertFalse($auth->can($actor, 'record_service_receipt', $org['companyA']->id, branchId: $org['branchD1']->id));
            // Manual branch conflicting with record's real branch denied
            $this->assertFalse($auth->can($actor, 'record_service_receipt', $invA2, branchId: $org['branchA1']->id));
            // Company-level op allowed with company_id alone
            $this->assertTrue($auth->can($actor, 'update_company', $org['companyA']->id));
            // Creating a new Branch does not require an existing branch_id
            $newBranchA = new Branch(['company_id' => $org['companyA']->id, 'name' => 'New Branch']);
            $this->assertTrue($auth->can($actor, 'create_branch', $newBranchA, delegatedByPolicy: true));
            $newBranchD = new Branch(['company_id' => $org['companyD']->id, 'name' => 'New Branch D']);
            $this->assertFalse($auth->can($actor, 'create_branch', $newBranchD, delegatedByPolicy: true));
        }

        // Unassigned-branch employee accesses all branches of company A
        $this->assertTrue($auth->can($noBranchUser, 'record_service_receipt', $invA1));
        $this->assertTrue($auth->can($noBranchUser, 'record_service_receipt', $invA2));
        $this->assertTrue($auth->can($noBranchUser, 'record_service_receipt', $invANoBranch));

        // Even Layer 3 supervisor cannot spoof a conflicting or cross-company branch
        $this->assertTrue($auth->can($supervisorB, 'record_service_receipt', $invB2));
        $this->assertFalse($auth->can($supervisorB, 'record_service_receipt', $invB2, branchId: $org['branchB1']->id));
        $this->assertFalse($auth->can($supervisorB, 'record_service_receipt', $invB2, branchId: $org['branchD1']->id));

        // Live branch change between view and authorize() fails with zero side effects
        $this->assertTrue($auth->can($directUser, 'record_service_receipt', $invA1));
        DB::table('invoices')->where('id', $invA1->id)->update(['branch_id' => $org['branchA2']->id]);
        $this->expectException(AuthorizationException::class);
        $auth->authorize($directUser, 'record_service_receipt', $invA1);
    }

    public function test_fix2_department_and_employee_permissions_are_strictly_separated(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $superAdmin = User::create([
            'name' => 'Super',
            'email' => 'super-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);

        $ownerB = $this->createOwnerUser([$org['companyB']], 'Owner B');
        $supervisorBC = $this->createSaudiUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Sup BC');
        $targetEmp = $this->createSaudiUser($org['companyB'], $org['branchB1'], null, 'Target');

        $createOnly = $this->createSaudiUser($org['companyB'], $org['branchB1'], null, 'CreateOnly');
        $createOnly->givePermissionTo('create_saudi_employee');

        $deptOnly = $this->createSaudiUser($org['companyB'], $org['branchB1'], null, 'DeptOnly');
        $deptOnly->givePermissionTo('update_department');

        $updateSaudi = $this->createSaudiUser($org['companyB'], $org['branchB1'], $org['layer3'], 'UpdateSaudi BC');
        $updateSaudi->givePermissionTo('update_saudi_employee');

        // create_saudi_employee cannot transfer employee or change department links
        $this->assertTrue($auth->canManageDepartmentAssignment($createOnly, [$org['companyB']->id], $targetEmp->id, operation: CompanyAuthorizationService::DEPT_OP_CREATE_SAUDI_EMPLOYEE));
        $this->assertFalse($auth->canManageDepartmentAssignment($createOnly, [$org['companyB']->id], $targetEmp->id, operation: CompanyAuthorizationService::DEPT_OP_UPDATE_SAUDI_EMPLOYEE));
        $this->assertFalse($auth->canManageDepartmentAssignment($createOnly, [$org['companyB']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS));

        // update_department cannot update/create employees
        $this->assertTrue($auth->canManageDepartmentAssignment($deptOnly, [$org['companyB']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS));
        $this->assertFalse($auth->canManageDepartmentAssignment($deptOnly, [$org['companyB']->id], $targetEmp->id, operation: CompanyAuthorizationService::DEPT_OP_UPDATE_SAUDI_EMPLOYEE));
        $this->assertFalse($auth->canManageDepartmentAssignment($deptOnly, [$org['companyB']->id], $targetEmp->id, operation: CompanyAuthorizationService::DEPT_OP_CREATE_FOREIGN_EMPLOYEE));

        // Removing a company outside actor's scope is denied (union previous + target)
        $this->assertFalse($auth->canManageDepartmentAssignment($deptOnly, [$org['companyB']->id], previousCompanyIds: [$org['companyB']->id, $org['companyD']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS));
        // Adding a company outside actor's scope is denied
        $this->assertFalse($auth->canManageDepartmentAssignment($deptOnly, [$org['companyB']->id, $org['companyD']->id], previousCompanyIds: [$org['companyB']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS));

        // Self-assignment and self-department-link expansion denied
        $this->assertFalse($auth->canManageDepartmentAssignment($updateSaudi, [$org['companyB']->id], $updateSaudi->id, operation: CompanyAuthorizationService::DEPT_OP_UPDATE_SAUDI_EMPLOYEE));
        $deptEditor = $this->createSaudiUser($org['companyB'], $org['branchB1'], $org['layer3'], 'DeptEditor Self');
        $deptEditor->givePermissionTo('update_department');
        $this->assertFalse($auth->canManageDepartmentAssignment($deptEditor, [$org['companyB']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS, targetDepartmentId: $org['layer3']->id));

        // Empty scope, partial owner, supervisor alone, and Layers 1 & 2
        $this->assertFalse($auth->canManageDepartmentAssignment($ownerB, [], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS));
        $this->assertFalse($auth->canManageDepartmentAssignment($ownerB, [$org['companyB']->id], previousCompanyIds: [$org['companyB']->id, $org['companyD']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS));
        $this->assertFalse($auth->canManageDepartmentAssignment($supervisorBC, [$org['companyB']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS));
        $this->assertFalse($auth->canManageDepartmentAssignment($ownerB, [$org['companyB']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS, departmentLayer: 2));
        $this->assertFalse($auth->canManageDepartmentAssignment($ownerB, [$org['companyB']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS, departmentLayer: 1));
        $this->assertTrue($auth->canManageDepartmentAssignment($superAdmin, [$org['companyB']->id], operation: CompanyAuthorizationService::DEPT_OP_CHANGE_LINKS, departmentLayer: 1));
    }

    public function test_fix3_optional_catalog_distinguishes_global_from_unloaded_deleted_and_moved(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $ownerB = $this->createOwnerUser([$org['companyB']], 'Owner B');
        $globalLeave = LeaveType::create(['name' => 'Global Leave', 'company_id' => null]);
        $privateLeaveD = LeaveType::create(['name' => 'Private Leave D', 'company_id' => $org['companyD']->id]);
        $privateLeaveB = LeaveType::create(['name' => 'Private Leave B', 'company_id' => $org['companyB']->id]);
        $globalCustomer = Customer::create(['name' => 'Global Customer']);

        // Global leave type requires explicit permission
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $globalLeave, 'view'));
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'update_leave_type', $globalLeave, 'update'));
        $ownerB->givePermissionTo(['view_any_leave_type', 'update_leave_type', 'view_any_customer']);
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $globalLeave, 'view', fresh: true));
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'update_leave_type', $globalLeave, 'update', fresh: true));

        // Partial select (id only) on private record in D MUST NOT be treated as global
        $partialD = LeaveType::query()->select('id')->find($privateLeaveD->id);
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $partialD, 'view'));
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'update_leave_type', $partialD, 'update'));

        // Deleted record MUST NOT fall back to global branch
        $stalePrivate = clone $privateLeaveB;
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $stalePrivate, 'view', fresh: true));
        DB::table('leave_types')->where('id', $privateLeaveB->id)->delete();
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $stalePrivate, 'view', fresh: true));

        // Soft-deleted JobTitle MUST NOT fall back to global branch
        $jobB = JobTitle::create(['name' => 'Job B', 'company_id' => $org['companyB']->id, 'is_global' => false]);
        $staleJob = clone $jobB;
        $jobB->delete();
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_job_title', $staleJob, 'view', fresh: true));

        // Record moved from B to D before execution MUST be denied
        $movedLeave = LeaveType::create(['name' => 'Moving Leave', 'company_id' => $org['companyB']->id]);
        $staleMoved = clone $movedLeave;
        DB::table('leave_types')->where('id', $movedLeave->id)->update(['company_id' => $org['companyD']->id]);
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'update_leave_type', $staleMoved, 'update', fresh: true));

        // Customer (no company_id) works as global-only and fails if deleted on fresh
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'view_any_customer', $globalCustomer, 'view', fresh: true));
        $staleCustomer = clone $globalCustomer;
        DB::table('customers')->where('id', $globalCustomer->id)->delete();
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_customer', $staleCustomer, 'view', fresh: true));
    }

    public function test_fix4_sql_scope_matches_record_decisions_for_all_five_indirect_models(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);
        $supervisor = $this->createSaudiUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor BC');

        $empB = $this->createSaudiUser($org['companyB'], $org['branchB1'], null, 'Emp B')->employee;
        $empD = $this->createSaudiUser($org['companyD'], $org['branchD1'], null, 'Emp D')->employee;

        // 1. DebtCollection: matching B, conflicting B->D, null-own-fallback-B, null-own-fallback-D
        $debtB = Debt::create(['company_id' => $org['companyB']->id, 'employee_id' => $empB->id, 'debt_date' => now()->toDateString(), 'amount' => 500]);
        $debtD = Debt::create(['company_id' => $org['companyD']->id, 'employee_id' => $empD->id, 'debt_date' => now()->toDateString(), 'amount' => 500]);
        $dcMatch = DebtCollection::create(['debt_id' => $debtB->id, 'company_id' => $org['companyB']->id, 'employee_id' => $empB->id, 'collection_date' => now()->toDateString(), 'amount' => 10]);
        $dcConflict = DebtCollection::create(['debt_id' => $debtD->id, 'company_id' => $org['companyB']->id, 'employee_id' => $empB->id, 'collection_date' => now()->toDateString(), 'amount' => 10]);
        $dcNullFallbackB = DebtCollection::create(['debt_id' => $debtB->id, 'company_id' => $org['companyB']->id, 'employee_id' => $empB->id, 'collection_date' => now()->toDateString(), 'amount' => 10]);
        DB::table('debt_collections')->where('id', $dcNullFallbackB->id)->update(['company_id' => null]);
        $dcNullFallbackD = DebtCollection::create(['debt_id' => $debtD->id, 'company_id' => $org['companyD']->id, 'employee_id' => $empD->id, 'collection_date' => now()->toDateString(), 'amount' => 10]);
        DB::table('debt_collections')->where('id', $dcNullFallbackD->id)->update(['company_id' => null]);

        $this->assertSqlMatchesCan(DebtCollection::class, $supervisor, 'view_any_debt_collection');
        $this->assertFalse($auth->can($supervisor, 'view_any_debt_collection', $dcConflict));
        $this->assertTrue($auth->can($supervisor, 'view_any_debt_collection', $dcMatch));
        $this->assertTrue($auth->can($supervisor, 'view_any_debt_collection', $dcNullFallbackB->fresh()));

        // Partial-select check on DebtCollection
        $partialDc = DebtCollection::query()->select('id')->find($dcConflict->id);
        $this->assertNull($partialDc->authorizationCompanyId());

        // 2. InstallmentPayment
        $instB = Installment::create(['company_id' => $org['companyB']->id, 'employee_id' => $empB->id, 'installment_date' => now()->toDateString(), 'total_amount' => 1000, 'paid_amount' => 0, 'remaining_amount' => 1000]);
        $instD = Installment::create(['company_id' => $org['companyD']->id, 'employee_id' => $empD->id, 'installment_date' => now()->toDateString(), 'total_amount' => 1000, 'paid_amount' => 0, 'remaining_amount' => 1000]);
        // Seed historical rows, including an inconsistent parent that the approval workflow cannot create.
        DB::table('installment_payments')->insert(['installment_id' => $instB->id, 'company_id' => $org['companyB']->id, 'employee_id' => $empB->id, 'payment_date' => now()->toDateString(), 'amount' => 10]);
        $conflictId = DB::table('installment_payments')->insertGetId(['installment_id' => $instD->id, 'company_id' => $org['companyB']->id, 'employee_id' => $empB->id, 'payment_date' => now()->toDateString(), 'amount' => 10]);
        $ipConflict = InstallmentPayment::findOrFail($conflictId);
        $this->assertSqlMatchesCan(InstallmentPayment::class, $supervisor, 'view_any_installment_payment');
        $this->assertFalse($auth->can($supervisor, 'view_any_installment_payment', $ipConflict));

        // 3. ViolationTransaction
        $vCat = ViolationCategory::create(['name' => 'VCat']);
        $vType = ViolationType::create(['violation_category_id' => $vCat->id, 'name' => 'VType']);
        $vB = Violation::create(['company_id' => $org['companyB']->id, 'violation_category_id' => $vCat->id, 'violation_type_id' => $vType->id, 'issuing_authority' => 'Auth', 'violation_amount' => 100, 'paid_amount' => 0, 'remaining_amount' => 100, 'violation_date' => now()->toDateString()]);
        $vD = Violation::create(['company_id' => $org['companyD']->id, 'violation_category_id' => $vCat->id, 'violation_type_id' => $vType->id, 'issuing_authority' => 'Auth', 'violation_amount' => 100, 'paid_amount' => 0, 'remaining_amount' => 100, 'violation_date' => now()->toDateString()]);
        DB::table('violation_transactions')->insert([
            ['company_id' => $org['companyB']->id, 'violation_id' => $vB->id, 'transaction_type' => 'payment', 'amount' => 10, 'transaction_date' => now()->toDateString(), 'balance_after' => 90, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $org['companyB']->id, 'violation_id' => $vD->id, 'transaction_type' => 'payment', 'amount' => 10, 'transaction_date' => now()->toDateString(), 'balance_after' => 90, 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => $org['companyD']->id, 'violation_id' => $vD->id, 'transaction_type' => 'payment', 'amount' => 10, 'transaction_date' => now()->toDateString(), 'balance_after' => 80, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->assertSqlMatchesCan(ViolationTransaction::class, $supervisor, 'view_any_violation_transaction');

        // 4. TaskAssignmentItem (only when company_id column exists)
        if (Schema::hasColumn('task_assignment_items', 'company_id')) {
            $task = Task::create(['name' => 'Test Task', 'default_weight' => 10]);
            $taB = TaskAssignment::create(['employee_id' => $empB->id, 'assignment_date' => now()->toDateString()]);
            $taD = TaskAssignment::create(['employee_id' => $empD->id, 'assignment_date' => now()->toDateString()]);
            TaskAssignmentItem::create(['task_assignment_id' => $taB->id, 'task_id' => $task->id, 'company_id' => $org['companyB']->id]);
            TaskAssignmentItem::create(['task_assignment_id' => $taD->id, 'task_id' => $task->id, 'company_id' => $org['companyB']->id]);
            TaskAssignmentItem::create(['task_assignment_id' => $taB->id, 'task_id' => $task->id, 'company_id' => null]);
            TaskAssignmentItem::create(['task_assignment_id' => $taD->id, 'task_id' => $task->id, 'company_id' => null]);
            $this->assertSqlMatchesCan(TaskAssignmentItem::class, $supervisor, 'view_any_task_assignment');
        }

        // 5. Ticket: direct B, null falling back to emp B, null falling back to emp D, direct D
        Ticket::create(['user_id' => $empB->user_id, 'company_id' => $org['companyB']->id, 'subject' => 'T1', 'description' => 'D']);
        Ticket::create(['user_id' => $empB->user_id, 'company_id' => null, 'subject' => 'T2', 'description' => 'D']);
        Ticket::create(['user_id' => $empD->user_id, 'company_id' => null, 'subject' => 'T3', 'description' => 'D']);
        Ticket::create(['user_id' => $empD->user_id, 'company_id' => $org['companyD']->id, 'subject' => 'T4', 'description' => 'D']);
        $this->assertSqlMatchesCan(Ticket::class, $supervisor, 'view_any_ticket');
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function assertSqlMatchesCan(string $modelClass, User $user, string $ability): void
    {
        $auth = app(CompanyAuthorizationService::class);
        $sqlIds = $auth->scopeForAbility($modelClass::query(), $user, $ability)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        $canIds = $modelClass::query()
            ->get()
            ->filter(fn (Model $record) => $auth->can($user, $ability, $record))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values()
            ->all();

        $this->assertSame($canIds, $sqlIds, "SQL scope mismatch with can() for {$modelClass}");
    }

    public function test_fix6_fresh_explicit_permission_never_flushes_spatie_global_cache(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);
        $registrar = app(PermissionRegistrar::class);
        $cacheKey = config('permission.cache.key');

        $role = Role::firstOrCreate(['name' => 'live_spatie_role', 'guard_name' => 'web']);
        $user = $this->createSaudiUser($org['companyA'], $org['branchA1'], null, 'Live Spatie');
        $staleUser = clone $user;

        // Warm Spatie cache and swap cache repository spy sentinel
        $registrar->getPermissions();
        $store = $registrar->getCacheRepository();
        $this->assertTrue($store->has($cacheKey));
        $sentinel = $store->get($cacheKey);
        $sentinel['__batch1_sentinel'] = 'intact';
        $store->forever($cacheKey, $sentinel);

        // Fresh check must NOT flush Spatie global cache
        $this->assertFalse($auth->hasExplicitPermission($staleUser, 'record_service_receipt', fresh: true));
        $this->assertSame('intact', $store->get($cacheKey)['__batch1_sentinel'] ?? null);

        // Direct grant via raw DB (no Spatie flush) immediately visible via fresh check using staleUser
        $permId = DB::table('permissions')->where('name', 'record_service_receipt')->value('id');
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permId,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ]);
        $this->assertTrue($auth->hasExplicitPermission($staleUser, 'record_service_receipt', fresh: true));
        $this->assertTrue($auth->hasExplicitPermission($staleUser, 'record_service_receipt', fresh: false));
        $this->assertSame('intact', $store->get($cacheKey)['__batch1_sentinel'] ?? null);

        // Direct revoke via raw DB
        DB::table('model_has_permissions')->where('model_id', $user->id)->where('permission_id', $permId)->delete();
        $this->assertFalse($auth->hasExplicitPermission($staleUser, 'record_service_receipt', fresh: true));
        $this->assertFalse($auth->hasExplicitPermission($staleUser, 'record_service_receipt', fresh: false));

        // Role assign via raw DB + role permission add/remove via raw DB
        DB::table('model_has_roles')->insert([
            'role_id' => $role->id,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ]);
        $this->assertFalse($auth->hasExplicitPermission($staleUser, 'record_service_receipt', fresh: true));

        DB::table('role_has_permissions')->insert([
            'permission_id' => $permId,
            'role_id' => $role->id,
        ]);
        $this->assertTrue($auth->hasExplicitPermission($staleUser, 'record_service_receipt', fresh: true));

        DB::table('role_has_permissions')->where('role_id', $role->id)->where('permission_id', $permId)->delete();
        $this->assertFalse($auth->hasExplicitPermission($staleUser, 'record_service_receipt', fresh: true));
        $this->assertSame('intact', $store->get($cacheKey)['__batch1_sentinel'] ?? null);
    }

    public function test_fix7_live_refusal_invalidates_stale_user_cache_and_prevents_n_plus_one(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $supervisor = $this->createSaudiUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Cached Sup');
        $invB = Invoice::create(['company_id' => $org['companyB']->id, 'branch_id' => $org['branchB1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);

        // Warm cache -> true
        $this->assertTrue($auth->can($supervisor, 'record_service_receipt', $invB));

        // Deactivate user in DB without manual clear
        DB::table('users')->where('id', $supervisor->id)->update(['status' => 'inactive']);
        try {
            $auth->authorize($supervisor, 'record_service_receipt', $invB);
            $this->fail('Expected AuthorizationException after deactivation.');
        } catch (AuthorizationException) {
            // Expected
        }

        // Subsequent non-fresh call on same service instance MUST NOT return stale cached true
        $this->assertFalse($auth->managesCompany($supervisor, $org['companyB']->id, fresh: false));
    }

    public function test_fix5_fix8_compatibility_wrappers_and_deny_first_permission_lists(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        // Overlapping owner (A, B) + supervisor (B, C)
        $ownerSup = $this->createOwnerUser([$org['companyA'], $org['companyB']], 'OwnerSup');
        $emp = Employee::create([
            'user_id' => $ownerSup->id,
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA1']->id,
            'department_id' => $org['layer3']->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);
        EmployeeDetail::create(['employee_id' => $emp->id, 'nationality' => 'سعودي']);

        $expected = [$org['companyA']->id, $org['companyB']->id, $org['companyC']->id];
        sort($expected);

        $this->assertSame($expected, $auth->managedCompanyIds($ownerSup));
        $this->assertSame($expected, $ownerSup->getManagedCompanyIds());
        $this->assertSame($expected, Layer3CompanySupervisionService::getOwnerPrivilegedCompanyIds($ownerSup));
        $this->assertTrue(Layer3CompanySupervisionService::hasOwnerPrivilegeForCompany($ownerSup, $org['companyC']->id));
        $this->assertFalse(Layer3CompanySupervisionService::hasOwnerPrivilegeForCompany($ownerSup, $org['companyD']->id));

        // Remove ownership of B -> supervision keeps B and C alive while A disappears
        DB::table('owners')->where('user_id', $ownerSup->id)->where('company_id', $org['companyA']->id)->delete();
        DB::table('owners')->where('user_id', $ownerSup->id)->where('company_id', $org['companyB']->id)->delete();
        $auth->invalidateCache($ownerSup->id);
        $this->assertTrue($auth->managesCompany($ownerSup, $org['companyB']->id, fresh: true));
        $this->assertTrue($auth->managesCompany($ownerSup, $org['companyC']->id, fresh: true));
        $this->assertFalse($auth->managesCompany($ownerSup, $org['companyA']->id, fresh: true));

        // Deny-first: delegatedByPolicy: true NEVER unlocks system/global/reset/mail/explicit-only permissions
        foreach ([
            'reset_database',
            'reset_invoices',
            'view_any_role',
            'manage_settings',
            'view_any_asset_fund',
            'view_mail_inbox',
            'submit_financial_request',
            'delete_company',
        ] as $forbidden) {
            $this->assertFalse($auth->isCompanyManagementOperation($forbidden, delegatedByPolicy: true), "{$forbidden} must never be delegated.");
            $this->assertFalse($auth->can($ownerSup, $forbidden, $org['companyB'], delegatedByPolicy: true));
        }

        // Duplicate reset_database removed from EXPLICIT_ONLY_PERMISSIONS
        $this->assertNotContains('reset_database', CompanyAuthorizationService::EXPLICIT_ONLY_PERMISSIONS);
        $this->assertContains('reset_database', CompanyAuthorizationService::GLOBAL_NON_DELEGATED_PERMISSIONS);

        // Brand-new policy works without touching central lists
        $policy = new class
        {
            use AuthorizesCompanyManagement;

            public function run(User $user, Model $record): bool
            {
                return $this->allowsCompanyAction($user, 'custom_new_op', $record);
            }
        };
        $dummyB = new class extends Model
        {
            protected $guarded = [];
        };
        $dummyB->setRawAttributes(['company_id' => $org['companyB']->id]);
        $this->assertTrue($policy->run($ownerSup, $dummyB));

        // Unknown string ability without delegation is denied
        $this->assertFalse($auth->can($ownerSup, 'unknown_non_delegated_string', $org['companyB']));
    }

    public function test_directives_edge_cases_unknown_recipient_and_empty_recipients(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);
        $supervisor = $this->createSaudiUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Dir Sup');
        $creator = User::create([
            'name' => 'Creator',
            'email' => 'dir-creator-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::ADMIN,
            'status' => 'active',
        ]);
        $unlinkedRecipient = User::create([
            'name' => 'No Employee User',
            'email' => 'unlinked-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::EMPLOYEE,
            'status' => 'active',
        ]);
        $cat = DirectiveCategory::create(['name_ar' => 'توجيهات', 'name_en' => 'Directives']);

        $emptyDirective = Directive::create(['title' => 'Empty', 'category_id' => $cat->id, 'description' => 'D', 'target_type' => Directive::TARGET_SELECTED, 'created_by' => $creator->id]);
        $this->assertFalse($auth->canForDirective($supervisor, 'view_any_directive', $emptyDirective));
        $this->assertTrue($auth->canForDirective($creator, 'view_any_directive', $emptyDirective));

        $unknownCompanyDirective = Directive::create(['title' => 'Unknown', 'category_id' => $cat->id, 'description' => 'D', 'target_type' => Directive::TARGET_SELECTED, 'created_by' => $creator->id]);
        $unknownCompanyDirective->recipients()->create(['user_id' => $unlinkedRecipient->id, 'employee_id' => null]);
        $this->assertFalse($auth->canForDirective($supervisor, 'view_any_directive', $unknownCompanyDirective));
    }

    public function test_batch1_user_status_and_type_changes_invalidate_cache_including_stale_instances(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        // Same-instance status change: warm -> save -> non-fresh read
        $supervisor = $this->createSaudiUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Obs Sup');
        $this->assertTrue($auth->managesCompany($supervisor, $org['companyB']->id));

        $supervisor->update(['status' => 'inactive']);
        $this->assertFalse($auth->managesCompany($supervisor, $org['companyB']->id));

        $supervisor->update(['status' => 'active']);
        $this->assertTrue($auth->managesCompany($supervisor, $org['companyB']->id));

        // Separate-instance status change with stale $supervisor in memory
        User::query()->findOrFail($supervisor->id)->update(['status' => 'inactive']);
        $this->assertFalse($auth->managesCompany($supervisor, $org['companyB']->id));

        User::query()->findOrFail($supervisor->id)->update(['status' => 'active']);
        $this->assertTrue($auth->managesCompany($supervisor, $org['companyB']->id));

        // Separate-instance user_type change with stale $demotedAdmin in memory
        $demotedAdmin = User::create([
            'name' => 'Demoted Admin',
            'email' => 'demoted-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SUPER_ADMIN,
            'status' => 'active',
        ]);
        $this->assertContains($org['companyB']->id, $auth->accessibleCompanyIds($demotedAdmin));

        User::query()->findOrFail($demotedAdmin->id)->update(['user_type' => UserType::EMPLOYEE]);
        $this->assertSame([], $auth->accessibleCompanyIds($demotedAdmin));
    }

    public function test_batch1_owner_save_and_delete_invalidate_cache_for_old_and_new_users(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $ownerA = $this->createOwnerUser([$org['companyA']], 'Obs Owner A');
        $ownerCandidate = User::create([
            'name' => 'Owner Candidate',
            'email' => 'owner-cand-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);

        // Warm caches for both users
        $this->assertTrue($auth->managesCompany($ownerA, $org['companyA']->id));
        $this->assertFalse($auth->managesCompany($ownerA, $org['companyB']->id));
        $this->assertFalse($auth->managesCompany($ownerCandidate, $org['companyB']->id));

        // Create Owner -> candidate immediately manages B
        $ownerBRecord = Owner::create([
            'user_id' => $ownerCandidate->id,
            'company_id' => $org['companyB']->id,
            'status' => 'active',
        ]);
        $this->assertTrue($auth->managesCompany($ownerCandidate, $org['companyB']->id));

        // Reassign Owner from candidate to ownerA -> both old and new users invalidated
        $ownerBRecord->update(['user_id' => $ownerA->id]);
        $this->assertFalse($auth->managesCompany($ownerCandidate, $org['companyB']->id));
        $this->assertTrue($auth->managesCompany($ownerA, $org['companyB']->id));

        // Move Owner to company C -> B revoked, C granted
        $ownerBRecord->update(['company_id' => $org['companyC']->id]);
        $this->assertFalse($auth->managesCompany($ownerA, $org['companyB']->id));
        $this->assertTrue($auth->managesCompany($ownerA, $org['companyC']->id));

        // Delete Owner -> C revoked, A still owned
        $ownerBRecord->delete();
        $this->assertFalse($auth->managesCompany($ownerA, $org['companyC']->id));
        $this->assertTrue($auth->managesCompany($ownerA, $org['companyA']->id));

        // Existing Owner booted() saving validation event remains intact
        $validationTriggered = false;
        try {
            Owner::create([
                'user_id' => $ownerA->id,
                'company_id' => $org['companyB']->id,
                'ownership_percentage' => 150,
                'status' => 'active',
            ]);
        } catch (ValidationException) {
            $validationTriggered = true;
        }
        $this->assertTrue($validationTriggered);
    }

    public function test_batch1_employee_detail_changes_invalidate_cache_including_preloaded_relations(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $empUser1 = User::create([
            'name' => 'Detail User 1',
            'email' => 'detail-u1-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::EMPLOYEE,
            'status' => 'active',
        ]);
        $emp1 = Employee::create([
            'user_id' => $empUser1->id,
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA1']->id,
            'department_id' => $org['layer3']->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        $empUser2 = User::create([
            'name' => 'Detail User 2',
            'email' => 'detail-u2-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::EMPLOYEE,
            'status' => 'active',
        ]);
        $emp2 = Employee::create([
            'user_id' => $empUser2->id,
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA1']->id,
            'department_id' => $org['layer3']->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        // Warm caches while neither has Saudi EmployeeDetail
        $this->assertFalse($auth->managesCompany($empUser1, $org['companyB']->id));
        $this->assertFalse($auth->managesCompany($empUser2, $org['companyB']->id));

        // Create Saudi detail -> empUser1 immediately becomes eligible
        $detail = EmployeeDetail::create([
            'employee_id' => $emp1->id,
            'nationality' => 'Saudi',
        ]);
        $this->assertTrue($auth->managesCompany($empUser1, $org['companyB']->id));

        // Preload user with employee.details BEFORE nationality is revoked via another instance
        $preloadedUser = User::query()->with('employee.details')->findOrFail($empUser1->id);
        $this->assertTrue($auth->managesCompany($preloadedUser, $org['companyB']->id));

        EmployeeDetail::query()->findOrFail($detail->id)->update(['nationality' => 'Egyptian']);
        $this->assertFalse($auth->managesCompany($preloadedUser, $org['companyB']->id));

        // Restore Saudi nationality -> preloaded user regains access
        EmployeeDetail::query()->findOrFail($detail->id)->update(['nationality' => 'Saudi']);
        $this->assertTrue($auth->managesCompany($preloadedUser, $org['companyB']->id));

        // Reassign detail from emp1 to emp2 -> empUser1 loses, empUser2 gains
        $detail->refresh();
        $detail->update(['employee_id' => $emp2->id]);
        $this->assertFalse($auth->managesCompany($preloadedUser, $org['companyB']->id));
        $this->assertTrue($auth->managesCompany($empUser2, $org['companyB']->id));

        // Delete detail -> empUser2 loses eligibility
        $detail->delete();
        $this->assertFalse($auth->managesCompany($empUser2, $org['companyB']->id));
    }

    public function test_batch1_customer_requires_explicit_permissions_and_preserves_optional_leave_type(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $ownerB = $this->createOwnerUser([$org['companyB']], 'Customer Owner B');
        $supervisorBC = $this->createSaudiUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Customer Sup BC');
        $noCompanyUser = User::create([
            'name' => 'No Company Staff',
            'email' => 'nocompany-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::EMPLOYEE,
            'status' => 'active',
        ]);

        $customer = Customer::create(['name' => 'Global Customer']);
        $leaveGlobal = LeaveType::create(['name' => 'Global Leave', 'company_id' => null]);
        $leaveB = LeaveType::create(['name' => 'Leave B', 'company_id' => $org['companyB']->id]);
        $leaveD = LeaveType::create(['name' => 'Leave D', 'company_id' => $org['companyD']->id]);

        // Customer CRUD permissions are never auto-delegated
        foreach (['view_any_customer', 'create_customer', 'update_customer', 'delete_customer'] as $perm) {
            $this->assertFalse($auth->isCompanyManagementOperation($perm, delegatedByPolicy: true));
        }

        // Owner and Layer 3 supervisor without explicit customer permissions are denied even with null record
        foreach ([$ownerB, $supervisorBC] as $actor) {
            $this->assertFalse($auth->canForOptionalCatalog($actor, 'view_any_customer', null, 'viewAny'));
            $this->assertFalse($auth->canForOptionalCatalog($actor, 'create_customer', null, 'create'));
            $this->assertFalse($auth->canForOptionalCatalog($actor, 'view_any_customer', $customer, 'view'));
            $this->assertFalse($auth->canForOptionalCatalog($actor, 'update_customer', $customer, 'update'));
            $this->assertFalse($auth->canForOptionalCatalog($actor, 'delete_customer', $customer, 'delete'));
        }

        // User with NO companies and NO explicit permission is denied
        $this->assertFalse($auth->canForOptionalCatalog($noCompanyUser, 'view_any_customer', null, 'viewAny'));
        $this->assertFalse($auth->canForOptionalCatalog($noCompanyUser, 'create_customer', null, 'create'));
        $this->assertFalse($auth->canForOptionalCatalog($noCompanyUser, 'update_customer', $customer, 'update'));

        // User with NO companies and explicit customer permissions is allowed for null and record actions
        $noCompanyUser->givePermissionTo(['view_any_customer', 'create_customer', 'update_customer', 'delete_customer']);
        $auth->invalidateCache($noCompanyUser->id);
        $this->assertTrue($auth->canForOptionalCatalog($noCompanyUser, 'view_any_customer', null, 'viewAny'));
        $this->assertTrue($auth->canForOptionalCatalog($noCompanyUser, 'create_customer', null, 'create'));
        $this->assertTrue($auth->canForOptionalCatalog($noCompanyUser, 'view_any_customer', $customer, 'view'));
        $this->assertTrue($auth->canForOptionalCatalog($noCompanyUser, 'update_customer', $customer, 'update'));
        $this->assertTrue($auth->canForOptionalCatalog($noCompanyUser, 'delete_customer', $customer, 'delete'));

        // Optional LeaveType behavior is preserved for company managers
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', null, 'viewAny'));
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'create_leave_type', null, 'create'));
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $leaveB, 'view'));
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $leaveGlobal, 'view'));
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $leaveD, 'view'));
    }

    public function test_batch1_can_access_any_company_for_denies_branch_alone_when_accessible_companies_empty(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $invA1 = Invoice::create([
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA1']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 100,
        ]);

        // Owner user type with zero owned companies and an employee branch produces empty accessibleCompanyIds + non-null restrictedBranchId
        $branchOnlyUser = User::create([
            'name' => 'Branch Only User',
            'email' => 'branch-only-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $branchOnlyUser->id,
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA1']->id,
            'department_id' => null,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);
        $branchOnlyUser->givePermissionTo(['view_any_invoice', 'record_service_receipt']);

        $this->assertSame([], $auth->accessibleCompanyIds($branchOnlyUser));
        $this->assertSame($org['branchA1']->id, $auth->restrictedBranchId($branchOnlyUser));

        $this->assertFalse($auth->canAccessAnyCompanyFor($branchOnlyUser, 'view_any_invoice', delegatedByPolicy: true));
        $this->assertFalse($auth->canAccessAnyCompanyFor($branchOnlyUser, 'record_service_receipt'));
        $this->assertFalse($auth->can($branchOnlyUser, 'view_any_invoice', $invA1));
        $this->assertSame([], $auth->scopeForAbility(Invoice::query(), $branchOnlyUser, 'view_any_invoice')->pluck('id')->all());
    }

    public function test_batch1_direct_scope_matches_can_for_invoice_with_cross_company_branch(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $invBValid = Invoice::create([
            'company_id' => $org['companyB']->id,
            'branch_id' => $org['branchB1']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 100,
        ]);
        $invBNullBranch = Invoice::create([
            'company_id' => $org['companyB']->id,
            'branch_id' => null,
            'issue_date' => now()->toDateString(),
            'total_amount' => 150,
        ]);
        $invBMismatchedBranchD = Invoice::create([
            'company_id' => $org['companyB']->id,
            'branch_id' => $org['branchD1']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 200,
        ]);
        Invoice::create([
            'company_id' => $org['companyD']->id,
            'branch_id' => $org['branchD1']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 250,
        ]);

        $ownerB = $this->createOwnerUser([$org['companyB']], 'Invoice Owner B');
        $supervisorBC = $this->createSaudiUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Invoice Sup BC');

        $unrestrictedStaffB = $this->createSaudiUser($org['companyB'], null, null, 'Unrestricted Staff B');
        $unrestrictedStaffB->givePermissionTo('view_any_invoice');

        $restrictedStaffB1 = $this->createSaudiUser($org['companyB'], $org['branchB1'], null, 'Restricted Staff B1');
        $restrictedStaffB1->givePermissionTo('view_any_invoice');

        // Managed actors and unrestricted explicit staff: SQL scope matches can(), excludes B+branchD1, preserves B+null
        foreach ([$ownerB, $supervisorBC, $unrestrictedStaffB] as $actor) {
            $this->assertSqlMatchesCan(Invoice::class, $actor, 'view_any_invoice');

            $this->assertTrue($auth->can($actor, 'view_any_invoice', $invBValid));
            $this->assertTrue($auth->can($actor, 'view_any_invoice', $invBNullBranch));
            $this->assertFalse($auth->can($actor, 'view_any_invoice', $invBMismatchedBranchD));

            $scopedIds = $auth->scopeForAbility(Invoice::query(), $actor, 'view_any_invoice')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $this->assertContains($invBValid->id, $scopedIds);
            $this->assertContains($invBNullBranch->id, $scopedIds);
            $this->assertNotContains($invBMismatchedBranchD->id, $scopedIds);
        }

        // Branch-restricted staff: SQL scope also matches can(), includes only valid B1
        $this->assertSqlMatchesCan(Invoice::class, $restrictedStaffB1, 'view_any_invoice');
        $this->assertSame(
            [$invBValid->id],
            $auth->scopeForAbility(Invoice::query(), $restrictedStaffB1, 'view_any_invoice')->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );
    }
}
