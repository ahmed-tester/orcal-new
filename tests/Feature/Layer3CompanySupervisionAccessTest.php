<?php

namespace Tests\Feature;

use App\Enums\DepartmentScope;
use App\Enums\EmploymentType;
use App\Enums\PaymentItemCategory;
use App\Enums\UserType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Offer;
use App\Models\Owner;
use App\Models\PaymentCollectionItem;
use App\Models\Setting;
use App\Models\SupervisionShift;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyAuthorizationService;
use App\Services\Departments\DepartmentHierarchyService;
use App\Services\Financial\FinancialSurplusRefundService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Payroll\PayrollSheetService;
use App\Services\Reports\Types\EmployeesReport;
use App\Services\Reports\Types\InvoicesReport;
use App\Services\Reports\Types\UsersReport;
use App\Services\Tasks\EmployeePerformanceAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Layer3CompanySupervisionAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Layer3CompanySupervisionService::clearCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_company',
            'view_any_saudi_employee',
            'view_any_employee',
            'view_any_branch',
            'view_any_invoice',
            'view_any_treasury_transaction',
            'update_treasury_transaction',
            'view_any_leave',
            'view_any_task_assignment',
            'update_department',
            EmployeePerformanceAccessService::SUPERVISE_PERMISSION,
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    /**
     * @return array{
     *     companyA: Company,
     *     companyB: Company,
     *     companyC: Company,
     *     companyD: Company,
     *     branchA1: Branch,
     *     branchA2: Branch,
     *     branchB1: Branch,
     *     branchB2: Branch,
     *     branchC1: Branch,
     *     branchD1: Branch,
     *     layer1: Department,
     *     layer2: Department,
     *     layer3: Department,
     *     deptD: Department
     * }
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

        $layer1 = Department::create(['name' => 'إدارة التشغيل', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'قسم المتابعة', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3 = Department::create([
            'name' => 'فريق ب وج',
            'parent_id' => $layer2->id,
            'is_global' => true,
            'status' => 'active',
        ]);
        $layer3->companies()->sync([$companyB->id, $companyC->id]);

        $deptD = Department::create([
            'name' => 'قسم د',
            'parent_id' => $layer2->id,
            'company_id' => $companyD->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $deptD->companies()->sync([$companyD->id]);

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
            'deptD',
        );
    }

    private function createEmployeeWithUser(
        Company $company,
        ?Branch $branch = null,
        ?Department $department = null,
        UserType $userType = UserType::SAUDI_EMPLOYEE,
        EmploymentType $employmentType = EmploymentType::FULL_TIME,
        bool $isTemporary = false,
        string $userStatus = 'active',
        string $empStatus = 'active',
        string $nationality = 'سعودي',
    ): array {
        static $seq = 1;
        $idx = $seq++;

        $user = User::factory()->create([
            'name' => "User {$idx}",
            'email' => "user{$idx}@example.test",
            'user_type' => $userType,
            'status' => $userStatus,
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch?->id,
            'department_id' => $department?->id,
            'employment_type' => $employmentType,
            'is_temporary' => $isTemporary,
            'basic_salary' => 4000,
            'status' => $empStatus,
        ]);

        EmployeeDetail::create([
            'employee_id' => $employee->id,
            'nationality' => $nationality,
            'national_id' => str_pad((string) (1000000000 + $idx), 10, '0', STR_PAD_LEFT),
        ]);

        return [$user, $employee];
    }

    public function test_branch_restricted_layer3_supervisor_sees_all_branches_of_supervised_companies_and_blocks_out_of_scope_company(): void
    {
        $org = $this->createOrgFixture();

        [$supervisor, $supEmp] = $this->createEmployeeWithUser(
            company: $org['companyA'],
            branch: $org['branchA1'],
            department: $org['layer3'],
        );

        [, $empA1] = $this->createEmployeeWithUser($org['companyA'], $org['branchA1']);
        [, $empA2] = $this->createEmployeeWithUser($org['companyA'], $org['branchA2']);
        [, $empB1] = $this->createEmployeeWithUser($org['companyB'], $org['branchB1']);
        [, $empB2] = $this->createEmployeeWithUser($org['companyB'], $org['branchB2']);
        [, $empC1] = $this->createEmployeeWithUser($org['companyC'], $org['branchC1']);
        [, $empD1] = $this->createEmployeeWithUser($org['companyD'], $org['branchD1']);

        $invA1 = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => $org['branchA1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);
        $invA2 = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => $org['branchA2']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 200]);
        $invB1 = Invoice::create(['company_id' => $org['companyB']->id, 'branch_id' => $org['branchB1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 300]);
        $invB2 = Invoice::create(['company_id' => $org['companyB']->id, 'branch_id' => $org['branchB2']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 400]);
        $invD1 = Invoice::create(['company_id' => $org['companyD']->id, 'branch_id' => $org['branchD1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 500]);

        $offerB = Offer::create(['company_id' => $org['companyB']->id, 'subject' => 'Offer B', 'offer_date' => now()->toDateString(), 'status' => 'draft']);
        $offerD = Offer::create(['company_id' => $org['companyD']->id, 'subject' => 'Offer D', 'offer_date' => now()->toDateString(), 'status' => 'draft']);

        $txItemB = PaymentCollectionItem::create(['company_id' => $org['companyB']->id, 'main_item' => PaymentItemCategory::cases()[0], 'sub_item' => 'B Item', 'service_price' => 100]);
        $txItemD = PaymentCollectionItem::create(['company_id' => $org['companyD']->id, 'main_item' => PaymentItemCategory::cases()[0], 'sub_item' => 'D Item', 'service_price' => 100]);
        $txB = TreasuryTransaction::create(['company_id' => $org['companyB']->id, 'payment_collection_item_id' => $txItemB->id, 'transaction_type' => 'incoming', 'amount' => 150, 'balance_after' => 150, 'transaction_date' => now()->toDateString()]);
        $txD = TreasuryTransaction::create(['company_id' => $org['companyD']->id, 'payment_collection_item_id' => $txItemD->id, 'transaction_type' => 'incoming', 'amount' => 250, 'balance_after' => 250, 'transaction_date' => now()->toDateString()]);

        $leaveType = LeaveType::create(['name' => 'إجازة عادية', 'annual_balance' => 10, 'status' => 'active']);
        $leaveA1 = Leave::create(['employee_id' => $empA1->id, 'leave_type_id' => $leaveType->id, 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'days' => 1]);
        $leaveA2 = Leave::create(['employee_id' => $empA2->id, 'leave_type_id' => $leaveType->id, 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'days' => 1]);
        $leaveB2 = Leave::create(['employee_id' => $empB2->id, 'leave_type_id' => $leaveType->id, 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'days' => 1]);
        $leaveD1 = Leave::create(['employee_id' => $empD1->id, 'leave_type_id' => $leaveType->id, 'start_date' => now()->toDateString(), 'end_date' => now()->toDateString(), 'days' => 1]);

        $this->actingAs($supervisor);

        // 1. Query scoping checks
        $visibleCompanies = CompanyAccessScopeService::apply(Company::query())->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$org['companyA']->id, $org['companyB']->id, $org['companyC']->id], $visibleCompanies);
        $this->assertNotContains($org['companyD']->id, $visibleCompanies);

        $visibleBranches = CompanyAccessScopeService::apply(Branch::query())->pluck('id')->all();
        $this->assertEqualsCanonicalizing([
            $org['branchA1']->id,
            $org['branchB1']->id,
            $org['branchB2']->id,
            $org['branchC1']->id,
        ], $visibleBranches);
        $this->assertNotContains($org['branchA2']->id, $visibleBranches);
        $this->assertNotContains($org['branchD1']->id, $visibleBranches);

        $visibleEmployees = CompanyAccessScopeService::apply(Employee::query())->pluck('id')->all();
        $this->assertContains($supEmp->id, $visibleEmployees);
        $this->assertContains($empA1->id, $visibleEmployees);
        $this->assertNotContains($empA2->id, $visibleEmployees);
        $this->assertContains($empB1->id, $visibleEmployees);
        $this->assertContains($empB2->id, $visibleEmployees);
        $this->assertContains($empC1->id, $visibleEmployees);
        $this->assertNotContains($empD1->id, $visibleEmployees);

        $visibleInvoices = CompanyAccessScopeService::apply(Invoice::query())->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$invA1->id, $invB1->id, $invB2->id], $visibleInvoices);
        $this->assertNotContains($invA2->id, $visibleInvoices);
        $this->assertNotContains($invD1->id, $visibleInvoices);

        $visibleOffers = CompanyAccessScopeService::apply(Offer::query())->pluck('id')->all();
        $this->assertSame([$offerB->id], $visibleOffers);

        $visibleLeaves = CompanyAccessScopeService::apply(Leave::query())->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$leaveA1->id, $leaveB2->id], $visibleLeaves);
        $this->assertNotContains($leaveA2->id, $visibleLeaves);
        $this->assertNotContains($leaveD1->id, $visibleLeaves);

        $visibleDepts = CompanyAccessScopeService::apply(Department::query())->pluck('id')->all();
        $this->assertContains($org['layer3']->id, $visibleDepts);
        $this->assertNotContains($org['deptD']->id, $visibleDepts);

        // 2. Gate & Policy checks (allowlisted CRUD on B & C, normal perms on A, denied on D)
        $this->assertTrue(Gate::forUser($supervisor)->allows('view', $org['companyB']));
        $this->assertTrue(Gate::forUser($supervisor)->allows('update', $org['companyB']));
        $this->assertFalse(Gate::forUser($supervisor)->allows('create', Company::class));
        $this->assertFalse(Gate::forUser($supervisor)->allows('delete', $org['companyB']));

        $this->assertTrue(Gate::forUser($supervisor)->allows('update', $empB2));
        $this->assertTrue(Gate::forUser($supervisor)->allows('delete', $invB2));
        $this->assertTrue(Gate::forUser($supervisor)->allows('update', $txB));

        // Home company A without explicit permissions: denied
        $this->assertFalse(Gate::forUser($supervisor)->allows('update', $org['companyA']));
        $this->assertFalse(Gate::forUser($supervisor)->allows('update', $empA1));
        $this->assertFalse(Gate::forUser($supervisor)->allows('delete', $invA1));

        // Out-of-scope company D: completely denied
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $org['companyD']));
        $this->assertFalse(Gate::forUser($supervisor)->allows('update', $empD1));
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $invD1));
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $txD));
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $offerD));
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $leaveD1));

        // Global catalog record (company_id === null): requires explicit permission even for view (Decision #1)
        $globalCustomer = Customer::create(['name' => 'عميل عام', 'status' => 'active']);
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $globalCustomer));
        $this->assertFalse(Gate::forUser($supervisor)->allows('update', $globalCustomer));
        $this->assertFalse(Gate::forUser($supervisor)->allows('delete', $globalCustomer));

        // 3. Reports & PayrollSheetService (operation-scoped: without explicit permission in A, only supervised B & C appear)
        $reportEmployees = (new EmployeesReport)->getQuery(null, null, null, 'all', null)->pluck('id')->all();
        $this->assertContains($empB2->id, $reportEmployees);
        $this->assertNotContains($empA1->id, $reportEmployees);
        $this->assertNotContains($empA2->id, $reportEmployees);
        $this->assertNotContains($empD1->id, $reportEmployees);

        $reportInvoices = (new InvoicesReport)->getQuery(null, null, null, 'all', null)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$invB1->id, $invB2->id], $reportInvoices);

        $usersStats = (new UsersReport)->getStats();
        $this->assertSame(3, $usersStats[0]['value']); // empB1, empB2, empC1 (supervised companies only)

        // Granting explicit view_general_reports adds own branch A1 while keeping A2 and D1 excluded
        Permission::firstOrCreate(['name' => 'view_general_reports', 'guard_name' => 'web']);
        $supervisor->givePermissionTo('view_general_reports');
        app(CompanyAuthorizationService::class)->invalidateCache($supervisor->id);

        $reportEmployeesWithPerm = (new EmployeesReport)->getQuery(null, null, null, 'all', null)->pluck('id')->all();
        $this->assertContains($empB2->id, $reportEmployeesWithPerm);
        $this->assertContains($empA1->id, $reportEmployeesWithPerm);
        $this->assertNotContains($empA2->id, $reportEmployeesWithPerm);
        $this->assertNotContains($empD1->id, $reportEmployeesWithPerm);

        $reportInvoicesWithPerm = (new InvoicesReport)->getQuery(null, null, null, 'all', null)->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$invA1->id, $invB1->id, $invB2->id], $reportInvoicesWithPerm);

        $supervisor->revokePermissionTo('view_general_reports');
        app(CompanyAuthorizationService::class)->invalidateCache($supervisor->id);

        $sheetB = PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $org['companyB']->id,
            'nationalityScope' => 'saudi',
            'payrollMonth' => now()->format('Y-m'),
        ]);
        $sheetBIds = collect($sheetB['rows'])
            ->concat($sheetB['skippedEmployees'])
            ->pluck('employee_id')
            ->all();
        $this->assertEqualsCanonicalizing([$empB1->id, $empB2->id], $sheetBIds);

        $sheetD = PayrollSheetService::buildSheetData([
            'filterMode' => 'single_company',
            'selectedCompanyId' => $org['companyD']->id,
            'nationalityScope' => 'saudi',
            'payrollMonth' => now()->format('Y-m'),
        ]);
        $this->assertSame([], $sheetD['rows']);
        $this->assertSame([], $sheetD['skippedEmployees']);

        // 4. Print route isolation (B allowed, D returns 403)
        $this->get(route('companies.print', $org['companyB']))->assertOk();
        $this->get(route('companies.print', $org['companyD']))->assertForbidden();
        $this->get(route('invoices.print', $invB2))->assertOk();
        $this->get(route('invoices.print', $invD1))->assertForbidden();
        $this->get(route('treasury.voucher.print', $txB))->assertOk();
        $this->get(route('treasury.voucher.print', $txD))->assertForbidden();
        $this->get(route('leaves.print', $leaveB2))->assertOk();
        $this->get(route('leaves.print', $leaveD1))->assertForbidden();
    }

    public function test_empty_scope_in_payroll_sheet_and_reports_returns_zero_records(): void
    {
        $org = $this->createOrgFixture();
        $this->createEmployeeWithUser($org['companyB'], $org['branchB1']);

        $isolatedUser = User::factory()->create([
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        $this->actingAs($isolatedUser);

        $sheet = PayrollSheetService::buildSheetData([
            'filterMode' => 'all_companies',
            'nationalityScope' => 'saudi',
            'payrollMonth' => now()->format('Y-m'),
        ]);
        $this->assertSame([], $sheet['rows']);
        $this->assertSame(0, (new EmployeesReport)->getQuery(null, null, null, 'all', null)->count());
    }

    public function test_mixed_layer3_department_and_revocation_rules(): void
    {
        $org = $this->createOrgFixture();

        [$saudiUser, $saudiEmp] = $this->createEmployeeWithUser($org['companyA'], $org['branchA1'], $org['layer3']);
        [$foreignUser] = $this->createEmployeeWithUser(
            $org['companyA'],
            $org['branchA1'],
            $org['layer3'],
            UserType::FOREIGN_EMPLOYEE,
            EmploymentType::FULL_TIME,
            false,
            'active',
            'active',
            'مصري',
        );
        [$tempSaudiUser] = $this->createEmployeeWithUser(
            $org['companyA'],
            $org['branchA1'],
            $org['layer3'],
            UserType::SAUDI_EMPLOYEE,
            EmploymentType::TEMPORARY,
            true,
        );
        [$layer2User] = $this->createEmployeeWithUser($org['companyA'], $org['branchA1'], $org['layer2']);

        $this->assertSame([$org['companyB']->id, $org['companyC']->id], Layer3CompanySupervisionService::getSupervisedCompanyIds($saudiUser));
        $this->assertSame([], Layer3CompanySupervisionService::getSupervisedCompanyIds($foreignUser));
        $this->assertSame([], Layer3CompanySupervisionService::getSupervisedCompanyIds($tempSaudiUser));
        $this->assertSame([], Layer3CompanySupervisionService::getSupervisedCompanyIds($layer2User));

        // Deactivate employee -> immediate revocation after observer save
        $saudiEmp->update(['status' => 'inactive']);
        $this->assertSame([], Layer3CompanySupervisionService::getSupervisedCompanyIds($saudiUser->fresh()));

        // Reactivate employee, then soft-delete Layer 3 department (after detaching employee so observer allows delete) -> immediate revocation
        $saudiEmp->update(['status' => 'active']);
        $this->assertSame([$org['companyB']->id, $org['companyC']->id], Layer3CompanySupervisionService::getSupervisedCompanyIds($saudiUser->fresh()));

        Department::withoutEvents(fn () => $org['layer3']->delete());
        Layer3CompanySupervisionService::clearCache();
        $this->assertSame([], Layer3CompanySupervisionService::getSupervisedCompanyIds($saudiUser->fresh()));
    }

    public function test_hard_deny_excluded_models_explicit_permissions_and_self_escalation_guards(): void
    {
        $org = $this->createOrgFixture();
        [$supervisor, $supEmp] = $this->createEmployeeWithUser($org['companyA'], $org['branchA1'], $org['layer3']);
        [, $otherEmp] = $this->createEmployeeWithUser($org['companyB'], $org['branchB1']);

        $txItemB = PaymentCollectionItem::create(['company_id' => $org['companyB']->id, 'main_item' => PaymentItemCategory::cases()[0], 'sub_item' => 'Item', 'service_price' => 100]);
        $txB = TreasuryTransaction::create(['company_id' => $org['companyB']->id, 'payment_collection_item_id' => $txItemB->id, 'transaction_type' => 'incoming', 'amount' => 100, 'balance_after' => 100, 'transaction_date' => now()->toDateString()]);
        $refundTx = TreasuryTransaction::create([
            'company_id' => $org['companyB']->id,
            'payment_collection_item_id' => $txItemB->id,
            'transaction_type' => 'outgoing',
            'amount' => 50,
            'balance_after' => 50,
            'transaction_date' => now()->toDateString(),
            'metadata' => ['source' => FinancialSurplusRefundService::TREASURY_SOURCE],
        ]);

        $renewalInvoice = Invoice::create([
            'company_id' => $org['companyB']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 100,
            'metadata' => ['document_purpose' => Invoice::PURPOSE_RENEWAL_EXPENSE],
        ]);
        $renewalTask = UnifiedDeficiencyTask::create([
            'company_id' => $org['companyB']->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'تجديد سجل',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY,
            'metadata' => ['document_type' => 'commercial_registration', 'cycle_expiry_date' => '2026-12-31'],
        ]);

        $role = Role::create(['name' => 'Test Role', 'guard_name' => 'web']);
        $setting = Setting::create(['key' => 'test_setting', 'value' => '1']);
        $realOwnerUser = User::factory()->create(['user_type' => UserType::OWNER, 'status' => 'active']);
        $owner = Owner::create(['user_id' => $realOwnerUser->id, 'company_id' => $org['companyA']->id, 'name' => 'Owner A', 'ownership_percentage' => 10]);

        $this->actingAs($supervisor);

        // Plain string special permissions NEVER granted by Layer 3 supervision
        $this->assertFalse(Gate::forUser($supervisor)->allows('update_treasury_transaction'));
        $this->assertFalse(Gate::forUser($supervisor)->allows(EmployeePerformanceAccessService::SUPERVISE_PERMISSION));
        $this->assertFalse(DocumentRenewalAccessService::canApproveTreasury($supervisor, $renewalTask));
        $this->assertFalse(EmployeePerformanceAccessService::isSupervisor($supervisor));

        // Hard-deny policy invariants
        $this->assertFalse(Gate::forUser($supervisor)->allows('delete', $txB));
        $this->assertFalse(Gate::forUser($supervisor)->allows('deleteAny', TreasuryTransaction::class));
        $this->assertFalse(Gate::forUser($supervisor)->allows('update', $refundTx));
        $this->assertFalse(Gate::forUser($supervisor)->allows('update', $renewalInvoice));
        $this->assertFalse(Gate::forUser($supervisor)->allows('delete', $renewalInvoice));

        // Excluded models never delegated
        $this->assertFalse(Gate::forUser($supervisor)->allows('create', Department::class));
        $this->assertFalse(Gate::forUser($supervisor)->allows('update', $org['layer3']));
        $this->assertFalse(Gate::forUser($supervisor)->allows('delete', $org['layer3']));
        $this->assertFalse(Gate::forUser($supervisor)->allows('view', $role));
        $this->assertFalse(Gate::forUser($supervisor)->allows('update', $setting));
        $this->assertFalse(Gate::forUser($supervisor)->allows('delete', $owner));

        // Self-escalation guard: supervisor cannot change own department_id
        try {
            $supEmp->update(['department_id' => $org['deptD']->id]);
            $this->fail('Supervisor must not be able to change their own department_id.');
        } catch (AuthorizationException) {
            $this->assertSame($org['layer3']->id, $supEmp->fresh()->department_id);
        }

        // Cannot assign another employee into Layer 3 without explicit HR/dept permission
        try {
            $otherEmp->update(['department_id' => $org['layer3']->id]);
            $this->fail('Supervisor without HR/dept permission must not assign others into Layer 3.');
        } catch (AuthorizationException) {
            $this->assertNull($otherEmp->fresh()->department_id);
        }

        // Even with update_department, cannot expand own department's companies
        $supervisor->givePermissionTo('update_department');
        try {
            DepartmentHierarchyService::save(
                ['name' => $org['layer3']->name, 'parent_id' => $org['layer2']->id],
                $org['layer3'],
                DepartmentScope::SHARED,
                [$org['companyB']->id, $org['companyC']->id, $org['companyA']->id]
            );
            $this->fail('Supervisor must not expand companies of their own department.');
        } catch (AuthorizationException) {
            $this->assertEqualsCanonicalizing(
                [$org['companyB']->id, $org['companyC']->id],
                $org['layer3']->fresh()->getAssignedCompanyIds()
            );
        }
    }

    public function test_dual_role_employee_keeps_all_of_supervised_company_b_and_shift_scope_on_company_a(): void
    {
        $org = $this->createOrgFixture();

        [$dualUser, $dualEmp] = $this->createEmployeeWithUser($org['companyA'], $org['branchA1'], $org['layer3']);
        $dualUser->givePermissionTo([
            EmployeePerformanceAccessService::SUPERVISE_PERMISSION,
            'view_any_task_assignment',
        ]);

        [, $teamMemberA] = $this->createEmployeeWithUser($org['companyA'], $org['branchA1']);
        [, $nonTeamMemberA] = $this->createEmployeeWithUser($org['companyA'], $org['branchA1']);
        [, $empB2] = $this->createEmployeeWithUser($org['companyB'], $org['branchB2']);

        SupervisionShift::create([
            'title' => 'مناوبة أ',
            'type' => 'shift',
            'company_id' => $org['companyA']->id,
            'supervisor_id' => $dualEmp->id,
            'assigned_employees' => [$teamMemberA->id],
            'start_date' => today()->subDay()->toDateString(),
            'end_date' => today()->addDay()->toDateString(),
            'status' => 'active',
        ]);

        $this->actingAs($dualUser);

        $this->assertTrue(EmployeePerformanceAccessService::isSupervisor($dualUser));
        $this->assertTrue(EmployeePerformanceAccessService::canViewEmployeeRecord($dualUser, $empB2));
        $this->assertTrue(EmployeePerformanceAccessService::canViewEmployeeRecord($dualUser, $teamMemberA));
        $this->assertFalse(EmployeePerformanceAccessService::canViewEmployeeRecord($dualUser, $nonTeamMemberA));
    }

    public function test_audit_preview_performs_zero_writes_and_reports_accurate_counts(): void
    {
        $org = $this->createOrgFixture();

        $this->createEmployeeWithUser($org['companyA'], $org['branchA1'], $org['layer3']);
        $this->createEmployeeWithUser($org['companyA'], $org['branchA1'], $org['layer3'], UserType::FOREIGN_EMPLOYEE, EmploymentType::FULL_TIME, false, 'active', 'active', 'مصري');

        UnifiedDeficiencyTask::create([
            'company_id' => $org['companyB']->id,
            'deficiency_type' => UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL,
            'title' => 'تجديد سجل ب',
            'status' => UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            'metadata' => ['document_type' => 'commercial_registration', 'cycle_expiry_date' => '2026-12-31'],
        ]);

        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            $sql = ltrim(strtoupper($query->sql));
            if (str_starts_with($sql, 'INSERT') || str_starts_with($sql, 'UPDATE') || str_starts_with($sql, 'DELETE')) {
                $writes++;
            }
        });

        $preview = Layer3CompanySupervisionService::buildAuditPreview();

        $this->assertSame(0, $writes);
        $this->assertSame(2, $preview['totals']['departments_count']); // layer3 + deptD
        $this->assertSame(1, $preview['totals']['eligible_supervisors_count']);
        $this->assertSame(1, $preview['totals']['ineligible_members_count']);
        $this->assertSame(3, $preview['totals']['covered_companies_count']); // B, C, D
        $this->assertSame(2, $preview['totals']['missing_layer1_manager_departments_count']);
        $this->assertSame(1, $preview['totals']['open_renewal_requests_count']);
        $this->assertSame(1, $preview['totals']['overlapping_open_renewal_requests_count']);
    }
}
