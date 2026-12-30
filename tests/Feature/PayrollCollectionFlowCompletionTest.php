<?php

namespace Tests\Feature;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Owner;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Notifications\NotificationRecipientService;
use App\Services\Payroll\PayrollCollectionHandoverService;
use App\Services\Payroll\PayrollSheetService;
use App\Services\Payroll\Sheet\PayrollCollectionPreview;
use App\Services\Payroll\Sheet\PayrollSheetHandoverService;
use App\Services\Payroll\Sheet\PayrollSheetSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollCollectionFlowCompletionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Branch $branchA;

    private Branch $branchB;

    private User $owner;

    private Employee $ownerEmployee;

    public function createApplication()
    {
        $database = ':memory:';
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $database;
        $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_SERVER['DB_DATABASE'] = $database;
        if (! isset(RefreshDatabaseState::$inMemoryConnections['sqlite'])) {
            RefreshDatabaseState::$migrated = false;
        }

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'trade_name' => 'Collection Flow Co',
            'legal_name' => 'Collection Flow Co LLC',
            'status' => 'active',
        ]);

        $this->branchA = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Branch A',
            'status' => 'active',
        ]);

        $this->branchB = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Branch B',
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

        $this->ownerEmployee = Employee::create([
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'basic_salary' => 5000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        foreach ([
            'view_any_payroll_record',
            'create_payroll_record',
            'update_payroll_record',
            'record_service_receipt',
            'confirm_service_receipt',
            'request_cash_handover',
            'confirm_cash_handover',
            'reverse_financial_transaction',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    private function makeEmployee(Branch $branch, float $salary = 600.0): Employee
    {
        $user = User::factory()->create([
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'branch_id' => $branch->id,
            'basic_salary' => $salary,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
    }

    private function makeLayer3Supervisor(?Branch $branch = null): User
    {
        $layer1 = Department::withoutEvents(fn () => Department::create(['name' => 'Group', 'code' => 'DEP1-001', 'status' => 'active', 'company_id' => null, 'is_global' => true]));
        $layer2 = Department::withoutEvents(fn () => Department::create(['name' => 'General', 'code' => 'DEP2-001', 'parent_id' => $layer1->id, 'status' => 'active', 'company_id' => null, 'is_global' => true]));
        $layer3 = Department::withoutEvents(fn () => Department::create(['name' => 'Ops', 'code' => 'DEP3-001', 'parent_id' => $layer2->id, 'status' => 'active', 'company_id' => $this->company->id, 'is_global' => false]));
        $layer3->companies()->attach($this->company->id);

        $user = User::factory()->create([
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);

        $employee = Employee::create([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'branch_id' => $branch?->id,
            'department_id' => $layer3->id,
            'basic_salary' => 4000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        Department::withoutEvents(fn () => $layer3->update(['manager_id' => $employee->id]));

        return $user->fresh();
    }

    public function test_sheet_collection_supports_mixed_methods_and_idempotent_replay(): void
    {
        $this->actingAs($this->owner);

        $emp1 = $this->makeEmployee($this->branchA, 600);
        $emp2 = $this->makeEmployee($this->branchA, 400);

        PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $emp1->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 600,
            'net_amount' => 600,
            'remaining_amount' => 600,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);
        PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $emp2->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 400,
            'net_amount' => 400,
            'remaining_amount' => 400,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);

        $sheet = PayrollSheetService::buildSheetData(
            filters: [
                'filterMode' => 'single_company',
                'selectedCompanyId' => $this->company->id,
                'operationType' => 'collection',
                'payrollMonth' => '2026-12',
            ],
            deletedEmployeeIds: [],
            checkedEmployees: [$emp1->id => true, $emp2->id => true],
            notes: [],
        );

        $previewRows = PayrollCollectionPreview::rows(
            $sheet['rows'],
            [$emp1->id => true, $emp2->id => true],
            $sheet['notes'],
            [],
        );

        $choices = PayrollCollectionPreview::choices(
            $previewRows,
            [$emp1->id => FinancialPaymentMethod::CASH->value, $emp2->id => FinancialPaymentMethod::BANK_TRANSFER->value],
            'preview-uuid-1',
        );

        $first = PayrollSheetService::saveSheetDetailed(
            employeeRows: $sheet['rows'],
            checkedEmployees: [$emp1->id => true, $emp2->id => true],
            notes: $sheet['notes'],
            operationType: 'collection',
            payrollMonth: '2026-12',
            collectionChoices: $choices,
        );

        $this->assertCount(1, $first['executed']);
        $this->assertCount(1, $first['pending']);
        $this->assertSame([], $first['failed']);
        $this->assertSame([], $first['save_failed']);

        // Exact replay of the same choices & request_key must classify as already_executed without errors or duplicates.
        $replay = PayrollSheetService::saveSheetDetailed(
            employeeRows: $sheet['rows'],
            checkedEmployees: [$emp1->id => true, $emp2->id => true],
            notes: $sheet['notes'],
            operationType: 'collection',
            payrollMonth: '2026-12',
            collectionChoices: $choices,
        );

        $this->assertCount(2, $replay['already_executed']);
        $this->assertSame([], $replay['executed']);
        $this->assertSame([], $replay['pending']);
        $this->assertSame([], $replay['failed']);
        $this->assertSame([], $replay['save_failed']);
        $this->assertSame(2, FinancialReceipt::count());

        // Mismatched method on the same request_key must be rejected.
        $tampered = $choices;
        $tampered[$emp1->id]['method'] = FinancialPaymentMethod::BANK_TRANSFER->value;
        $rejected = PayrollSheetService::saveSheetDetailed(
            employeeRows: $sheet['rows'],
            checkedEmployees: [$emp1->id => true, $emp2->id => true],
            notes: $sheet['notes'],
            operationType: 'collection',
            payrollMonth: '2026-12',
            collectionChoices: $tampered,
        );

        $this->assertNotEmpty($rejected['save_failed']);
        $this->assertSame(2, FinancialReceipt::count());
    }

    public function test_bulk_collect_replay_rechecks_live_authorization_and_method(): void
    {
        $staff = User::factory()->create([
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);
        $staff->givePermissionTo(['view_any_payroll_record', 'record_service_receipt']);
        Employee::create([
            'user_id' => $staff->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        $targetEmp = $this->makeEmployee($this->branchA, 500);
        $record = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $targetEmp->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 500,
            'net_amount' => 500,
            'remaining_amount' => 500,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);

        $this->actingAs($staff);
        $first = PayrollSheetSubmissionService::collectRecords(collect([$record]), [
            'request_key' => 'bulk-key-1',
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ]);
        $this->assertSame(1, $first['executed']);

        // Mismatched method with same request_key must fail (not be silently skipped).
        $mismatched = PayrollSheetSubmissionService::collectRecords(collect([$record->fresh()]), [
            'request_key' => 'bulk-key-1',
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
        ]);
        $this->assertCount(1, $mismatched['failed']);
        $this->assertSame(0, $mismatched['already_executed']);

        // Revoking permission must fail replay instead of returning already_executed.
        $staff->revokePermissionTo('record_service_receipt');
        $revoked = PayrollSheetSubmissionService::collectRecords(collect([$record->fresh()]), [
            'request_key' => 'bulk-key-1',
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ]);
        $this->assertCount(1, $revoked['failed']);
        $this->assertSame(0, $revoked['already_executed']);
    }

    public function test_layer3_supervisor_can_reject_bank_transfer_and_receive_notifications_across_branches(): void
    {
        $supervisor = $this->makeLayer3Supervisor($this->branchB);
        $targetEmp = $this->makeEmployee($this->branchA, 700);
        $record = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $targetEmp->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 700,
            'net_amount' => 700,
            'remaining_amount' => 700,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);

        // Supervisor creates a pending bank transfer in Branch A (different from supervisor's Branch B).
        $this->actingAs($supervisor);
        $receipt = FinancialReceiptService::recordFor(
            FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
            (int) $record->id,
            [
                'request_key' => 'bank-sup-1',
                'amount' => 700,
                'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            ],
            $supervisor,
        );
        $this->assertSame(FinancialReceiptStatus::PENDING_CONFIRMATION, $receipt->status);

        // Owner rejects the bank transfer using confirm_service_receipt; supervisor must be eligible for rejection notification.
        $rejected = FinancialReceiptService::rejectPayrollBankTransfer($record, (int) $receipt->id, 'Invalid transfer slip', $this->owner);
        $this->assertTrue($rejected->isRejectedPayrollBankTransfer());

        $recipients = NotificationRecipientService::getQualifiedRecipients(
            record: $record,
            excludeUserIds: [$this->owner->id],
            context: [
                'routing_mode' => 'operations_targeted',
                'event_key' => 'PayrollCollectionBankTransferRejected',
                'target_user_ids' => [(int) $supervisor->id],
                'subject_type' => FinancialReceipt::class,
                'subject_id' => $rejected->id,
                'company_id' => (int) $record->company_id,
                'branch_id' => $rejected->branch_id,
            ],
        );

        $this->assertTrue($recipients->contains('id', $supervisor->id));

        // Supervisor can also reject a pending bank transfer created by another user in another branch.
        $this->actingAs($this->owner);
        $ownerReceipt = FinancialReceiptService::recordFor(
            FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
            (int) $record->id,
            [
                'request_key' => 'bank-owner-2',
                'amount' => 700,
                'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            ],
            $this->owner,
        );

        $supRejected = FinancialReceiptService::rejectPayrollBankTransfer($record, (int) $ownerReceipt->id, 'Rejected by supervisor', $supervisor);
        $this->assertTrue($supRejected->isRejectedPayrollBankTransfer());

        // Second rejection must fail cleanly without a second state transition.
        $this->expectException(ValidationException::class);
        FinancialReceiptService::rejectPayrollBankTransfer($record, (int) $ownerReceipt->id, 'Duplicate reject', $supervisor);
    }

    public function test_sheet_handover_groups_and_submits_multiple_records_without_n_plus_one(): void
    {
        $this->actingAs($this->owner);

        $emp1 = $this->makeEmployee($this->branchA, 300);
        $emp2 = $this->makeEmployee($this->branchA, 200);

        $rec1 = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $emp1->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 300,
            'net_amount' => 300,
            'remaining_amount' => 300,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);
        $rec2 = PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $emp2->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 200,
            'net_amount' => 200,
            'remaining_amount' => 200,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);

        $r1 = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $rec1->id, [
            'request_key' => 'ho-r1',
            'amount' => 300,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $this->owner);
        $r2 = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $rec2->id, [
            'request_key' => 'ho-r2',
            'amount' => 200,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $this->owner);

        $sheet = PayrollSheetService::buildSheetData(
            filters: [
                'filterMode' => 'single_company',
                'selectedCompanyId' => $this->company->id,
                'operationType' => 'collection',
                'payrollMonth' => '2026-12',
            ],
            deletedEmployeeIds: [],
            checkedEmployees: [],
            notes: [],
        );

        $groups = PayrollSheetHandoverService::preview($sheet['rows'], '2026-12', $this->owner);
        $this->assertCount(1, $groups);
        $groupKey = array_key_first($groups);
        $this->assertSame(50000, $groups[$groupKey]['available']);

        $preview = [
            'key' => CashHandoverService::newRequestKey(),
            'user' => (int) $this->owner->id,
            'groups' => $groups,
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        $validatedBranch = PayrollCollectionHandoverService::validateBranches(collect([$r1, $r2]), (int) $this->company->id);
        $branchQueries = collect(DB::getQueryLog())->pluck('query');
        DB::flushQueryLog();

        $handover = PayrollSheetHandoverService::submit(
            $preview,
            $groupKey,
            [$r1->id => '300.00', $r2->id => '200.00'],
            null,
            $this->owner,
        );
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame($this->branchA->id, $validatedBranch);
        $this->assertSame(1, $branchQueries->filter(fn (string $sql): bool => str_contains($sql, 'from "branches"') || str_contains($sql, 'from `branches`'))->count());
        $this->assertSame(FinancialHandoverStatus::SUBMITTED, $handover->status);
        $this->assertCount(2, $handover->items);
        $this->assertEquals(500.0, (float) $handover->total_requested_amount);
        $this->assertLessThanOrEqual(2, $queries->filter(fn (string $sql): bool => str_contains($sql, 'cash_handover_items') && str_contains($sql, 'group by'))->count());
    }
}
