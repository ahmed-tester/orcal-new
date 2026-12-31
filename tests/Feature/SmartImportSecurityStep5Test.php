<?php

namespace Tests\Feature;

use App\Enums\InstallmentStatus;
use App\Models\Company;
use App\Models\Debt;
use App\Models\DebtCollection;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationTransaction;
use App\Services\AI\EmployeeNameMatcher;
use App\Services\AI\GeminiToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SmartImportSecurityStep5Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        EmployeeNameMatcher::reset();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'create_treasury_transaction',
            'create_debt',
            'create_debt_collection',
            'create_violation',
            'create_violation_transaction',
            'create_installment_payment',
            'create_payroll_record',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
    }

    public function test_financial_and_operations_tools_block_out_of_scope_company_without_first_company_fallback(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta Co LLC', 'status' => 'active']);

        $actorA = User::factory()->create(['user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $actorA->id,
            'company_id' => $companyA->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $actorA->givePermissionTo(['create_treasury_transaction', 'create_debt', 'create_violation']);

        $registry = new GeminiToolRegistry;

        $treasuryDenied = $registry->executeTool('create_treasury_transaction', [
            'amount' => 1000,
            'transaction_type' => 'incoming',
            'company_id' => $companyB->id,
        ], $actorA);

        $debtDenied = $registry->executeTool('create_debt_record', [
            'debtor_name' => 'Debtor B',
            'total_amount' => 2500,
            'company_id' => $companyB->id,
        ], $actorA);

        $violationDenied = $registry->executeTool('create_violation_record', [
            'violation_amount' => 750,
            'company_id' => $companyB->id,
        ], $actorA);

        $this->assertFalse($treasuryDenied['success']);
        $this->assertSame('company_out_of_scope', $treasuryDenied['error_code']);
        $this->assertFalse($debtDenied['success']);
        $this->assertSame('company_out_of_scope', $debtDenied['error_code']);
        $this->assertFalse($violationDenied['success']);
        $this->assertSame('company_out_of_scope', $violationDenied['error_code']);

        $this->assertSame(0, TreasuryTransaction::count());
        $this->assertSame(0, Debt::count());
        $this->assertSame(0, Violation::count());
    }

    public function test_parent_record_isolation_blocks_cross_company_debt_collection_and_payroll_writes(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta Co LLC', 'status' => 'active']);

        $actorA = User::factory()->create(['name' => 'Finance Alpha', 'user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $actorA->id,
            'company_id' => $companyA->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $actorA->givePermissionTo(['create_debt_collection', 'create_payroll_record']);

        // Parent debt owned by Company B
        $debtB = Debt::create([
            'company_id' => $companyB->id,
            'debtor_type' => 'external',
            'external_name' => 'شركة بيتا للمقاولات',
            'total_amount' => 10000,
            'paid_amount' => 0,
            'remaining_amount' => 10000,
            'debt_date' => '2026-12-01',
            'status' => 'unpaid',
        ]);

        // Employee owned by Company B
        $empUserB = User::factory()->create(['name' => 'ناصر فهد الشمري', 'user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $empUserB->id,
            'company_id' => $companyB->id,
            'basic_salary' => 4500,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        EmployeeNameMatcher::reset();
        $registry = new GeminiToolRegistry;

        $debtCollectionRes = $registry->executeTool('create_debt_collection', [
            'debt_identifier' => $debtB->debt_number ?: 'شركة بيتا للمقاولات',
            'amount' => 500,
        ], $actorA);

        $payrollRes = $registry->executeTool('create_payroll_record', [
            'employee_identifier' => 'ناصر فهد الشمري',
            'basic_salary' => 4500,
            'payroll_month' => '2026-12',
        ], $actorA);

        $this->assertFalse($debtCollectionRes['success']);
        $this->assertFalse($payrollRes['success']);
        $this->assertSame(0, DebtCollection::count());
        $this->assertSame(0, PayrollRecord::count());
    }

    public function test_approval_protected_tools_enforce_workflow_and_company_scope(): void
    {
        $companyA = Company::create(['trade_name' => 'Alpha Co', 'legal_name' => 'Alpha Co LLC', 'status' => 'active']);
        $companyB = Company::create(['trade_name' => 'Beta Co', 'legal_name' => 'Beta Co LLC', 'status' => 'active']);

        $actorA = User::factory()->create(['name' => 'Finance Alpha', 'user_type' => 'saudi_employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $actorA->id,
            'company_id' => $companyA->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $actorA->givePermissionTo(['create_violation_transaction', 'create_installment_payment']);

        $empUserB = User::factory()->create(['name' => 'طلال سعد الحربي', 'user_type' => 'saudi_employee', 'status' => 'active']);
        $empB = Employee::create([
            'user_id' => $empUserB->id,
            'company_id' => $companyB->id,
            'basic_salary' => 4000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        Installment::create([
            'company_id' => $companyB->id,
            'employee_id' => $empB->id,
            'total_amount' => 3000,
            'paid_amount' => 0,
            'remaining_amount' => 3000,
            'installment_count' => 3,
            'installment_amount' => 1000,
            'start_date' => '2026-12-01',
            'status' => InstallmentStatus::OPEN,
        ]);

        EmployeeNameMatcher::reset();
        $this->actingAs($actorA);
        $registry = new GeminiToolRegistry;

        // 1. Direct violation transaction creation is blocked (must go through approval workflow)
        $violationTxRes = $registry->executeTool('create_violation_transaction', [
            'amount' => 500,
            'transaction_type' => 'incoming',
        ], $actorA);

        $this->assertFalse($violationTxRes['success']);
        $this->assertSame(__('violations.transactions.errors.ai_direct_creation_blocked'), $violationTxRes['message']);
        $this->assertSame(0, ViolationTransaction::count());

        // 2. Installment payment cannot target Company B employee from Company A actor
        $installmentPayRes = $registry->executeTool('create_installment_payment', [
            'employee_identifier' => 'طلال سعد الحربي',
            'amount' => 1000,
        ], $actorA);

        $this->assertFalse($installmentPayRes['success']);
        $this->assertSame(0, InstallmentPayment::count());
    }
}
