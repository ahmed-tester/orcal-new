<?php

namespace Tests\Feature;

use App\Enums\EmploymentType;
use App\Enums\FinancialHandoverStatus;
use App\Enums\UserType;
use App\Filament\Components\ApprovalActions;
use App\Filament\Components\CashHandoverActions;
use App\Filament\Components\InvoiceFinancialActions;
use App\Filament\Components\PayrollFinancialActions;
use App\Filament\Components\ServiceFinancialActions;
use App\Filament\Components\UnifiedOperationsActions;
use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeDetail;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Payroll\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\UnifiedBatchDeposit;
use App\Models\UnifiedSuspenseAmount;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\Treasury\TreasuryCustodyService;
use App\Services\Operations\OperationsSettlementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class Phase2CFinancialActionsAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(CompanyAuthorizationService::class)->invalidateCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'reverse_financial_transaction',
            'disburse_payroll_salary',
            'resolve_deficiency_task',
            'escalate_service_transaction',
            'resolve_service_escalation',
            'manage_batch_deposits',
            'manage_suspense_amounts',
            'approve_debt_collection',
            'approve_installment_payment',
            'approve_service_transaction',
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

        $branchA1 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A1', 'status' => 'active']);
        $branchA2 = Branch::create(['company_id' => $companyA->id, 'name' => 'Branch A2', 'status' => 'active']);
        $branchB2 = Branch::create(['company_id' => $companyB->id, 'name' => 'Branch B2', 'status' => 'active']);

        $layer1 = Department::create(['name' => 'Group Mgmt', 'is_global' => true, 'status' => 'active']);
        $layer2 = Department::create(['name' => 'General Mgmt', 'parent_id' => $layer1->id, 'is_global' => true, 'status' => 'active']);
        $layer3 = Department::create(['name' => 'Supervision B', 'parent_id' => $layer2->id, 'is_global' => true, 'status' => 'active']);
        $layer3->companies()->sync([$companyB->id]);

        return compact('companyA', 'companyB', 'branchA1', 'branchA2', 'branchB2', 'layer1', 'layer2', 'layer3');
    }

    /**
     * @return array{0: User, 1: Employee}
     */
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

    private function callStatic(string $class, string $method, mixed ...$args): mixed
    {
        $reflection = new \ReflectionMethod($class, $method);

        return $reflection->invoke(null, ...$args);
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

    public function test_invoice_payroll_and_service_financial_action_helpers_respect_record_context(): void
    {
        $org = $this->createOrgFixture();
        $ownerB = $this->createOwnerUser($org['companyB']);
        [$supervisorB] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');
        [$staffDirect, $empA1] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Staff A1 Direct');
        [$staffRole] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Staff A1 Role');
        [, $empA2] = $this->createSaudiEmployee($org['companyA'], $org['branchA2'], null, 'Emp A2');
        [, $empB2] = $this->createSaudiEmployee($org['companyB'], $org['branchB2'], null, 'Emp B2');

        $staffDirect->givePermissionTo('record_service_receipt');
        $role = Role::firstOrCreate(['name' => 'receipt_clerk_test', 'guard_name' => 'web']);
        $role->syncPermissions(['record_service_receipt']);
        $staffRole->assignRole($role);

        $invoiceA1 = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => $org['branchA1']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);
        $invoiceA2 = Invoice::create(['company_id' => $org['companyA']->id, 'branch_id' => $org['branchA2']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);
        $invoiceB2 = Invoice::create(['company_id' => $org['companyB']->id, 'branch_id' => $org['branchB2']->id, 'issue_date' => now()->toDateString(), 'total_amount' => 100]);

        $payrollA1 = PayrollRecord::create([
            'company_id' => $org['companyA']->id, 'employee_id' => $empA1->id, 'operation_type' => 'collection',
            'payroll_month' => '2026-12-01', 'record_date' => '2026-12-01', 'net_amount' => 100,
        ]);
        $payrollA2 = PayrollRecord::create([
            'company_id' => $org['companyA']->id, 'employee_id' => $empA2->id, 'operation_type' => 'collection',
            'payroll_month' => '2026-12-01', 'record_date' => '2026-12-01', 'net_amount' => 100,
        ]);
        $payrollB2 = PayrollRecord::create([
            'company_id' => $org['companyB']->id, 'employee_id' => $empB2->id, 'operation_type' => 'collection',
            'payroll_month' => '2026-12-01', 'record_date' => '2026-12-01', 'net_amount' => 100,
        ]);

        $txA1 = ServiceTransaction::create([
            'company_id' => $org['companyA']->id, 'employee_id' => $empA1->id, 'transaction_date' => now()->toDateString(),
            'total_amount' => 100, 'metadata' => ['financial_workflow_version' => 1],
        ]);
        $txA2 = ServiceTransaction::create([
            'company_id' => $org['companyA']->id, 'employee_id' => $empA2->id, 'transaction_date' => now()->toDateString(),
            'total_amount' => 100, 'metadata' => ['financial_workflow_version' => 1],
        ]);
        $txB2 = ServiceTransaction::create([
            'company_id' => $org['companyB']->id, 'employee_id' => $empB2->id, 'transaction_date' => now()->toDateString(),
            'total_amount' => 100, 'metadata' => ['financial_workflow_version' => 1],
        ]);

        // Owner and Layer 3 supervisor parity on B, denied on A.
        foreach ([$ownerB, $supervisorB] as $manager) {
            $this->actingAs($manager);
            $this->assertTrue($this->callStatic(InvoiceFinancialActions::class, 'canPerform', $invoiceB2, 'record_service_receipt'));
            $this->assertFalse($this->callStatic(InvoiceFinancialActions::class, 'canPerform', $invoiceA1, 'record_service_receipt'));
            $this->assertTrue($this->callStatic(PayrollFinancialActions::class, 'canPerform', $payrollB2, 'confirm_service_receipt'));
            $this->assertFalse($this->callStatic(PayrollFinancialActions::class, 'canPerform', $payrollA1, 'confirm_service_receipt'));
            $this->assertTrue($this->callStatic(ServiceFinancialActions::class, 'visible', $txB2, 'record_service_receipt'));
            $this->assertFalse($this->callStatic(ServiceFinancialActions::class, 'visible', $txA1, 'record_service_receipt'));
        }

        // Branch-restricted staff (direct and role permission): A1 allowed, A2 and B2 denied.
        foreach ([$staffDirect, $staffRole] as $staff) {
            $this->actingAs($staff);
            $this->assertTrue($this->callStatic(InvoiceFinancialActions::class, 'canPerform', $invoiceA1, 'record_service_receipt'));
            $this->assertFalse($this->callStatic(InvoiceFinancialActions::class, 'canPerform', $invoiceA2, 'record_service_receipt'));
            $this->assertFalse($this->callStatic(InvoiceFinancialActions::class, 'canPerform', $invoiceB2, 'record_service_receipt'));
            $this->assertTrue($this->callStatic(PayrollFinancialActions::class, 'canPerform', $payrollA1, 'record_service_receipt'));
            $this->assertFalse($this->callStatic(PayrollFinancialActions::class, 'canPerform', $payrollA2, 'record_service_receipt'));
            $this->assertTrue($this->callStatic(ServiceFinancialActions::class, 'visible', $txA1, 'record_service_receipt'));
            $this->assertFalse($this->callStatic(ServiceFinancialActions::class, 'visible', $txA2, 'record_service_receipt'));
        }
    }

    public function test_approval_handover_and_unified_actions_enforce_company_context_and_live_auth(): void
    {
        $org = $this->createOrgFixture();
        [$supervisorB] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');
        [, $empA1] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Emp A1');
        [, $empB2] = $this->createSaudiEmployee($org['companyB'], $org['branchB2'], null, 'Emp B2');

        $txA1 = ServiceTransaction::create(['company_id' => $org['companyA']->id, 'employee_id' => $empA1->id, 'transaction_date' => now()->toDateString(), 'total_amount' => 100]);
        $txB2 = ServiceTransaction::create(['company_id' => $org['companyB']->id, 'employee_id' => $empB2->id, 'transaction_date' => now()->toDateString(), 'total_amount' => 100]);

        $handoverA1 = CashHandover::create([
            'company_id' => $org['companyA']->id, 'branch_id' => $org['branchA1']->id,
            'request_key' => 'h-a1-'.Str::random(5), 'collector_employee_id' => $empA1->id,
            'total_requested_amount' => 50, 'status' => FinancialHandoverStatus::SUBMITTED->value,
        ]);
        $handoverB2 = CashHandover::create([
            'company_id' => $org['companyB']->id, 'branch_id' => $org['branchB2']->id,
            'request_key' => 'h-b2-'.Str::random(5), 'collector_employee_id' => $empB2->id,
            'total_requested_amount' => 50, 'status' => FinancialHandoverStatus::SUBMITTED->value,
        ]);

        $this->actingAs($supervisorB);

        // ApprovalActions
        $this->assertTrue($this->callStatic(ApprovalActions::class, 'canAuthorize', $txB2, 'approve_service_transaction'));
        $this->assertFalse($this->callStatic(ApprovalActions::class, 'canAuthorize', $txA1, 'approve_service_transaction'));
        $this->assertThrowsAuthorization(fn () => $this->callStatic(ApprovalActions::class, 'authorizeLive', $txA1, 'approve_service_transaction'));

        // CashHandoverActions
        $this->assertTrue($this->callStatic(CashHandoverActions::class, 'canConfirmAnyHandover'));
        $visibleHandovers = $this->callStatic(CashHandoverActions::class, 'confirmableSubmittedHandoversQuery')->pluck('id')->all();
        $this->assertSame([$handoverB2->id], $visibleHandovers);
        $this->assertNotContains($handoverA1->id, $visibleHandovers);

        // UnifiedOperationsActions
        $this->assertTrue($this->callStatic(UnifiedOperationsActions::class, 'canPerformOnRecord', $txB2, 'resolve_deficiency_task'));
        $this->assertFalse($this->callStatic(UnifiedOperationsActions::class, 'canPerformOnRecord', $txA1, 'resolve_deficiency_task'));
        $this->assertThrowsAuthorization(fn () => $this->callStatic(UnifiedOperationsActions::class, 'authorizeOnRecord', $txA1, 'resolve_service_escalation'));
    }

    public function test_custody_signature_and_settlement_service_enforce_company_isolation(): void
    {
        $org = $this->createOrgFixture();
        [$supervisorB] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], $org['layer3'], 'Supervisor B');
        [, $empA1] = $this->createSaudiEmployee($org['companyA'], $org['branchA1'], null, 'Emp A1');
        [, $empB2] = $this->createSaudiEmployee($org['companyB'], $org['branchB2'], null, 'Emp B2');

        $txA1 = ServiceTransaction::create([
            'company_id' => $org['companyA']->id, 'employee_id' => $empA1->id, 'transaction_number' => 'SRV-TEST-A1',
            'transaction_date' => now()->toDateString(), 'total_amount' => 100,
        ]);
        $txB2 = ServiceTransaction::create([
            'company_id' => $org['companyB']->id, 'employee_id' => $empB2->id, 'transaction_number' => 'SRV-TEST-B2',
            'transaction_date' => now()->toDateString(), 'total_amount' => 100,
        ]);

        $this->actingAs($supervisorB);

        // Signature required for unmanaged company A, exempted for managed company B.
        $this->assertTrue(TreasuryCustodyService::isSignatureRequired('SRV-TEST-A1'));
        $this->assertFalse(TreasuryCustodyService::isSignatureRequired('SRV-TEST-B2'));

        // OperationsSettlementService::canUserDisburse
        $this->assertTrue(OperationsSettlementService::canUserDisburse($txB2, $supervisorB));
        $this->assertFalse(OperationsSettlementService::canUserDisburse($txA1, $supervisorB));

        // Mixed batch deposit rejected without creating a deposit.
        $countBefore = UnifiedBatchDeposit::count();
        $this->assertThrowsAuthorization(fn () => OperationsSettlementService::processBatchDeposit(
            new Collection([$txB2, $txA1]),
            ['deposit_date' => now()->toDateString(), 'bank_name' => 'alrajhi', 'reference_number' => 'REF-1'],
        ));
        $this->assertSame($countBefore, UnifiedBatchDeposit::count());

        // Self-paid approval denied on unmanaged company A.
        $this->assertThrowsAuthorization(fn () => OperationsSettlementService::approveSelfPaidDisbursement($txA1, 'ok'));

        // Suspense allocation denied on unmanaged company A.
        $suspenseA = UnifiedSuspenseAmount::create([
            'company_id' => $org['companyA']->id,
            'reference_number' => 'SUS-A-'.Str::random(5),
            'amount' => 50,
            'source_type' => 'manual',
            'status' => 'pending',
        ]);
        $this->assertThrowsAuthorization(fn () => OperationsSettlementService::allocateSuspenseAmount($suspenseA, $txA1, 'note', $supervisorB->id));
    }
}
