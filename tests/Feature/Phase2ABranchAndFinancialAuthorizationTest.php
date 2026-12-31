<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentItemCategory;
use App\Enums\TreasuryTransactionType;
use App\Enums\UserType;
use App\Filament\Resources\Branches\Pages\CreateBranch;
use App\Filament\Resources\Branches\Pages\EditBranch;
use App\Filament\Resources\Branches\Schemas\BranchForm;
use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\FinancialReceipt;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\PaymentCollectionItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\InvoiceReceiptConnector;
use App\Services\Financial\PayrollCollectionReceiptConnector;
use App\Services\Payroll\PayrollDisbursementService;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Phase2ABranchAndFinancialAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'view_any_branch',
            'create_branch',
            'update_branch',
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'disburse_payroll_salary',
            'reverse_financial_transaction',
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
        $branchD1 = Branch::create(['company_id' => $companyD->id, 'name' => 'Branch D1', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'Group Mgmt', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'General Mgmt', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3 = Department::create(['name' => 'Supervision B', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3->companies()->sync([$companyB->id]);

        return compact(
            'companyA',
            'companyB',
            'companyD',
            'branchA1',
            'branchA2',
            'branchB1',
            'branchB2',
            'branchD1',
            'layer1',
            'layer2',
            'layer3',
        );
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

    private function createSaudiEmployee(
        Company $company,
        Branch $branch,
        ?Department $department = null,
        string $name = 'Employee',
    ): array {
        $user = User::create([
            'name' => $name,
            'email' => Str::slug($name).'-'.Str::random(6).'@test.local',
            'password' => bcrypt('password'),
            'user_type' => UserType::SAUDI_EMPLOYEE,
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
            'nationality' => 'Saudi',
        ]);

        return [$user, $employee];
    }

    private function invokeCreateBranchMutate(User $user, array $data): array
    {
        $this->actingAs($user);
        $page = new CreateBranch;
        $method = new \ReflectionMethod($page, 'mutateFormDataBeforeCreate');

        return $method->invoke($page, $data);
    }

    private function invokeEditBranchMutate(User $user, Branch $record, array $data): array
    {
        $this->actingAs($user);
        $page = new EditBranch;
        $page->record = $record;
        $method = new \ReflectionMethod($page, 'mutateFormDataBeforeSave');

        return $method->invoke($page, $data);
    }

    private function assertThrowsAuthorization(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected AuthorizationException was not thrown.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_owner_can_create_and_update_branch_in_owned_company_only(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser($org['companyB'], 'Owner B');

        $created = $this->invokeCreateBranchMutate($ownerB, [
            'company_id' => $org['companyB']->id,
            'name' => 'New B',
        ]);
        $this->assertSame($org['companyB']->id, $created['company_id']);

        $updated = $this->invokeEditBranchMutate($ownerB, $org['branchB1'], [
            'company_id' => $org['companyB']->id,
            'name' => 'Renamed B1',
        ]);
        $this->assertSame('Renamed B1', $updated['name']);

        $this->assertThrowsAuthorization(fn () => $this->invokeCreateBranchMutate($ownerB, [
            'company_id' => $org['companyA']->id,
            'name' => 'Unauthorized A',
        ]));

        $this->assertThrowsAuthorization(fn () => $this->invokeEditBranchMutate($ownerB, $org['branchB1'], [
            'company_id' => $org['companyD']->id,
            'name' => 'Move To D',
        ]));
    }

    public function test_layer3_supervisor_matches_owner_for_branch_save_scoping_and_live_revocation(): void
    {
        $org = $this->createOrgFixture();
        [$supervisorB] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');

        $this->actingAs($supervisorB);
        $createOptionsQuery = Company::query();
        BranchForm::scopeCompanyOptions($createOptionsQuery, null);
        $this->assertSame([$org['companyB']->id], $createOptionsQuery->pluck('id')->all());

        $editOptionsQuery = Company::query();
        BranchForm::scopeCompanyOptions($editOptionsQuery, $org['branchB1']);
        $this->assertSame([$org['companyB']->id], $editOptionsQuery->pluck('id')->all());

        $this->invokeCreateBranchMutate($supervisorB, [
            'company_id' => $org['companyB']->id,
            'name' => 'Branch B3',
        ]);
        $this->invokeEditBranchMutate($supervisorB, $org['branchB2'], [
            'company_id' => $org['companyB']->id,
            'name' => 'Branch B2 Updated',
        ]);

        $this->assertThrowsAuthorization(fn () => $this->invokeCreateBranchMutate($supervisorB, [
            'company_id' => $org['companyA']->id,
            'name' => 'Forbidden A',
        ]));
        $this->assertThrowsAuthorization(fn () => $this->invokeEditBranchMutate($supervisorB, $org['branchB1'], [
            'company_id' => $org['companyD']->id,
            'name' => 'Forbidden Move D',
        ]));

        // Live revocation via raw pivot sync without manual cache clearing.
        $org['layer3']->companies()->sync([]);

        $this->assertThrowsAuthorization(fn () => $this->invokeEditBranchMutate($supervisorB, $org['branchB1'], [
            'company_id' => $org['companyB']->id,
            'name' => 'After Revoke',
        ]));
    }

    public function test_branch_restricted_staff_with_direct_or_role_permission_is_scoped_to_own_branch(): void
    {
        $org = $this->createOrgFixture();
        [$directStaff] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Direct Staff');
        $directStaff->givePermissionTo(['create_branch', 'update_branch']);

        [$roleStaff] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Role Staff');
        $role = Role::firstOrCreate(['name' => 'branch_editor_test', 'guard_name' => 'web']);
        $role->syncPermissions(['create_branch', 'update_branch']);
        $roleStaff->assignRole($role);

        foreach ([$directStaff, $roleStaff] as $staff) {
            $this->invokeCreateBranchMutate($staff, [
                'company_id' => $org['companyA']->id,
                'name' => 'New A',
            ]);
            $this->invokeEditBranchMutate($staff, $org['branchA1'], [
                'company_id' => $org['companyA']->id,
                'name' => 'Update A1',
            ]);

            $this->assertThrowsAuthorization(fn () => $this->invokeEditBranchMutate($staff, $org['branchA2'], [
                'company_id' => $org['companyA']->id,
                'name' => 'Forbidden A2',
            ]));
            $this->assertThrowsAuthorization(fn () => $this->invokeEditBranchMutate($staff, $org['branchA1'], [
                'company_id' => $org['companyD']->id,
                'name' => 'Forbidden Move D',
            ]));
        }
    }

    public function test_branch_restricted_staff_passes_financial_authorization_in_own_branch_and_fails_in_other_branch(): void
    {
        $org = $this->createOrgFixture();
        [$staff, $staffEmployee] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Cashier A1');
        [$otherEmp] = $this->createSaudiEmployee($org['companyA'], $org['branchA2'], null, 'Employee A2');
        $staff->givePermissionTo([
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'disburse_payroll_salary',
        ]);

        // Invoice connector
        $invoiceA1 = Invoice::create([
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA1']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 100,
        ]);
        $invoiceA2 = Invoice::create([
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA2']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 100,
        ]);

        $invoiceConnector = new InvoiceReceiptConnector;
        $this->assertSame($staff->id, $invoiceConnector->authorize($invoiceA1, 'record', $staff)->id);
        $this->assertThrowsAuthorization(fn () => $invoiceConnector->authorize($invoiceA2, 'record', $staff));

        // Payroll collection & disbursement use branch_id_snapshot even if employee later moves to A2.
        $payrollA1 = PayrollRecord::create([
            'company_id' => $org['companyA']->id,
            'employee_id' => $otherEmp->id,
            'operation_type' => 'collection',
            'payroll_month' => now()->startOfMonth()->toDateString(),
            'record_date' => now()->toDateString(),
            'net_amount' => 200,
            'metadata' => ['branch_id_snapshot' => $org['branchA1']->id],
        ]);
        $payrollA2 = PayrollRecord::create([
            'company_id' => $org['companyA']->id,
            'employee_id' => $otherEmp->id,
            'operation_type' => 'payroll',
            'payroll_month' => now()->startOfMonth()->toDateString(),
            'record_date' => now()->toDateString(),
            'net_amount' => 200,
            'metadata' => ['branch_id_snapshot' => $org['branchA2']->id],
        ]);

        $payrollConnector = new PayrollCollectionReceiptConnector;
        $this->assertSame($staff->id, $payrollConnector->authorize($payrollA1, 'record', $staff)->id);
        $this->assertThrowsAuthorization(fn () => $payrollConnector->authorize($payrollA2, 'record', $staff));

        $this->assertSame($staff->id, PayrollDisbursementService::authorize($payrollA1, 'disburse_payroll_salary', $staff)->id);
        $this->assertThrowsAuthorization(fn () => PayrollDisbursementService::authorize($payrollA2, 'disburse_payroll_salary', $staff));

        // ServiceTransaction via employee->branch_id or executor->branch_id when employee_id is null.
        $txViaExecutorA1 = ServiceTransaction::create([
            'company_id' => $org['companyA']->id,
            'employee_id' => null,
            'executed_by' => $staffEmployee->id,
            'transaction_date' => now()->toDateString(),
            'total_amount' => 150,
        ]);
        $txA2 = ServiceTransaction::create([
            'company_id' => $org['companyA']->id,
            'employee_id' => $otherEmp->id,
            'transaction_date' => now()->toDateString(),
            'total_amount' => 150,
        ]);

        $this->assertSame($staff->id, ServiceFinancialWorkflowService::authorize($txViaExecutorA1, 'record_service_receipt', $staff)->id);
        $this->assertThrowsAuthorization(fn () => ServiceFinancialWorkflowService::authorize($txA2, 'record_service_receipt', $staff));

        // Cash handover: own branch succeeds, other branch & mixed batch rejected without creating records.
        $receiptA1 = FinancialReceipt::create([
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA1']->id,
            'source_type' => FinancialReceipt::SOURCE_INVOICE,
            'source_id' => $invoiceA1->id,
            'request_key' => 'rcp-a1-'.Str::random(6),
            'collector_employee_id' => $staffEmployee->id,
            'amount' => 100,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'status' => FinancialReceiptStatus::CONFIRMED->value,
        ]);
        $receiptA2 = FinancialReceipt::create([
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA2']->id,
            'source_type' => FinancialReceipt::SOURCE_INVOICE,
            'source_id' => $invoiceA2->id,
            'request_key' => 'rcp-a2-'.Str::random(6),
            'collector_employee_id' => $staffEmployee->id,
            'amount' => 100,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'status' => FinancialReceiptStatus::CONFIRMED->value,
        ]);

        $handoverCountBefore = CashHandover::count();
        $this->assertThrowsAuthorization(fn () => CashHandoverService::request(
            [$receiptA1->id => 50, $receiptA2->id => 50],
            ['request_key' => 'hnd-mixed-'.Str::random(6)],
            $staff,
        ));
        $this->assertSame($handoverCountBefore, CashHandover::count());

        $handoverA1 = CashHandoverService::request(
            [$receiptA1->id => 50],
            ['request_key' => 'hnd-a1-'.Str::random(6)],
            $staff,
        );
        $this->assertSame($handoverCountBefore + 1, CashHandover::count());
        $this->assertSame($staff->id, CashHandoverService::authorizeHandover($handoverA1, 'confirm_cash_handover', $staff)->id);

        $handoverA2 = CashHandover::create([
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA2']->id,
            'request_key' => 'hnd-a2-'.Str::random(6),
            'collector_employee_id' => $staffEmployee->id,
            'total_requested_amount' => 50,
            'total_confirmed_amount' => 50,
            'status' => FinancialHandoverStatus::CONFIRMED->value,
        ]);
        $this->assertThrowsAuthorization(fn () => CashHandoverService::authorizeHandover($handoverA2, 'confirm_cash_handover', $staff));

        $itemA = PaymentCollectionItem::create([
            'company_id' => $org['companyA']->id,
            'main_item' => PaymentItemCategory::SERVICES,
            'sub_item' => 'Handover Test',
            'service_price' => 50,
        ]);

        $treasuryA2 = TreasuryTransaction::create([
            'company_id' => $org['companyA']->id,
            'payment_collection_item_id' => $itemA->id,
            'transaction_type' => TreasuryTransactionType::INCOMING->value,
            'amount' => 50,
            'transaction_date' => now()->toDateString(),
        ]);
        $this->assertThrowsAuthorization(fn () => CashHandoverService::linkExisting($handoverA2, $treasuryA2, $staff));
    }

    public function test_layer3_supervisor_and_owner_have_full_branch_parity_across_financial_connectors(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser($org['companyB'], 'Owner B');
        [$supervisorB] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');
        [, $empB2] = $this->createSaudiEmployee($org['companyB'], $org['branchB2'], null, 'Emp B2');

        $invoiceB2 = Invoice::create([
            'company_id' => $org['companyB']->id,
            'branch_id' => $org['branchB2']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 300,
        ]);
        $invoiceA1 = Invoice::create([
            'company_id' => $org['companyA']->id,
            'branch_id' => $org['branchA1']->id,
            'issue_date' => now()->toDateString(),
            'total_amount' => 300,
        ]);
        $payrollB2 = PayrollRecord::create([
            'company_id' => $org['companyB']->id,
            'employee_id' => $empB2->id,
            'operation_type' => 'payroll',
            'payroll_month' => now()->startOfMonth()->toDateString(),
            'record_date' => now()->toDateString(),
            'net_amount' => 500,
            'metadata' => ['branch_id_snapshot' => $org['branchB2']->id],
        ]);
        $txB2 = ServiceTransaction::create([
            'company_id' => $org['companyB']->id,
            'employee_id' => $empB2->id,
            'transaction_date' => now()->toDateString(),
            'total_amount' => 250,
        ]);
        $handoverB2 = CashHandover::create([
            'company_id' => $org['companyB']->id,
            'branch_id' => $org['branchB2']->id,
            'request_key' => 'hnd-b2-'.Str::random(6),
            'collector_employee_id' => $empB2->id,
            'total_requested_amount' => 100,
            'total_confirmed_amount' => 100,
            'status' => FinancialHandoverStatus::CONFIRMED->value,
        ]);

        $invoiceConnector = new InvoiceReceiptConnector;
        $payrollConnector = new PayrollCollectionReceiptConnector;

        foreach ([$ownerB, $supervisorB] as $actor) {
            $this->assertSame($actor->id, $invoiceConnector->authorize($invoiceB2, 'record', $actor)->id);
            $this->assertSame($actor->id, $payrollConnector->authorize($payrollB2, 'record', $actor)->id);
            $this->assertSame($actor->id, PayrollDisbursementService::authorize($payrollB2, 'disburse_payroll_salary', $actor)->id);
            $this->assertSame($actor->id, ServiceFinancialWorkflowService::authorize($txB2, 'record_service_receipt', $actor)->id);
            $this->assertSame($actor->id, CashHandoverService::authorizeHandover($handoverB2, 'confirm_cash_handover', $actor)->id);

            $this->assertThrowsAuthorization(fn () => $invoiceConnector->authorize($invoiceA1, 'record', $actor));
        }
    }
}
