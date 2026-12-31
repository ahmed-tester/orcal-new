<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Resources\PayrollRecords\Pages\ListPayrollRecords;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Owner;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\User;
use App\Services\Payroll\EligiblePayrollQuery;
use App\Services\Payroll\PayrollCollectionDeductionService;
use App\Services\Payroll\PayrollDeductionSettlementService;
use App\Services\Payroll\PayrollRecordFinancialService;
use App\Services\Payroll\PayrollSheetService;
use App\Services\Payroll\Sheet\PayrollCollectionPreview;
use App\Services\Payroll\Sheet\PayrollSheetAccessService;
use App\Services\Payroll\Sheet\PayrollSheetSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollCollectionSalaryDeductionTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    private Branch $branchA1;

    private Branch $branchA2;

    private Branch $branchB1;

    private User $owner;

    private Employee $ownerEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = Company::create([
            'trade_name' => 'Alpha Co',
            'legal_name' => 'Alpha Co LLC',
            'status' => 'active',
        ]);

        $this->companyB = Company::create([
            'trade_name' => 'Beta Co',
            'legal_name' => 'Beta Co LLC',
            'status' => 'active',
        ]);

        $this->branchA1 = Branch::create([
            'company_id' => $this->companyA->id,
            'name' => 'Alpha Branch 1',
            'status' => 'active',
        ]);

        $this->branchA2 = Branch::create([
            'company_id' => $this->companyA->id,
            'name' => 'Alpha Branch 2',
            'status' => 'active',
        ]);

        $this->branchB1 = Branch::create([
            'company_id' => $this->companyB->id,
            'name' => 'Beta Branch 1',
            'status' => 'active',
        ]);

        $this->owner = User::factory()->create([
            'user_type' => 'owner',
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $this->owner->id,
            'company_id' => $this->companyA->id,
        ]);

        $this->ownerEmployee = Employee::create([
            'user_id' => $this->owner->id,
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA1->id,
            'basic_salary' => 6000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        foreach ([
            'view_any_payroll_record',
            'view_payroll_record',
            'create_payroll_record',
            'update_payroll_record',
            'record_service_receipt',
            'disburse_payroll_salary',
            'reverse_financial_transaction',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }

    private function makeEmployee(Company $company, Branch $branch, float $salary = 3000.0): Employee
    {
        $user = User::factory()->create([
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'basic_salary' => $salary,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
    }

    private function makeManagedPayroll(Employee $employee, string $month, float $net): PayrollRecord
    {
        $record = PayrollRecord::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => $month,
            'basic_salary' => $net,
            'net_amount' => $net,
            'remaining_amount' => $net,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);

        return PayrollRecordFinancialService::activate($record, $this->owner);
    }

    private function makeManagedCollection(Employee $employee, string $month, float $net): PayrollRecord
    {
        $record = PayrollRecord::create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'operation_type' => 'collection',
            'payroll_month' => $month,
            'basic_salary' => 0,
            'net_amount' => $net,
            'remaining_amount' => $net,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);

        return PayrollRecordFinancialService::activate($record, $this->owner);
    }

    private function makeScopedUser(array $permissions, ?Company $company = null, ?Branch $branch = null, bool $linkEmployee = true, bool $asDepartmentManager = false): User
    {
        $user = User::factory()->create([
            'user_type' => $linkEmployee ? 'saudi_employee' : 'owner',
            'status' => 'active',
        ]);

        if ($company !== null && ! $linkEmployee) {
            Owner::create([
                'user_id' => $user->id,
                'company_id' => $company->id,
            ]);
        }

        if ($linkEmployee && $company !== null) {
            $departmentId = null;
            if ($asDepartmentManager) {
                $layer1 = Department::withoutEvents(fn () => Department::create(['name' => 'G-'.uniqid(), 'code' => 'DEP1-'.uniqid(), 'status' => 'active', 'company_id' => null, 'is_global' => true]));
                $layer2 = Department::withoutEvents(fn () => Department::create(['name' => 'M-'.uniqid(), 'code' => 'DEP2-'.uniqid(), 'parent_id' => $layer1->id, 'status' => 'active', 'company_id' => null, 'is_global' => true]));
                $layer3 = Department::withoutEvents(fn () => Department::create(['name' => 'S-'.uniqid(), 'code' => 'DEP3-'.uniqid(), 'parent_id' => $layer2->id, 'status' => 'active', 'company_id' => $company->id, 'is_global' => false]));
                $layer3->companies()->attach($company->id);
                $departmentId = $layer3->id;
            }

            $emp = Employee::create([
                'user_id' => $user->id,
                'company_id' => $company->id,
                'branch_id' => $branch?->id,
                'department_id' => $departmentId,
                'basic_salary' => 4000,
                'daily_work_hours' => 8,
                'status' => 'active',
            ]);
            if ($asDepartmentManager) {
                Department::withoutEvents(fn () => $layer3->update(['manager_id' => $emp->id]));
            }
        }

        $user->givePermissionTo($permissions);

        return $user->fresh();
    }

    public function test_deduction_only_user_without_collector_employee_can_deduct_but_cannot_collect_cash(): void
    {
        // 1) Staff user with disburse_payroll_salary ONLY (no record_service_receipt) cannot access cash path.
        $deductionOnlyStaff = $this->makeScopedUser(
            ['view_any_payroll_record', 'view_payroll_record', 'disburse_payroll_salary'],
            $this->companyA,
            $this->branchA1,
            linkEmployee: true,
        );
        $this->assertFalse(PayrollSheetAccessService::canExecuteCashCollection($deductionOnlyStaff, 'collection'));
        $this->assertTrue(PayrollSheetAccessService::canExecuteSalaryDeduction($deductionOnlyStaff, 'collection'));
        $this->assertTrue(PayrollSheetAccessService::canExecuteCollection($deductionOnlyStaff, 'collection'));

        // 2) Owner without linked active employee cannot collect cash, but CAN execute salary deduction.
        $unlinkedOwner = $this->makeScopedUser(
            ['view_any_payroll_record', 'view_payroll_record', 'disburse_payroll_salary'],
            $this->companyA,
            null,
            linkEmployee: false,
        );

        $emp = $this->makeEmployee($this->companyA, $this->branchA1, 3000);
        $payroll = $this->makeManagedPayroll($emp, '2026-12-01', 3000);
        $collection = $this->makeManagedCollection($emp, '2026-12-01', 500);

        $this->actingAs($unlinkedOwner);
        $this->assertFalse((bool) (PayrollSheetAccessService::currentCollectorDisplay($unlinkedOwner, 'collection')['linked'] ?? true));

        $sheet = PayrollSheetService::buildSheetData(
            filters: [
                'filterMode' => 'single_company',
                'selectedCompanyId' => $this->companyA->id,
                'operationType' => 'collection',
                'payrollMonth' => '2026-12',
            ],
            checkedEmployees: [$emp->id => true],
        );

        $previewRows = PayrollCollectionPreview::rows($sheet['rows'], [$emp->id => true], $sheet['notes'], []);
        $options = EligiblePayrollQuery::forTargets([['employee_id' => $emp->id, 'company_id' => $this->companyA->id]], $unlinkedOwner);

        $choices = PayrollCollectionPreview::choices(
            $previewRows,
            [$emp->id => ['kind' => 'salary_deduction', 'payroll_record_id' => $payroll->id, 'amount' => '500.00']],
            'prev-ded-only',
            $options,
        );

        $result = PayrollSheetService::saveSheetDetailed(
            employeeRows: $sheet['rows'],
            checkedEmployees: [$emp->id => true],
            notes: $sheet['notes'],
            operationType: 'collection',
            payrollMonth: '2026-12',
            collectionChoices: $choices,
        );

        $this->assertCount(1, $result['deduction_reserved']);
        $this->assertCount(0, $result['executed']);
        $this->assertCount(0, $result['failed']);
        $this->assertSame(0, FinancialReceipt::count());
        $this->assertSame(0, TreasuryTransaction::count());

        $paySummary = PayrollRecordFinancialService::payrollSummary($payroll->fresh());
        $this->assertSame(2500.0, $paySummary['available_for_disbursement']);
        $this->assertSame(500.0, $paySummary['deduction_reserved']);

        // Attempting cash with deduction-only staff permission must fail with authorization error.
        $emp2 = $this->makeEmployee($this->companyA, $this->branchA1, 2000);
        $this->makeManagedCollection($emp2, '2026-12-01', 200);
        $this->actingAs($deductionOnlyStaff);
        $sheet2 = PayrollSheetService::buildSheetData(
            filters: [
                'filterMode' => 'single_company',
                'selectedCompanyId' => $this->companyA->id,
                'operationType' => 'collection',
                'payrollMonth' => '2026-12',
            ],
            checkedEmployees: [$emp2->id => true],
        );
        $previewRows2 = PayrollCollectionPreview::rows($sheet2['rows'], [$emp2->id => true], $sheet2['notes'], []);
        $cashChoices = PayrollCollectionPreview::choices($previewRows2, [$emp2->id => ['kind' => 'cash']], 'prev-cash-denied');

        $cashResult = PayrollSheetService::saveSheetDetailed(
            employeeRows: $sheet2['rows'],
            checkedEmployees: [$emp2->id => true],
            notes: $sheet2['notes'],
            operationType: 'collection',
            payrollMonth: '2026-12',
            collectionChoices: $cashChoices,
        );

        $this->assertCount(0, $cashResult['executed']);
        $this->assertCount(1, [...$cashResult['failed'], ...$cashResult['save_failed']]);
        $this->assertSame(0, FinancialReceipt::count());
    }

    public function test_eligible_payroll_query_excludes_paid_active_approval_legacy_and_out_of_scope_without_n_plus_one(): void
    {
        $emp1 = $this->makeEmployee($this->companyA, $this->branchA1, 3000);
        $emp2 = $this->makeEmployee($this->companyA, $this->branchA1, 3000);
        $empB = $this->makeEmployee($this->companyB, $this->branchB1, 3000);

        $this->actingAs($this->owner);

        $eligibleNov = $this->makeManagedPayroll($emp1, '2026-11-01', 2000);
        $eligibleDec = $this->makeManagedPayroll($emp1, '2026-12-01', 3000);
        $paidPayroll = $this->makeManagedPayroll($emp1, '2026-10-01', 1500);
        $paidPayroll->update(['payment_status' => PaymentStatus::PAID->value, 'paid_amount' => 1500, 'remaining_amount' => 0]);

        $underApprovalPayroll = $this->makeManagedPayroll($emp1, '2026-09-01', 2500);
        $approvalReq = FinancialApprovalRequest::create([
            'request_number' => 'FAR-TEST-001',
            'source_type' => 'payroll',
            'status' => FinancialApprovalStatus::PENDING_TREASURY->value,
            'submitted_by' => $this->owner->id,
            'submitted_at' => now(),
            'payroll_month' => '2026-09',
            'total_amount' => 2500,
        ]);
        FinancialApprovalRequestItem::create([
            'request_id' => $approvalReq->id,
            'version' => 1,
            'payroll_record_id' => $underApprovalPayroll->id,
            'company_id' => $this->companyA->id,
            'employee_id' => $emp1->id,
            'payroll_month' => '2026-09',
            'employee_name_snapshot' => $emp1->user?->name ?? 'Emp 1',
            'net_amount' => 2500,
            'previously_paid_amount' => 0,
            'requested_amount' => 2500,
            'payment_method' => 'cash',
            'data_fingerprint' => str_repeat('a', 64),
            'status' => FinancialApprovalItemStatus::PENDING->value,
            'idempotency_key' => 'far-item-1',
        ]);

        // Unmanaged legacy record with prior paid_amount > 0 (ineligible for ensureManaged).
        PayrollRecord::create([
            'company_id' => $this->companyA->id,
            'employee_id' => $emp1->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-08-01',
            'basic_salary' => 2000,
            'net_amount' => 2000,
            'paid_amount' => 500,
            'remaining_amount' => 1500,
            'payment_status' => PaymentStatus::PARTIALLY_PAID->value,
        ]);

        $emp2Payroll = $this->makeManagedPayroll($emp2, '2026-12-01', 1800);
        $this->makeManagedPayroll($empB, '2026-12-01', 4000);

        // Verify batched query count does not scale linearly with employee count (no N+1).
        DB::enableQueryLog();
        DB::flushQueryLog();
        EligiblePayrollQuery::forTargets([
            ['employee_id' => $emp1->id, 'company_id' => $this->companyA->id],
        ], $this->owner);
        $singleQueryCount = count(DB::getQueryLog());

        DB::flushQueryLog();
        $grouped = EligiblePayrollQuery::forTargets([
            ['employee_id' => $emp1->id, 'company_id' => $this->companyA->id],
            ['employee_id' => $emp2->id, 'company_id' => $this->companyA->id],
            ['employee_id' => $empB->id, 'company_id' => $this->companyB->id],
        ], $this->owner);
        $batchQueryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual($singleQueryCount + 2, $batchQueryCount);

        $emp1Options = $grouped[$emp1->id.':'.$this->companyA->id] ?? [];
        $this->assertSame([$eligibleDec->id, $eligibleNov->id], array_column($emp1Options, 'id'));
        $this->assertSame([$emp2Payroll->id], array_column($grouped[$emp2->id.':'.$this->companyA->id] ?? [], 'id'));
        $this->assertArrayNotHasKey($empB->id.':'.$this->companyB->id, $grouped);

        // Executing directly against a payroll under active approval must also be rejected under lock.
        $collection = $this->makeManagedCollection($emp1, '2026-12-01', 400);
        $this->expectException(ValidationException::class);
        PayrollCollectionDeductionService::execute($collection, $underApprovalPayroll, '400.00', 'key-under-approval', $this->owner);
    }

    public function test_zero_cash_settlement_with_two_reservations_and_partial_deduction_continuation_from_archive(): void
    {
        $this->actingAs($this->owner);

        $emp = $this->makeEmployee($this->companyA, $this->branchA1, 500);
        $payroll = $this->makeManagedPayroll($emp, '2026-12-01', 500);
        $col1 = $this->makeManagedCollection($emp, '2026-11-01', 1000);
        $col2 = $this->makeManagedCollection($emp, '2026-12-01', 300);

        // First partial deduction: 400 of 1000 from 500 salary -> reserved (100 left on payroll, 600 left on col1).
        $res1 = PayrollCollectionDeductionService::execute($col1, $payroll, '400.00', 'ded-part-1', $this->owner);
        $this->assertSame('deduction_reserved', $res1['status']);
        $this->assertSame(600.0, PayrollRecordFinancialService::collectionSummary($col1->fresh())['available_to_settle']);
        $this->assertSame(100.0, PayrollRecordFinancialService::payrollSummary($payroll->fresh())['available_for_disbursement']);
        $this->assertTrue($col1->fresh()->hasFinancialImpact());

        // Second deduction covers remaining 100 of payroll -> triggers immediate zero-cash confirmation of BOTH reservations!
        $res2 = PayrollCollectionDeductionService::execute($col2, $payroll, '100.00', 'ded-part-2', $this->owner);
        $this->assertSame('deduction_settled', $res2['status']);
        $this->assertSame(PaymentStatus::PAID, $payroll->fresh()->payment_status);
        $this->assertSame(0.0, PayrollRecordFinancialService::payrollSummary($payroll->fresh())['available_for_disbursement']);
        $this->assertSame(400.0, PayrollRecordFinancialService::collectionSummary($col1->fresh())['deduction_settled']);
        $this->assertSame(100.0, PayrollRecordFinancialService::collectionSummary($col2->fresh())['deduction_settled']);
        $this->assertSame(0, TreasuryTransaction::count());

        // Remaining 600 on col1 can be collected in cash from Historical Archive via collectRecords.
        $archiveCash = PayrollSheetSubmissionService::collectRecords(collect([$col1->fresh()]), [
            'payment_method' => 'cash',
            'request_key' => 'archive-rem-600',
        ]);
        $this->assertSame(1, $archiveCash['executed']);
        $this->assertSame(PaymentStatus::PAID, $col1->fresh()->payment_status);
        $this->assertSame(0.0, PayrollRecordFinancialService::collectionSummary($col1->fresh())['remaining']);
    }

    public function test_one_halala_boundaries_and_rollback_after_first_write_preserves_prior_reservations(): void
    {
        $this->actingAs($this->owner);

        $emp = $this->makeEmployee($this->companyA, $this->branchA1, 500);
        $payroll = $this->makeManagedPayroll($emp, '2026-12-01', 500);
        $col1 = $this->makeManagedCollection($emp, '2026-11-01', 200);
        $col2 = $this->makeManagedCollection($emp, '2026-12-01', 800);

        // Prior valid reservation of 200.
        $prior = PayrollCollectionDeductionService::execute($col1, $payroll, '200.00', 'prior-res', $this->owner);
        $this->assertSame('deduction_reserved', $prior['status']);

        // Exceeding available payroll (300.00) by 1 halala (300.01) must fail.
        try {
            PayrollCollectionDeductionService::execute($col2, $payroll, '300.01', 'over-1-halala', $this->owner);
            $this->fail('Expected ValidationException for exceeding available payroll by 1 halala.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        // Inject failure AFTER reserve() wrote inside the same transaction (P8.3 rollback verification).
        $auditCountBefore = UnifiedAuditLog::count();
        $reservationHappenedBeforeException = false;

        try {
            PayrollCollectionDeductionService::execute(
                collection: $col2,
                payroll: $payroll,
                amount: '300.00',
                requestKey: 'fail-on-confirm',
                actor: $this->owner,
                beforeConfirmHook: function (PayrollRecord $lockedCol, PayrollRecord $lockedPay) use (&$reservationHappenedBeforeException): void {
                    $reservationHappenedBeforeException = isset($lockedCol->metadata['salary_deduction_allocations']['fail-on-confirm'])
                        && isset($lockedPay->metadata['linked_collection_deductions']['fail-on-confirm']);
                    throw new RuntimeException('Simulated confirmBatch failure');
                },
            );
            $this->fail('Expected simulated RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated confirmBatch failure', $e->getMessage());
        }

        $this->assertTrue($reservationHappenedBeforeException);
        $this->assertArrayNotHasKey('fail-on-confirm', $col2->fresh()->metadata['salary_deduction_allocations'] ?? []);
        $this->assertArrayNotHasKey('fail-on-confirm', $payroll->fresh()->metadata['linked_collection_deductions'] ?? []);
        $this->assertArrayHasKey('prior-res', $payroll->fresh()->metadata['linked_collection_deductions'] ?? []);
        $this->assertSame('reserved', $payroll->fresh()->metadata['linked_collection_deductions']['prior-res']['status']);
        $this->assertSame($auditCountBefore, UnifiedAuditLog::count());

        // 1 halala reservation succeeds.
        $oneHalala = PayrollCollectionDeductionService::execute($col2, $payroll, '0.01', 'one-halala-ok', $this->owner);
        $this->assertSame('deduction_reserved', $oneHalala['status']);
        $this->assertSame(1, $oneHalala['amount_halalas']);
    }

    public function test_mixed_batch_new_draft_replay_and_cancelled_or_actor_mismatch_replay_rejection(): void
    {
        $this->actingAs($this->owner);

        $empCash = $this->makeEmployee($this->companyA, $this->branchA1, 2000);
        $empDed = $this->makeEmployee($this->companyA, $this->branchA1, 3000);

        $this->makeManagedCollection($empCash, '2026-12-01', 400);
        $payrollDed = $this->makeManagedPayroll($empDed, '2026-12-01', 1000);

        // Build sheet where empDed has NO saved collection record yet (new draft, record = 0).
        $sheet = PayrollSheetService::buildSheetData(
            filters: [
                'filterMode' => 'single_company',
                'selectedCompanyId' => $this->companyA->id,
                'operationType' => 'collection',
                'payrollMonth' => '2026-12',
            ],
            checkedEmployees: [$empCash->id => true],
        );

        // Simulate user entering 600.00 on new draft row for empDed and checking both rows.
        $rows = $sheet['rows'];
        foreach ($rows as &$r) {
            if ((int) $r['employee_id'] === $empDed->id) {
                $r['net_amount'] = 600.0;
                $r['remaining_amount'] = 600.0;
                $r['available_for_action'] = 600.0;
                $r['can_select_for_action'] = true;
            }
        }
        unset($r);

        $checked = [$empCash->id => true, $empDed->id => true];
        $previewRows = PayrollCollectionPreview::rows($rows, $checked, $sheet['notes'], []);
        $this->assertSame(0, $previewRows[$empDed->id]['context']['record']);

        $options = EligiblePayrollQuery::forTargets([
            ['employee_id' => $empCash->id, 'company_id' => $this->companyA->id],
            ['employee_id' => $empDed->id, 'company_id' => $this->companyA->id],
        ], $this->owner);

        $choices = PayrollCollectionPreview::choices(
            $previewRows,
            [
                $empCash->id => ['kind' => 'cash'],
                $empDed->id => ['kind' => 'salary_deduction', 'payroll_record_id' => $payrollDed->id, 'amount' => '600.00'],
            ],
            'mixed-preview-1',
            $options,
        );

        $draftEdits = [
            $empDed->id => [
                'baseline' => [
                    'company' => $this->companyA->id,
                    'month' => '2026-12-01',
                    'record' => 0,
                    'cents' => 0,
                    'amount' => '0.00',
                    'note' => null,
                ],
                'current' => [
                    'company' => $this->companyA->id,
                    'month' => '2026-12-01',
                    'record' => 0,
                    'cents' => 60000,
                    'amount' => '600.00',
                    'note' => null,
                ],
            ],
        ];

        $first = PayrollSheetService::saveSheetDetailed(
            employeeRows: $rows,
            checkedEmployees: $checked,
            notes: $sheet['notes'],
            operationType: 'collection',
            payrollMonth: '2026-12',
            draftEdits: $draftEdits,
            collectionChoices: $choices,
        );

        $this->assertCount(1, $first['executed']);
        $this->assertCount(1, $first['deduction_reserved']);
        $this->assertCount(0, $first['failed']);
        $this->assertCount(0, $first['save_failed']);

        // Simulate dropped response: re-submit the EXACT same new-draft payload (context.record still 0!).
        $replay = PayrollSheetService::saveSheetDetailed(
            employeeRows: $rows,
            checkedEmployees: $checked,
            notes: $sheet['notes'],
            operationType: 'collection',
            payrollMonth: '2026-12',
            draftEdits: $draftEdits,
            collectionChoices: $choices,
        );

        $this->assertCount(2, $replay['already_executed']);
        $this->assertCount(0, $replay['failed']);
        $this->assertCount(0, $replay['save_failed']);
        $this->assertSame(1, FinancialReceipt::count());

        // Different actor replaying the same key must be rejected.
        $savedCol = PayrollRecord::where('employee_id', $empDed->id)->where('operation_type', 'collection')->firstOrFail();
        $otherOwner = $this->makeScopedUser(['disburse_payroll_salary'], $this->companyA, null, linkEmployee: false);
        try {
            PayrollCollectionDeductionService::execute($savedCol, $payrollDed, '600.00', $choices[$empDed->id]['key'], $otherOwner);
            $this->fail('Expected ValidationException when a different actor replays the same key.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('request_key', $e->errors());
        }

        // Cancelled reservation cannot be reapplied with the same key.
        PayrollDeductionSettlementService::cancelReserved($savedCol, $payrollDed, $choices[$empDed->id]['key'], 'Test cancel', $this->owner);
        try {
            PayrollCollectionDeductionService::execute($savedCol->fresh(), $payrollDed->fresh(), '600.00', $choices[$empDed->id]['key'], $this->owner);
            $this->fail('Expected ValidationException when replaying a cancelled reservation.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('request_key', $e->errors());
        }
    }

    public function test_livewire_modal_end_to_end_and_revoked_permission_rejection(): void
    {
        $staff = $this->makeScopedUser(
            ['view_any_payroll_record', 'view_payroll_record', 'disburse_payroll_salary'],
            $this->companyA,
            $this->branchA1,
            linkEmployee: true,
        );

        $emp = $this->makeEmployee($this->companyA, $this->branchA1, 3000);
        $payroll = $this->makeManagedPayroll($emp, '2026-12-01', 3000);
        $collection = $this->makeManagedCollection($emp, '2026-12-01', 800);

        $this->actingAs($staff);

        $component = Livewire::test(ListPayrollRecords::class)
            ->set('operationType', 'collection')
            ->set('payrollMonth', '2026-12')
            ->set('selectedCompanyId', $this->companyA->id)
            ->call('loadSheet')
            ->call('toggleEmployeeCheck', $emp->id)
            ->call('savePayrollSheet');

        $preview = $component->get('collectionPreview');
        $this->assertNotEmpty($preview['id'] ?? null);
        $this->assertFalse($preview['capabilities']['cash']);
        $this->assertTrue($preview['capabilities']['salary_deduction']);
        $this->assertCount(1, $preview['payroll_options'][$emp->id.':'.$this->companyA->id] ?? []);

        // Tampered bank_transfer or unauthorized cash must be rejected at modal boundary before any write.
        $component->call('confirmCollectionMethods', $preview['id'], [
            $emp->id => ['kind' => 'bank_transfer'],
        ]);
        $this->assertSame(0, FinancialReceipt::count());
        $this->assertSame($preview['id'], $component->get('collectionPreview')['id'] ?? null);

        $component->call('confirmCollectionMethods', $preview['id'], [
            $emp->id => ['kind' => 'cash'],
        ]);
        $this->assertSame(0, FinancialReceipt::count());
        $this->assertSame($preview['id'], $component->get('collectionPreview')['id'] ?? null);

        // Forged payroll_record_id when payroll_options is empty must be rejected immediately.
        try {
            PayrollCollectionPreview::choices(
                $preview['rows'],
                [$emp->id => ['kind' => 'salary_deduction', 'payroll_record_id' => 999999, 'amount' => '100.00']],
                $preview['id'],
                [],
            );
            $this->fail('Expected ValidationException when payroll_options is empty.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payroll_record_id', $e->errors());
        }

        $component->call('confirmCollectionMethods', $preview['id'], [
            $emp->id => [
                'kind' => 'salary_deduction',
                'payroll_record_id' => $payroll->id,
                'amount' => '300.00',
            ],
        ]);

        $this->assertSame(300.0, PayrollRecordFinancialService::collectionSummary($collection->fresh())['deduction_reserved']);
        $this->assertSame(500.0, PayrollRecordFinancialService::collectionSummary($collection->fresh())['available_to_settle']);
        $this->assertFalse((bool) ($component->get('checkedEmployees')[$emp->id] ?? false));

        // Revoking permission after preview must block direct execution.
        $staff->revokePermissionTo('disburse_payroll_salary');
        $this->expectException(AuthorizationException::class);
        PayrollCollectionDeductionService::execute($collection->fresh(), $payroll->fresh(), '100.00', 'after-revoke-key', $staff->fresh());
    }

    public function test_zero_cash_batch_confirm_reauthorizes_prior_collection_from_other_branch_and_rolls_back(): void
    {
        $emp = $this->makeEmployee($this->companyA, $this->branchA1, 1000);
        $payroll = $this->makeManagedPayroll($emp, '2026-12-01', 1000);

        // Prior collection record stamped with Branch A2 (outside branch-A1 staff's scope).
        $colBranchA2 = $this->makeManagedCollection($emp, '2026-11-01', 600);
        $metaA2 = $colBranchA2->metadata ?? [];
        $metaA2['branch_id_snapshot'] = $this->branchA2->id;
        $colBranchA2->metadata = $metaA2;
        $colBranchA2->saveQuietly();

        // Owner reserves 600 from colBranchA2 against the 1000 payroll (leaves 400 available).
        $prior = PayrollCollectionDeductionService::execute($colBranchA2, $payroll, '600.00', 'prior-branch-a2', $this->owner);
        $this->assertSame('deduction_reserved', $prior['status']);

        // Current collection record belongs to Branch A1.
        $colBranchA1 = $this->makeManagedCollection($emp, '2026-12-01', 400);

        // Branch-A1-restricted staff has disburse_payroll_salary on Branch A1 only (NOT Branch A2).
        $branchA1Staff = $this->makeScopedUser(
            ['view_any_payroll_record', 'view_payroll_record', 'disburse_payroll_salary'],
            $this->companyA,
            $this->branchA1,
            linkEmployee: true,
        );

        $this->actingAs($branchA1Staff);

        // Attempting to deduct 400 (which would zero out payroll and confirm the prior Branch A2 reservation) must fail and roll back completely!
        try {
            PayrollCollectionDeductionService::execute($colBranchA1, $payroll->fresh(), '400.00', 'new-branch-a1', $branchA1Staff);
            $this->fail('Expected AuthorizationException when confirming prior reservation from another branch.');
        } catch (AuthorizationException) {
            // Expected.
        }

        // Verify complete rollback: new reservation was NOT persisted, and prior reservation remains reserved (not confirmed).
        $this->assertArrayNotHasKey('new-branch-a1', $colBranchA1->fresh()->metadata['salary_deduction_allocations'] ?? []);
        $this->assertArrayNotHasKey('new-branch-a1', $payroll->fresh()->metadata['linked_collection_deductions'] ?? []);
        $this->assertSame('reserved', $colBranchA2->fresh()->metadata['salary_deduction_allocations']['prior-branch-a2']['status']);
        $this->assertSame('reserved', $payroll->fresh()->metadata['linked_collection_deductions']['prior-branch-a2']['status']);
        $this->assertSame(400.0, PayrollRecordFinancialService::payrollSummary($payroll->fresh())['available_for_disbursement']);
    }

    public function test_eligible_payroll_query_separates_branch_cache_when_snapshot_is_null_and_preview_rejects_conflicting_fields(): void
    {
        $empA1 = $this->makeEmployee($this->companyA, $this->branchA1, 2000);
        $empA2 = $this->makeEmployee($this->companyA, $this->branchA2, 2000);

        $payA1 = $this->makeManagedPayroll($empA1, '2026-12-01', 2000);
        $payA2 = $this->makeManagedPayroll($empA2, '2026-12-01', 2000);

        // Explicitly set branch_id_snapshot = null on BOTH payroll records (so resolver falls back to employee->branch_id).
        foreach ([$payA1, $payA2] as $rec) {
            $meta = $rec->metadata ?? [];
            $meta['branch_id_snapshot'] = null;
            $rec->metadata = $meta;
            $rec->saveQuietly();
        }

        $branchA1Staff = $this->makeScopedUser(
            ['view_any_payroll_record', 'view_payroll_record', 'disburse_payroll_salary'],
            $this->companyA,
            $this->branchA1,
            linkEmployee: true,
        );

        $this->actingAs($branchA1Staff);

        $grouped = EligiblePayrollQuery::forTargets([
            ['employee_id' => $empA1->id, 'company_id' => $this->companyA->id],
            ['employee_id' => $empA2->id, 'company_id' => $this->companyA->id],
        ], $branchA1Staff);

        $this->assertSame([$payA1->id], array_column($grouped[$empA1->id.':'.$this->companyA->id] ?? [], 'id'));
        $this->assertArrayNotHasKey($empA2->id.':'.$this->companyA->id, $grouped);

        // Verify PayrollCollectionPreview::choices rejects conflicting kind/method, dual amount representations, and non-integer payroll_record_id.
        $previewRows = [
            $empA1->id => [
                'name' => 'Emp A1',
                'company_name' => 'Alpha Co',
                'context' => [
                    'company' => $this->companyA->id,
                    'month' => '2026-12-01',
                    'record' => 1,
                    'cents' => 50000,
                    'note' => null,
                ],
                'retry' => null,
            ],
        ];

        $invalidPayloads = [
            'conflicting receipt kind and method' => [
                'kind' => 'cash',
                'method' => 'bank_transfer',
            ],
            'conflicting kind and method' => [
                'kind' => 'salary_deduction',
                'method' => 'cash',
                'payroll_record_id' => $payA1->id,
                'amount' => '100.00',
            ],
            'non-integer payroll_record_id' => [
                'kind' => 'salary_deduction',
                'payroll_record_id' => '7.8',
                'amount' => '100.00',
            ],
            'both amount and amount_halalas' => [
                'kind' => 'salary_deduction',
                'payroll_record_id' => $payA1->id,
                'amount' => '500.00',
                'amount_halalas' => 1,
            ],
        ];

        foreach ($invalidPayloads as $label => $payload) {
            try {
                PayrollCollectionPreview::choices($previewRows, [$empA1->id => $payload], 'prev-conflict-test', $grouped);
                $this->fail("Expected ValidationException for: {$label}");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
