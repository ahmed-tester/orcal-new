<?php

namespace Tests\Feature\Payroll\Deletion\Concerns;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialPaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Owner;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Payroll\PayrollRecordDeletionService;
use App\Services\Payroll\PayrollRecordFinancialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;

trait CreatesPayrollDeletionFixtures
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $owner;

    protected Company $company;

    protected Branch $branch;

    protected Employee $employee;

    public function createApplication()
    {
        $database = dirname(__DIR__, 5).'/storage/framework/testing/payroll_record_permanent_deletion.sqlite';

        if (! is_dir(dirname($database))) {
            mkdir(dirname($database), 0777, true);
        }

        if (! file_exists($database)) {
            touch($database);
        }

        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $database;
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_DATABASE'] = $database;
        RefreshDatabaseState::$migrated = false;

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        PayrollRecord::clearDeletedRecordNumbersCache();

        $this->company = Company::create([
            'trade_name' => 'Alpha Payroll Co',
            'legal_name' => 'Alpha Payroll Co LLC',
            'status' => 'active',
        ]);

        $this->branch = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Main Branch',
            'status' => 'active',
        ]);

        $this->superAdmin = User::factory()->create([
            'user_type' => 'super_admin',
            'status' => 'active',
        ]);

        $this->owner = User::factory()->create([
            'user_type' => 'owner',
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
        ]);

        $this->employee = Employee::create([
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        foreach ([
            'view_any_payroll_record',
            'delete_payroll_record',
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'reverse_financial_transaction',
            'disburse_payroll_salary',
            'submit_financial_request',
            'update_treasury_transaction',
            'view_financial_request',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->owner->givePermissionTo([
            'view_any_payroll_record',
            'delete_payroll_record',
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'reverse_financial_transaction',
            'disburse_payroll_salary',
            'submit_financial_request',
            'update_treasury_transaction',
            'view_financial_request',
        ]);

        $this->actingAs($this->superAdmin);

        $rootDept = Department::create([
            'name' => 'Finance Root',
            'is_global' => true,
            'manager_id' => $this->employee->id,
            'status' => 'active',
        ]);
        $mainDept = Department::create([
            'name' => 'General Finance Dept',
            'parent_id' => $rootDept->id,
            'is_global' => true,
            'status' => 'active',
        ]);
        $subDept = Department::create([
            'name' => 'Alpha Sub Dept',
            'parent_id' => $mainDept->id,
            'company_id' => $this->company->id,
            'is_global' => false,
            'status' => 'active',
        ]);
        $this->employee->update(['department_id' => $subDept->id]);
    }

    protected function createCashCollection(): array
    {
        $collection = $this->createManagedRecord('collection', 1000);

        $receipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $collection->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'collector_employee_id' => $this->employee->id,
        ], $this->owner);

        return [$collection, $receipt];
    }

    protected function createHandoverWithSurplus(): array
    {
        [$collection, $receipt] = $this->createCashCollection();
        $handover = CashHandoverService::request([$receipt->id => 1000], [
            'request_key' => CashHandoverService::newRequestKey(),
        ], $this->owner);
        $sig = CashHandoverService::signatureCodeForDelivery($handover, $this->owner);
        $confirmedHandover = CashHandoverService::confirm($handover, [
            'confirmation_key' => CashHandoverService::newConfirmationKey(),
            'signature_code' => $sig,
            'confirmed_amounts' => [$receipt->id => 1000],
            'extra_amount' => 50,
            'extra_note' => 'Cash count report: collector delivered 1050 against receipts of 1000.',
        ], $this->owner);

        $suspenseId = (int) ($confirmedHandover->metadata['suspense_amount_id'] ?? 0);

        return [$collection, $receipt, $confirmedHandover, $suspenseId];
    }

    protected function assertBlocked(PayrollRecord $record, string $code): void
    {
        $preview = PayrollRecordDeletionService::preview([$record->id], $this->superAdmin);
        $this->assertContains($code, array_column($preview['blockers'], 'code'));
        $this->assertThrows(
            fn () => PayrollRecordDeletionService::execute([$record->id], 'Blocked', $this->superAdmin, $preview['fingerprint']),
            ValidationException::class,
        );
        $this->assertModelExists($record);
    }

    protected function createManagedRecord(
        string $operationType,
        float $netAmount,
        ?Employee $employee = null,
        string $month = '2026-11-01',
    ): PayrollRecord {
        $emp = $employee ?? $this->employee;

        $record = PayrollRecord::create([
            'company_id' => $emp->company_id,
            'employee_id' => $emp->id,
            'operation_type' => $operationType,
            'payroll_month' => $month,
            'record_date' => now()->toDateString(),
            'basic_salary' => $operationType === 'payroll' ? $netAmount : 0,
            'net_amount' => $netAmount,
            'paid_amount' => 0,
            'remaining_amount' => $netAmount,
            'payment_status' => PaymentStatus::UNPAID,
        ]);

        return PayrollRecordFinancialService::ensureManaged($record, $this->superAdmin);
    }

    protected function seedTreasury(int $companyId, float $amount): TreasuryTransaction
    {
        return FinancialTreasuryService::post(
            companyId: $companyId,
            direction: FinancialCashDirection::INCOMING,
            amount: $amount,
            description: 'Opening balance',
        );
    }
}
