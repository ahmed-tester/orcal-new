<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Filament\Resources\Installments\InstallmentResource;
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
use App\Models\LeaveType;
use App\Models\Owner;
use App\Models\TaskAssignment;
use App\Models\TaskAssignmentItem;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationCategory;
use App\Models\ViolationTransaction;
use App\Models\ViolationType;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyDeletionService;
use App\Services\Layer3CompanySupervisionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CompanyAuthorizationCoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_company',
            'create_company',
            'delete_company',
            'view_any_branch',
            'create_branch',
            'update_branch',
            'view_any_invoice',
            'update_invoice',
            'delete_invoice',
            'record_service_receipt',
            'view_any_saudi_employee',
            'view_any_foreign_employee',
            'view_any_payroll_record',
            'view_any_customer',
            'view_any_leave_type',
            'view_any_directive',
            'view_any_role',
            'view_any_admin',
            'manage_settings',
            'reset_database',
            'view_any_asset_fund',
            'update_saudi_employee',
            'update_department',
            'submit_financial_request',
            'approve_violation_transaction',
            'view_financial_request',
            'supervise_task_team',
            'view_all_employee_compensation',
            'update_treasury_transaction',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createOrgFixture(): array
    {
        $companyA = Company::create(['trade_name' => 'شركة أ', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'شركة ب', 'status' => 'active']);
        $companyC = Company::create(['trade_name' => 'شركة ج', 'status' => 'active']);
        $companyD = Company::create(['trade_name' => 'شركة د', 'status' => 'active']);

        $branchA1 = Branch::create(['company_id' => $companyA->id, 'name' => 'فرع أ1', 'status' => 'active']);
        $branchA2 = Branch::create(['company_id' => $companyA->id, 'name' => 'فرع أ2', 'status' => 'active']);
        $branchB1 = Branch::create(['company_id' => $companyB->id, 'name' => 'فرع ب1', 'status' => 'active']);
        $branchB2 = Branch::create(['company_id' => $companyB->id, 'name' => 'فرع ب2', 'status' => 'active']);
        $branchC1 = Branch::create(['company_id' => $companyC->id, 'name' => 'فرع ج1', 'status' => 'active']);
        $branchD1 = Branch::create(['company_id' => $companyD->id, 'name' => 'فرع د1', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'إدارة المجموعة', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'الإدارة العامة', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3 = Department::create([
            'name' => 'إشراف ب وج',
            'parent_id' => $layer2->id,
            'is_global' => true,
            'status' => 'active',
        ]);
        $layer3->companies()->sync([$companyB->id, $companyC->id]);

        return compact(
            'companyA',
            'companyB',
            'companyC',
            'companyD',
            'branchA1',
            'branchA2',
            'branchB1',
            'branchB2',
            'branchC1',
            'branchD1',
            'layer1',
            'layer2',
            'layer3',
        );
    }

    private function createSaudiEmployeeUser(
        Company $company,
        ?Branch $branch = null,
        ?Department $department = null,
        string $name = 'Saudi Supervisor',
    ): User {
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'department_id' => $department?->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        EmployeeDetail::create([
            'employee_id' => $employee->id,
            'nationality' => 'سعودي',
        ]);

        return $user;
    }

    private function createOwnerUser(Company $company, string $name = 'Owner B'): User
    {
        $ownerUser = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $ownerUser->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        return $ownerUser;
    }

    public function test_owner_and_layer3_supervisor_achieve_parity_on_branch_invoice_and_brand_new_policy(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $ownerB = $this->createOwnerUser($org['companyB']);
        $supervisorBC = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], $org['layer3']);

        $branchB2 = $org['branchB2'];
        $branchD1 = $org['branchD1'];

        $invoiceB = Invoice::create([
            'company_id' => $org['companyB']->id,
            'branch_id' => $org['branchB2']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 500,
        ]);

        $invoiceD = Invoice::create([
            'company_id' => $org['companyD']->id,
            'branch_id' => $org['branchD1']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 500,
        ]);

        // Parity on Branch & Invoice financial operation in B (even across different branches)
        foreach ([$ownerB, $supervisorBC] as $actor) {
            $this->assertTrue($auth->can($actor, 'update_branch', $branchB2, delegatedByPolicy: true));
            $this->assertFalse($auth->can($actor, 'update_branch', $branchD1, delegatedByPolicy: true));

            $this->assertTrue($auth->can($actor, 'record_service_receipt', $invoiceB));
            $this->assertFalse($auth->can($actor, 'record_service_receipt', $invoiceD));

            // Arbitrary unknown global string ability is DENIED without company management delegation
            $this->assertFalse($auth->can($actor, 'some_unknown_global_ability'));
            $this->assertFalse($auth->can($actor, 'some_unknown_global_ability', $invoiceB));
        }

        // Brand-new model + policy using AuthorizesCompanyManagement needs ZERO central allowlist entry
        $newRecordB = new class extends Model
        {
            protected $guarded = [];
        };
        $newRecordB->setRawAttributes(['company_id' => $org['companyB']->id]);

        $newRecordD = new class extends Model
        {
            protected $guarded = [];
        };
        $newRecordD->setRawAttributes(['company_id' => $org['companyD']->id]);

        $brandNewPolicy = new class
        {
            use AuthorizesCompanyManagement;

            public function approveCustom(User $user, Model $record): bool
            {
                if (($record->getAttribute('is_locked') ?? false) === true) {
                    return false;
                }

                return $this->allowsCompanyAction($user, 'approve_brand_new_widget', $record);
            }
        };

        $lockedRecordB = clone $newRecordB;
        $lockedRecordB->setRawAttributes(['company_id' => $org['companyB']->id, 'is_locked' => true]);

        foreach ([$ownerB, $supervisorBC] as $actor) {
            $this->assertTrue($brandNewPolicy->approveCustom($actor, $newRecordB));
            $this->assertFalse($brandNewPolicy->approveCustom($actor, $newRecordD));
            // Domain guard denies BOTH owner and supervisor equally
            $this->assertFalse($brandNewPolicy->approveCustom($actor, $lockedRecordB));
        }
    }

    public function test_governing_example_and_operation_priority_on_employee_query_for_payroll(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $empA1 = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], null, 'Emp A1')->employee;
        $empA2 = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA2'], null, 'Emp A2')->employee;
        $empB1 = $this->createSaudiEmployeeUser($org['companyB'], $org['branchB1'], null, 'Emp B1')->employee;
        $empB2 = $this->createSaudiEmployeeUser($org['companyB'], $org['branchB2'], null, 'Emp B2')->employee;
        $empC1 = $this->createSaudiEmployeeUser($org['companyC'], $org['branchC1'], null, 'Emp C1')->employee;
        $empD1 = $this->createSaudiEmployeeUser($org['companyD'], $org['branchD1'], null, 'Emp D1')->employee;

        $supervisor = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor');
        // Has employee view in A, NOT payroll view!
        $supervisor->givePermissionTo('view_any_saudi_employee');

        // Without view_any_payroll_record: ONLY B & C (all branches B1, B2, C1), zero rows from A or D!
        $ids = $auth->scopeForAbility(Employee::query(), $supervisor, 'view_any_payroll_record')
            ->pluck('id')
            ->all();

        $this->assertContains($empB1->id, $ids);
        $this->assertContains($empB2->id, $ids);
        $this->assertContains($empC1->id, $ids);
        $this->assertNotContains($empA1->id, $ids);
        $this->assertNotContains($empA2->id, $ids);
        $this->assertNotContains($empD1->id, $ids);
        $this->assertNotContains($supervisor->employee->id, $ids);

        // Grant view_any_payroll_record -> ONLY own branch A1 appears (still NOT A2 or D)
        $supervisor->givePermissionTo('view_any_payroll_record');
        $auth->invalidateCache($supervisor->id);

        $idsWithPayroll = $auth->scopeForAbility(Employee::query(), $supervisor, 'view_any_payroll_record')
            ->pluck('id')
            ->all();

        $this->assertContains($empA1->id, $idsWithPayroll);
        $this->assertContains($supervisor->employee->id, $idsWithPayroll);
        $this->assertNotContains($empA2->id, $idsWithPayroll);
        $this->assertContains($empB1->id, $idsWithPayroll);
        $this->assertContains($empB2->id, $idsWithPayroll);
        $this->assertContains($empC1->id, $idsWithPayroll);
        $this->assertNotContains($empD1->id, $idsWithPayroll);

        // Revoke view_any_payroll_record -> A1 disappears while B & C remain
        $supervisor->revokePermissionTo('view_any_payroll_record');
        $auth->invalidateCache($supervisor->id);

        $idsAfterRevoke = $auth->scopeForAbility(Employee::query(), $supervisor, 'view_any_payroll_record')
            ->pluck('id')
            ->all();

        $this->assertNotContains($empA1->id, $idsAfterRevoke);
        $this->assertContains($empB1->id, $idsAfterRevoke);
        $this->assertContains($empC1->id, $idsAfterRevoke);

        // Empty ability fails closed (0 rows)
        $this->assertSame(0, $auth->scopeForAbility(Employee::query(), $supervisor, [])->count());
    }

    public function test_spatie_permission_string_never_bypasses_company_or_branch_scope(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $invoiceA1 = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => $org['branchA1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);
        $invoiceA2 = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => $org['branchA2']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);
        $invoiceD1 = Invoice::create(['company_id' => $org['companyD']->id, 'branch_id' => $org['branchD1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);

        $directEmp = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], null, 'Direct Perm Emp');
        $directEmp->givePermissionTo('record_service_receipt');

        $role = Role::firstOrCreate(['name' => 'cashier_test', 'guard_name' => 'web']);
        $role->givePermissionTo('record_service_receipt');
        $roleEmp = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], null, 'Role Perm Emp');
        $roleEmp->assignRole($role);

        foreach ([$directEmp, $roleEmp] as $actor) {
            $this->assertTrue($auth->can($actor, 'record_service_receipt', $invoiceA1));
            $this->assertFalse($auth->can($actor, 'record_service_receipt', $invoiceA2));
            $this->assertFalse($auth->can($actor, 'record_service_receipt', $invoiceD1));

            // Null context for company-management op returns false
            $this->assertFalse($auth->can($actor, 'record_service_receipt'));
        }
    }

    public function test_authorize_always_reads_fresh_state_even_after_direct_pivot_sync_without_manual_clear(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $supervisor = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], $org['layer3']);
        $invoiceB = Invoice::create(['company_id' => $org['companyB']->id, 'branch_id' => $org['branchB1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 250]);

        // Warm scoped cache
        $this->assertTrue($auth->can($supervisor, 'record_service_receipt', $invoiceB));
        $staleUser = clone $supervisor;
        $staleInvoice = clone $invoiceB;

        // Directly remove pivot rows WITHOUT firing model events or calling invalidateCache()
        DB::table('company_department')
            ->where('department_id', $org['layer3']->id)
            ->delete();

        // authorize() MUST re-read live and throw AuthorizationException
        $thrown = false;
        try {
            $auth->authorize($staleUser, 'record_service_receipt', $staleInvoice);
        } catch (AuthorizationException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'authorize() must fail after live company_department removal without manual cache clear.');

        // Restore supervision AND add ownership on B, then revoke supervision -> ownership keeps access alive
        $org['layer3']->companies()->sync([$org['companyB']->id]);
        Owner::create(['user_id' => $supervisor->id, 'company_id' => $org['companyB']->id, 'status' => 'active']);
        $supervisor->update(['user_type' => UserType::OWNER]);
        $auth->authorize($supervisor, 'record_service_receipt', $invoiceB);

        DB::table('company_department')->where('department_id', $org['layer3']->id)->delete();
        // Ownership alone still authorizes!
        $auth->authorize($supervisor, 'record_service_receipt', $invoiceB);
        $this->assertTrue($auth->managesCompany($supervisor, $org['companyB']->id, fresh: true));

        // Revoking ownership in DB immediately denies live authorize()
        DB::table('owners')->where('user_id', $supervisor->id)->delete();
        $thrownAfterOwnerRevoke = false;
        try {
            $auth->authorize($supervisor, 'record_service_receipt', $invoiceB);
        } catch (AuthorizationException) {
            $thrownAfterOwnerRevoke = true;
        }
        $this->assertTrue($thrownAfterOwnerRevoke);
    }

    public function test_generic_employee_type_foreign_temporary_and_inactive_users_are_ineligible(): void
    {
        $org = $this->createOrgFixture();
        $supervision = app(Layer3CompanySupervisionService::class);

        $genericUser = User::create([
            'name' => 'Generic Employee',
            'email' => 'generic-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::EMPLOYEE,
            'company_id' => $org['companyA']->id,
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $genericUser->id,
            'company_id' => $org['companyA']->id,
            'department_id' => $org['layer3']->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        // No employee_details nationality proof -> ineligible!
        $this->assertFalse($supervision->checkEligibility($genericUser, fresh: true));
        $this->assertSame([], $supervision->supervisedCompanyIdsFor($genericUser, fresh: true));

        // Non-Saudi nationality proof -> still ineligible!
        $detail = EmployeeDetail::create([
            'employee_id' => $genericUser->employee->id,
            'nationality' => 'مصري',
        ]);
        $this->assertFalse($supervision->checkEligibility($genericUser, fresh: true));

        // Explicit Saudi nationality proof -> eligible!
        $detail->update(['nationality' => 'سعودي']);
        $this->assertTrue($supervision->checkEligibility($genericUser, fresh: true));

        $tempSaudi = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Temp Saudi');
        $tempSaudi->employee->update(['is_temporary' => true, 'employment_type' => EmploymentType::TEMPORARY]);
        $this->assertFalse($supervision->checkEligibility($tempSaudi, fresh: true));

        $inactiveUser = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], $org['layer3'], 'Inactive Saudi');
        $inactiveUser->update(['status' => 'inactive']);
        $this->assertFalse($supervision->checkEligibility($inactiveUser, fresh: true));
    }

    public function test_indirect_models_implement_has_authorization_company_with_conflict_fail_closed(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);
        $empB = $this->createSaudiEmployeeUser($org['companyB'], $org['branchB1'], null, 'Emp B')->employee;

        // 1. InstallmentPayment
        $installment = Installment::create([
            'company_id' => $org['companyB']->id,
            'employee_id' => $empB->id,
            'installment_date' => now()->toDateString(),
            'total_amount' => 1000,
            'paid_amount' => 0,
            'remaining_amount' => 1000,
        ]);
        // This test reads an existing payment, then simulates a conflicting legacy parent.
        $paymentId = DB::table('installment_payments')->insertGetId([
            'company_id' => $org['companyB']->id,
            'installment_id' => $installment->id,
            'employee_id' => $empB->id,
            'payment_date' => now()->toDateString(),
            'amount' => 100,
        ]);
        $payment = InstallmentPayment::findOrFail($paymentId);
        $this->assertSame($org['companyB']->id, $auth->resolveCompanyId($payment, fresh: true));
        // Conflicting parent company_id fails closed
        DB::table('installments')->where('id', $installment->id)->update(['company_id' => $org['companyD']->id]);
        $this->assertNull($auth->resolveCompanyId($payment, fresh: true));

        // 2. DebtCollection
        $debt = Debt::create([
            'company_id' => $org['companyB']->id,
            'employee_id' => $empB->id,
            'debt_date' => now()->toDateString(),
            'amount' => 500,
        ]);
        $collection = DebtCollection::create([
            'debt_id' => $debt->id,
            'company_id' => $org['companyB']->id,
            'employee_id' => $empB->id,
            'collection_date' => now()->toDateString(),
            'amount' => 100,
        ]);
        $this->assertSame($org['companyB']->id, $auth->resolveCompanyId($collection, fresh: true));

        // 3. ViolationTransaction
        $cat = ViolationCategory::create(['name' => 'Cat']);
        $type = ViolationType::create(['violation_category_id' => $cat->id, 'name' => 'Type']);
        $violation = Violation::create([
            'company_id' => $org['companyB']->id,
            'violation_category_id' => $cat->id,
            'violation_type_id' => $type->id,
            'issuing_authority' => 'أمانة المنطقة',
            'violation_amount' => 200,
            'paid_amount' => 0,
            'remaining_amount' => 200,
            'violation_date' => now()->toDateString(),
        ]);
        $vTx = new ViolationTransaction([
            'company_id' => $org['companyB']->id,
            'violation_id' => $violation->id,
        ]);
        $this->assertSame($org['companyB']->id, $vTx->authorizationCompanyId());

        // 4. TaskAssignmentItem
        $assignment = TaskAssignment::create([
            'company_id' => $org['companyB']->id,
            'employee_id' => $empB->id,
            'assignment_date' => now()->toDateString(),
        ]);
        $item = new TaskAssignmentItem([
            'task_assignment_id' => $assignment->id,
            'company_id' => $org['companyB']->id,
        ]);
        $this->assertSame($org['companyB']->id, $item->authorizationCompanyId());

        // 5. Ticket
        $ticket = Ticket::create([
            'user_id' => $empB->user_id,
            'company_id' => $org['companyB']->id,
            'subject' => 'Test Ticket',
            'description' => 'Desc',
        ]);
        $this->assertSame($org['companyB']->id, $auth->resolveCompanyId($ticket, fresh: true));
    }

    public function test_decisions_1_2_3_and_directives(): void
    {
        $org = $this->createOrgFixture();
        $auth = app(CompanyAuthorizationService::class);

        $ownerB = $this->createOwnerUser($org['companyB']);
        $supervisorBC = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], $org['layer3']);
        $emptyOwnedCompany = Company::create(['trade_name' => 'منشأة فارغة', 'status' => 'active']);
        Owner::create(['user_id' => $ownerB->id, 'company_id' => $emptyOwnedCompany->id, 'status' => 'active']);

        // Decision #1: General resources denied for BOTH owner and supervisor without explicit permission
        foreach ([$ownerB, $supervisorBC] as $actor) {
            $this->assertFalse($auth->can($actor, 'manage_settings'));
            $this->assertFalse($auth->can($actor, 'view_any_role'));
            $this->assertFalse($auth->can($actor, 'view_any_admin'));
            $this->assertFalse($auth->can($actor, 'reset_database'));
            $this->assertFalse($auth->can($actor, 'view_any_asset_fund'));
            $this->assertFalse($auth->can($actor, 'submit_financial_request', $org['companyB']));
            $this->assertFalse($auth->can($actor, 'supervise_task_team', $org['companyB']));
        }

        // Global-only catalog (Customer has no company_id) requires explicit permission even for view
        $globalCustomer = Customer::create(['name' => 'Global Customer']);
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_customer', $globalCustomer, 'view'));
        $this->assertFalse($auth->canForOptionalCatalog($supervisorBC, 'view_any_customer', $globalCustomer, 'view'));
        $ownerB->givePermissionTo('view_any_customer');
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'view_any_customer', $globalCustomer, 'view', fresh: true));

        // Optional-company catalog (LeaveType has nullable company_id)
        $globalLeaveType = LeaveType::create(['name' => 'Global Leave', 'company_id' => null]);
        $this->assertFalse($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $globalLeaveType, 'view'));
        $this->assertFalse($auth->canForOptionalCatalog($supervisorBC, 'view_any_leave_type', $globalLeaveType, 'view'));
        $ownerB->givePermissionTo('view_any_leave_type');
        $this->assertTrue($auth->canForOptionalCatalog($ownerB, 'view_any_leave_type', $globalLeaveType, 'view', fresh: true));

        // Decision #2: Company creation & deletion authorization vs empty-company check
        $this->assertFalse($auth->canCreateCompany($supervisorBC));
        $this->assertTrue($auth->canCreateCompany($ownerB));
        $this->assertFalse($auth->canDeleteCompany($supervisorBC, $emptyOwnedCompany));
        $this->assertFalse($auth->canDeleteCompany($ownerB, $org['companyD'])); // not owned
        $this->assertTrue($auth->canDeleteCompany($ownerB, $emptyOwnedCompany)); // owned

        $explicitDeleter = $this->createSaudiEmployeeUser($org['companyB'], $org['branchB1'], null, 'Explicit Deleter');
        $explicitDeleter->givePermissionTo('delete_company');
        $this->assertTrue($auth->canDeleteCompany($explicitDeleter, $org['companyB']));
        $this->assertFalse($auth->canDeleteCompany($explicitDeleter, $org['companyD']));

        $trulyEmptyCompany = Company::create(['trade_name' => 'منشأة بلا أي ارتباط', 'status' => 'active']);
        $this->assertFalse(CompanyDeletionService::hasLinkedRecords($trulyEmptyCompany));
        $this->assertTrue(CompanyDeletionService::deleteIfEmpty($trulyEmptyCompany));
        $this->assertTrue(CompanyDeletionService::hasLinkedRecords($org['companyB']));
        $this->assertFalse(CompanyDeletionService::deleteIfEmpty($org['companyB']));

        // Decision #3: Department link / supervision assignment
        $this->assertFalse($auth->canManageDepartmentAssignment($supervisorBC, [$org['companyB']->id]));
        $this->assertFalse($auth->canManageDepartmentAssignment($ownerB, [$org['companyB']->id, $org['companyD']->id])); // partial ownership
        $this->assertFalse($auth->canManageDepartmentAssignment($ownerB, [$org['companyB']->id], $ownerB->id)); // self
        $this->assertTrue($auth->canManageDepartmentAssignment($ownerB, [$org['companyB']->id]));

        // Directives: all recipients must be inside managed companies
        $empB = $this->createSaudiEmployeeUser($org['companyB'], $org['branchB1'], null, 'Dir Emp B')->employee;
        $empD = $this->createSaudiEmployeeUser($org['companyD'], $org['branchD1'], null, 'Dir Emp D')->employee;
        $creator = User::create([
            'name' => 'Creator',
            'email' => 'creator-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::ADMIN,
            'status' => 'active',
        ]);

        $directiveCategory = DirectiveCategory::create(['name_ar' => 'توجيهات عامة', 'name_en' => 'General Directives']);

        $directiveBOnly = Directive::create(['title' => 'B Only', 'category_id' => $directiveCategory->id, 'description' => 'Body', 'target_type' => Directive::TARGET_SELECTED, 'created_by' => $creator->id]);
        $directiveBOnly->recipients()->create(['user_id' => $empB->user_id, 'employee_id' => $empB->id]);
        $this->assertTrue($auth->canForDirective($supervisorBC, 'view_any_directive', $directiveBOnly));
        $this->assertTrue($auth->canForDirective($ownerB, 'view_any_directive', $directiveBOnly));

        $directiveMixed = Directive::create(['title' => 'Mixed', 'category_id' => $directiveCategory->id, 'description' => 'Body', 'target_type' => Directive::TARGET_SELECTED, 'created_by' => $creator->id]);
        $directiveMixed->recipients()->create(['user_id' => $empB->user_id, 'employee_id' => $empB->id]);
        $directiveMixed->recipients()->create(['user_id' => $empD->user_id, 'employee_id' => $empD->id]);
        $this->assertFalse($auth->canForDirective($supervisorBC, 'view_any_directive', $directiveMixed));
        $this->assertFalse($auth->canForDirective($ownerB, 'view_any_directive', $directiveMixed));
        $this->assertTrue($auth->canForDirective($creator, 'view_any_directive', $directiveMixed));
    }

    public function test_installment_indirect_scope_matches_owner_layer3_supervisor_and_branch_staff(): void
    {
        Permission::firstOrCreate(['name' => 'view_any_installment', 'guard_name' => 'web']);

        $org = $this->createOrgFixture();

        $ownerB = $this->createOwnerUser($org['companyB']);
        $supervisorBC = $this->createSaudiEmployeeUser($org['companyA'], $org['branchA1'], $org['layer3'], 'L3 Supervisor BC');
        $branchStaffB1 = $this->createSaudiEmployeeUser($org['companyB'], $org['branchB1'], null, 'Branch Staff B1');
        $branchStaffB1->givePermissionTo('view_any_installment');

        $empB1 = $this->createSaudiEmployeeUser($org['companyB'], $org['branchB1'], null, 'Emp B1')->employee;
        $empB2 = $this->createSaudiEmployeeUser($org['companyB'], $org['branchB2'], null, 'Emp B2')->employee;
        $empD1 = $this->createSaudiEmployeeUser($org['companyD'], $org['branchD1'], null, 'Emp D1')->employee;

        $instB1 = Installment::create([
            'company_id' => $org['companyB']->id,
            'employee_id' => $empB1->id,
            'installment_date' => now()->toDateString(),
            'total_amount' => 1000,
            'remaining_amount' => 1000,
        ]);

        $instB2 = Installment::create([
            'company_id' => $org['companyB']->id,
            'employee_id' => $empB2->id,
            'installment_date' => now()->toDateString(),
            'total_amount' => 2000,
            'remaining_amount' => 2000,
        ]);

        $instBExternal = Installment::create([
            'company_id' => $org['companyB']->id,
            'beneficiary_type' => 'external',
            'external_name' => 'External B',
            'installment_date' => now()->toDateString(),
            'total_amount' => 1500,
            'remaining_amount' => 1500,
        ]);

        $instBNullCompany = Installment::create([
            'company_id' => null,
            'employee_id' => $empB1->id,
            'installment_date' => now()->toDateString(),
            'total_amount' => 500,
            'remaining_amount' => 500,
        ]);

        $instD1 = Installment::create([
            'company_id' => $org['companyD']->id,
            'employee_id' => $empD1->id,
            'installment_date' => now()->toDateString(),
            'total_amount' => 3000,
            'remaining_amount' => 3000,
        ]);

        // Owner sees all installments of companyB (both branches, external, and null-company fallback) but not companyD
        $ownerIds = CompanyAccessScopeService::applyManagedOrBranchScope(
            Installment::query(),
            $ownerB,
            'view_any_installment'
        )->pluck('id')->sort()->values()->all();

        $this->assertSame(
            collect([$instB1->id, $instB2->id, $instBExternal->id, $instBNullCompany->id])->sort()->values()->all(),
            $ownerIds
        );

        // Layer 3 supervisor sees all installments of supervised companyB (across all branches) but not companyD
        $supervisorIds = CompanyAccessScopeService::applyManagedOrBranchScope(
            Installment::query(),
            $supervisorBC,
            'view_any_installment'
        )->pluck('id')->sort()->values()->all();

        $this->assertSame(
            collect([$instB1->id, $instB2->id, $instBExternal->id, $instBNullCompany->id])->sort()->values()->all(),
            $supervisorIds
        );

        // Branch-restricted staff sees only branchB1 employee installments in companyB
        $staffIds = CompanyAccessScopeService::applyManagedOrBranchScope(
            Installment::query(),
            $branchStaffB1,
            'view_any_installment'
        )->pluck('id')->sort()->values()->all();

        $this->assertSame(
            collect([$instB1->id, $instBNullCompany->id])->sort()->values()->all(),
            $staffIds
        );

        // InstallmentResource::getEloquentQuery() uses HasCompanyScope -> CompanyAccessScopeService::apply()
        $this->actingAs($supervisorBC);
        $resourceIds = InstallmentResource::getEloquentQuery()
            ->pluck('id')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(
            collect([$instB1->id, $instB2->id, $instBExternal->id, $instBNullCompany->id])->sort()->values()->all(),
            $resourceIds
        );
    }
}
