<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Filament\Resources\ForeignEmployees\ForeignEmployeeResource;
use App\Filament\Resources\PayrollRecords\Pages\ListPayrollRecords;
use App\Filament\Resources\PayrollRecords\PayrollRecordResource;
use App\Filament\Resources\SaudiEmployees\SaudiEmployeeResource;
use App\Filament\Resources\Services\ServiceResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Owner;
use App\Models\Payroll\PayrollRecord;
use App\Models\Service;
use App\Models\User;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyAuthorizationService;
use App\Services\Payroll\PayrollSheetService;
use App\Services\Payroll\SaudiPayrollPolicyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Phase2BScopeAndPayrollAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_saudi_employee',
            'view_any_foreign_employee',
            'view_any_payroll_record',
            'update_payroll_record',
            'view_any_service',
            'manage_settings',
            'update_setting',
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
        $companyD = Company::create(['trade_name' => 'Company D', 'status' => 'active']);

        $branchA1 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A1', 'status' => 'active']);
        $branchA2 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A2', 'status' => 'active']);
        $branchB1 = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B1', 'status' => 'active']);
        $branchB2 = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B2', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'Group Mgmt', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'General Mgmt', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3 = Department::create(['name' => 'Supervision B', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3->companies()->sync([$companyB->id]);

        return compact('companyA', 'companyB', 'companyD', 'branchA1', 'branchA2', 'branchB1', 'branchB2', 'layer1', 'layer2', 'layer3');
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    private function createEmployee(
        Company $company,
        Branch $branch,
        string $nationality = 'Saudi',
        ?Department $department = null,
        string $name = 'Employee',
    ): array {
        $isSaudi = strtolower($nationality) === 'saudi';
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => $isSaudi ? UserType::SAUDI_EMPLOYEE : UserType::FOREIGN_EMPLOYEE,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'department_id' => $department?->id,
            'employment_type' => EmploymentType::FULL_TIME,
            'is_temporary' => false,
            'status' => 'active',
        ]);

        EmployeeDetail::create([
            'employee_id' => $employee->id,
            'nationality' => $nationality,
        ]);

        return [$user, $employee];
    }

    private function createOwnerUser(Company $company, string $name = 'Owner B'): User
    {
        $owner = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::OWNER,
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $owner->id,
            'company_id' => $company->id,
            'status' => 'active',
        ]);

        return $owner;
    }

    private function createPayrollRecord(Company $company, Employee $employee, string $month = '2026-12-01'): PayrollRecord
    {
        return PayrollRecord::create([
            'company_id' => $company->id,
            'employee_id' => $employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => $month,
            'record_date' => $month,
            'basic_salary' => 3000,
            'net_amount' => 3000,
            'remaining_amount' => 3000,
        ]);
    }

    private function newPayrollPage(string $operationType = 'payroll', string $filterMode = 'single_company'): ListPayrollRecords
    {
        $page = new ListPayrollRecords;
        $page->operationType = $operationType;
        $page->filterMode = $filterMode;
        $page->nationalityScope = 'saudi';

        return $page;
    }

    public function test_has_company_scope_isolates_resources_by_operation_permission_and_optional_catalog(): void
    {
        $org = $this->createOrgFixture();

        [$supervisor, $supervisorEmp] = $this->createEmployee($org['companyA'], $org['branchA1'], 'Saudi', $org['layer3'], 'Supervisor B');
        $supervisor->givePermissionTo('view_any_saudi_employee');

        [, $saudiA2] = $this->createEmployee($org['companyA'], $org['branchA2'], 'Saudi', null, 'Saudi A2');
        [, $foreignA1] = $this->createEmployee($org['companyA'], $org['branchA1'], 'Egyptian', null, 'Foreign A1');
        [, $saudiB1] = $this->createEmployee($org['companyB'], $org['branchB1'], 'Saudi', null, 'Saudi B1');
        [, $saudiB2] = $this->createEmployee($org['companyB'], $org['branchB2'], 'Saudi', null, 'Saudi B2');
        [, $foreignB2] = $this->createEmployee($org['companyB'], $org['branchB2'], 'Egyptian', null, 'Foreign B2');

        $payrollA1 = $this->createPayrollRecord($org['companyA'], $supervisorEmp);
        $payrollB1 = $this->createPayrollRecord($org['companyB'], $saudiB1);
        $payrollB2 = $this->createPayrollRecord($org['companyB'], $saudiB2);

        $this->actingAs($supervisor);

        $visibleSaudiIds = SaudiEmployeeResource::getEloquentQuery()->pluck('id')->all();
        $this->assertContains($supervisorEmp->id, $visibleSaudiIds);
        $this->assertContains($saudiB1->id, $visibleSaudiIds);
        $this->assertContains($saudiB2->id, $visibleSaudiIds);
        $this->assertNotContains($saudiA2->id, $visibleSaudiIds);

        $visibleForeignIds = ForeignEmployeeResource::getEloquentQuery()->pluck('id')->all();
        $this->assertSame([$foreignB2->id], $visibleForeignIds);
        $this->assertNotContains($foreignA1->id, $visibleForeignIds);

        $visiblePayrollIds = PayrollRecordResource::getEloquentQuery()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$payrollB1->id, $payrollB2->id], $visiblePayrollIds);
        $this->assertNotContains($payrollA1->id, $visiblePayrollIds);

        // Optional catalog: global service stays hidden without explicit view_any_service.
        $globalService = Service::create(['name' => 'Global Service', 'company_id' => null, 'price' => 100]);
        $serviceB = Service::create(['name' => 'Company B Service', 'company_id' => $org['companyB']->id, 'price' => 100]);
        $serviceA = Service::create(['name' => 'Company A Service', 'company_id' => $org['companyA']->id, 'price' => 100]);

        $this->assertSame([$serviceB->id], ServiceResource::getEloquentQuery()->pluck('id')->all());

        $supervisor->givePermissionTo('view_any_service');
        app(CompanyAuthorizationService::class)->invalidateCache($supervisor->id);

        $withExplicitService = ServiceResource::getEloquentQuery()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$globalService->id, $serviceB->id, $serviceA->id], $withExplicitService);
        $this->assertNotContains(99999, $withExplicitService);
    }

    public function test_payroll_sheet_and_page_enforce_payroll_permission_and_live_revocation(): void
    {
        $org = $this->createOrgFixture();

        [$supervisor, $supervisorEmp] = $this->createEmployee($org['companyA'], $org['branchA1'], 'Saudi', $org['layer3'], 'Supervisor B');
        $supervisor->givePermissionTo('view_any_saudi_employee');

        [, $saudiA2] = $this->createEmployee($org['companyA'], $org['branchA2'], 'Saudi', null, 'Saudi A2');
        [, $saudiB1] = $this->createEmployee($org['companyB'], $org['branchB1'], 'Saudi', null, 'Saudi B1');
        [, $saudiB2] = $this->createEmployee($org['companyB'], $org['branchB2'], 'Saudi', null, 'Saudi B2');

        $payrollA1 = $this->createPayrollRecord($org['companyA'], $supervisorEmp);
        $payrollA2 = $this->createPayrollRecord($org['companyA'], $saudiA2);
        $payrollB1 = $this->createPayrollRecord($org['companyB'], $saudiB1);
        $payrollB2 = $this->createPayrollRecord($org['companyB'], $saudiB2);

        $this->actingAs($supervisor);

        $sheet = PayrollSheetService::buildSheetData([
            'filterMode' => 'all_companies',
            'operationType' => 'payroll',
            'nationalityScope' => 'saudi',
            'payrollMonth' => '2026-12',
        ]);
        $rowEmployeeIds = array_column($sheet['rows'], 'employee_id');
        $this->assertEqualsCanonicalizing([$saudiB1->id, $saudiB2->id], $rowEmployeeIds);
        $this->assertNotContains($supervisorEmp->id, $rowEmployeeIds);
        $this->assertNotContains($saudiA2->id, $rowEmployeeIds);

        $savedIds = PayrollSheetService::savedRecordsInPeriod([], [$org['companyA']->id, $org['companyB']->id])->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$payrollB1->id, $payrollB2->id], $savedIds);

        $page = $this->newPayrollPage('payroll', 'all_companies');
        $this->assertSame([$org['companyB']->id], $page->getCompaniesProperty()->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$saudiB1->id, $saudiB2->id], $page->getCompanyEmployeesProperty()->pluck('id')->all());

        // Granting view_any_payroll_record adds branch A1 only (not A2).
        $supervisor->givePermissionTo('view_any_payroll_record');
        app(CompanyAuthorizationService::class)->invalidateCache($supervisor->id);

        $sheetWithPayroll = PayrollSheetService::buildSheetData([
            'filterMode' => 'all_companies',
            'operationType' => 'payroll',
            'nationalityScope' => 'saudi',
            'payrollMonth' => '2026-12',
        ]);
        $this->assertEqualsCanonicalizing([$supervisorEmp->id, $saudiB1->id, $saudiB2->id], array_column($sheetWithPayroll['rows'], 'employee_id'));
        $this->assertNotContains($saudiA2->id, array_column($sheetWithPayroll['rows'], 'employee_id'));

        $savedWithPayroll = PayrollSheetService::savedRecordsInPeriod([], [$org['companyA']->id, $org['companyB']->id])->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$payrollA1->id, $payrollB1->id, $payrollB2->id], $savedWithPayroll);
        $this->assertNotContains($payrollA2->id, $savedWithPayroll);

        // Raw pivot sync bypasses Eloquent events: verify live refusal without manual clear,
        // then simulate next request (scoped cache reset) for display queries.
        $org['layer3']->companies()->sync([]);
        $this->assertFalse(app(CompanyAuthorizationService::class)->can($supervisor, 'view_any_payroll_record', $payrollB1, fresh: true));

        app(CompanyAuthorizationService::class)->invalidateCache($supervisor->id);
        $afterRevoke = PayrollSheetService::buildSheetData([
            'filterMode' => 'all_companies',
            'operationType' => 'payroll',
            'nationalityScope' => 'saudi',
            'payrollMonth' => '2026-12',
        ]);
        $this->assertEqualsCanonicalizing([$supervisorEmp->id], array_column($afterRevoke['rows'], 'employee_id'));

        // Revoking view_any_payroll_record leaves zero records.
        $supervisor->revokePermissionTo('view_any_payroll_record');
        app(CompanyAuthorizationService::class)->invalidateCache($supervisor->id);
        $this->assertSame([], CompanyAccessScopeService::apply(PayrollRecord::query(), 'view_any_payroll_record')->pluck('id')->all());
    }

    public function test_collection_collector_selection_is_removed_and_displays_actor_employee(): void
    {
        $org = $this->createOrgFixture();
        [$supervisor] = $this->createEmployee($org['companyA'], $org['branchA1'], 'Saudi', $org['layer3'], 'Supervisor B');

        $this->actingAs($supervisor);

        $pageA = $this->newPayrollPage('collection', 'single_company');
        $pageA->selectedCompanyId = $org['companyA']->id;
        $this->assertFalse(method_exists($pageA, 'getCanSelectCollectionCollectorProperty'));
        $this->assertFalse(method_exists($pageA, 'getCollectionCollectorOptionsProperty'));
        $this->assertSame(['linked' => true, 'name' => 'Supervisor B'], $pageA->getCurrentCollectorDisplayProperty());

        $pageB = $this->newPayrollPage('collection', 'single_company');
        $pageB->selectedCompanyId = $org['companyB']->id;
        $this->assertSame(['linked' => true, 'name' => 'Supervisor B'], $pageB->getCurrentCollectorDisplayProperty());
    }

    public function test_saudi_payroll_policy_service_enforces_explicit_global_and_managed_company_rules(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser($org['companyB'], 'Owner B');
        [$supervisorB] = $this->createEmployee($org['companyA'], $org['branchA1'], 'Saudi', $org['layer3'], 'Supervisor B');

        $this->assertFalse(SaudiPayrollPolicyService::canEditGlobalDefaultDays($ownerB));
        $this->assertFalse(SaudiPayrollPolicyService::canEditGlobalDefaultDays($supervisorB));

        $ownerB->givePermissionTo('manage_settings');
        app(CompanyAuthorizationService::class)->invalidateCache($ownerB->id);
        $this->assertTrue(SaudiPayrollPolicyService::canEditGlobalDefaultDays($ownerB, fresh: true));

        $this->assertTrue(SaudiPayrollPolicyService::canManageCompanyPolicy($ownerB, $org['companyB']));
        $this->assertTrue(SaudiPayrollPolicyService::canManageCompanyPolicy($supervisorB, $org['companyB']));
        $this->assertFalse(SaudiPayrollPolicyService::canManageCompanyPolicy($supervisorB, $org['companyA']));

        // Live revocation blocks saveCompanyPolicy without manual cache clearing.
        $org['layer3']->companies()->sync([]);
        $this->expectException(AuthorizationException::class);
        SaudiPayrollPolicyService::saveCompanyPolicy($org['companyB'], true, '2026-12', $supervisorB);
    }
}
