<?php

namespace Tests\Feature;

use App\Enums\FinancialPaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Resources\FinancialApprovalRequests\Pages\ViewFinancialApprovalRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Payroll\PayrollApprovalDeductionDetailsService;
use App\Services\Payroll\PayrollApprovalSnapshotService;
use App\Services\Payroll\PayrollCollectionDeductionService;
use App\Services\Payroll\PayrollRecordFinancialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollApprovalDeductionDisplayTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Branch $branch;

    private User $owner;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'trade_name' => 'Approval Deduction Co',
            'legal_name' => 'Approval Deduction Co LLC',
            'status' => 'active',
        ]);

        $this->branch = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Main Branch',
            'status' => 'active',
        ]);

        $this->owner = User::factory()->create([
            'name' => 'Ahmed Reviewer',
            'user_type' => 'owner',
            'status' => 'active',
        ]);

        Owner::create([
            'user_id' => $this->owner->id,
            'company_id' => $this->company->id,
        ]);

        $empUser = User::factory()->create([
            'name' => 'Employee One',
            'user_type' => 'saudi_employee',
            'status' => 'active',
        ]);

        $this->employee = Employee::create([
            'user_id' => $empUser->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'basic_salary' => 1500,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        foreach ([
            'view_any_payroll_record',
            'view_payroll_record',
            'disburse_payroll_salary',
            'submit_financial_request',
            'view_financial_request',
            'view_any_financial_request',
            'approve_financial_request',
            'reject_financial_request',
            'return_financial_request',
            'reroute_financial_request',
            'review_financial_request_treasury',
            'view_any_treasury_transaction',
            'update_treasury_transaction',
        ] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $this->owner->givePermissionTo([
            'view_financial_request',
            'view_any_financial_request',
            'submit_financial_request',
        ]);
    }

    public function test_approval_request_view_displays_breakdown_cards_deduction_column_and_modal_details(): void
    {
        $this->actingAs($this->owner);

        $payroll = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 1500,
            'net_amount' => 1500,
            'remaining_amount' => 1500,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);

        $col1 = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-11-01',
            'basic_salary' => 0,
            'net_amount' => 300,
            'remaining_amount' => 300,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);

        $col2 = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 0,
            'net_amount' => 200,
            'remaining_amount' => 200,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);

        // Reserve two separate collection deductions totaling 500 SAR against the 1,500 SAR salary.
        PayrollCollectionDeductionService::execute($col1, $payroll, '300.00', 'ded-k-1', $this->owner);
        PayrollCollectionDeductionService::execute($col2, $payroll->fresh(), '200.00', 'ded-k-2', $this->owner);

        $freshPayroll = $payroll->fresh();
        $snapshot = PayrollApprovalSnapshotService::buildSnapshot(
            $freshPayroll,
            1000.00,
            FinancialPaymentMethod::CASH,
            '2026-12',
        );
        $fingerprint = PayrollApprovalSnapshotService::computeFingerprint($snapshot);

        // Attach historical display snapshot AFTER fingerprint (must not break fingerprint verification!).
        $snapshot['deduction_details_snapshot'] = PayrollApprovalDeductionDetailsService::captureForPayroll(
            $freshPayroll,
            $snapshot['reserved_deduction_keys'],
        );

        $approvalRequest = FinancialApprovalRequest::create([
            'request_number' => 'FAR-DED-001',
            'source_type' => 'payroll',
            'status' => FinancialApprovalStatus::PENDING_TREASURY->value,
            'submitted_by' => $this->owner->id,
            'submitted_at' => now(),
            'payroll_month' => '2026-12',
            'total_amount' => 1000,
            'version' => 1,
        ]);
        $approvalRequest->companies()->attach($this->company->id);

        $item = FinancialApprovalRequestItem::create([
            'request_id' => $approvalRequest->id,
            'version' => 1,
            'payroll_record_id' => $freshPayroll->id,
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'payroll_month' => '2026-12',
            'employee_name_snapshot' => 'Employee One',
            'net_amount' => 1500,
            'previously_paid_amount' => 0,
            'requested_amount' => 1000,
            'payment_method' => 'cash',
            'data_fingerprint' => $fingerprint,
            'idempotency_key' => 'far:ded:1',
            'status' => FinancialApprovalItemStatus::PENDING->value,
            'snapshot' => $snapshot,
        ]);

        // Verify fingerprint check still passes cleanly with deduction_details_snapshot attached.
        PayrollApprovalSnapshotService::verifyItemMatchesSourceRecord($item, $freshPayroll);

        // Verify service summary & breakdown.
        $breakdown = PayrollApprovalDeductionDetailsService::summarizeTotals($approvalRequest);
        $this->assertSame(1500.0, $breakdown['entitlements']);
        $this->assertSame(500.0, $breakdown['deductions']);
        $this->assertSame(1000.0, $breakdown['requested']);

        // Verify Livewire page renders breakdown cards, deduction column, and opens centered modal with both deductions.
        $component = Livewire::test(ViewFinancialApprovalRequest::class, ['record' => $approvalRequest->id])
            ->assertSee('1,500.00')
            ->assertSee('500.00')
            ->assertSee('1,000.00')
            ->call('openDeductionDetails', $item->id)
            ->assertDispatched('open-modal', id: 'approval-deduction-details');

        $modalData = $component->get('selectedDeductionItemDetails');
        $this->assertSame('Employee One', $modalData['employee_name']);
        $this->assertSame(500.0, $modalData['total_deduction']);
        $this->assertCount(2, $modalData['entries']);
        $this->assertSame([$col1->record_number, $col2->record_number], array_column($modalData['entries'], 'collection_record_number'));
        $this->assertSame('Ahmed Reviewer', $modalData['entries'][0]['executor_name']);
        $this->assertSame('reserved', $modalData['entries'][0]['status']);

        // Renaming executor user AFTER request creation must NOT alter the immutable historical snapshot name.
        $this->owner->update(['name' => 'Renamed Reviewer']);
        $resolvedAfterRename = PayrollApprovalDeductionDetailsService::forItems(collect([$item->fresh()]), $approvalRequest)[$item->id];
        $this->assertSame('Ahmed Reviewer', $resolvedAfterRename['entries'][0]['executor_name']);
        $this->assertFalse($resolvedAfterRename['has_unavailable']);
    }

    public function test_detached_legacy_approval_item_marks_deduction_details_unavailable_and_batch_capture_avoids_n_plus_one(): void
    {
        $this->actingAs($this->owner);

        // 1) Legacy item without deduction_details_snapshot whose payroll record is detached (null/deleted).
        $approvalRequest = FinancialApprovalRequest::create([
            'request_number' => 'FAR-DED-003',
            'source_type' => 'payroll',
            'status' => FinancialApprovalStatus::PENDING_TREASURY->value,
            'submitted_by' => $this->owner->id,
            'submitted_at' => now(),
            'payroll_month' => '2026-12',
            'total_amount' => 1000,
            'version' => 1,
        ]);

        $detachedPayroll = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-10-01',
            'basic_salary' => 1500,
            'net_amount' => 1500,
            'remaining_amount' => 1500,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);

        $item = FinancialApprovalRequestItem::create([
            'request_id' => $approvalRequest->id,
            'version' => 1,
            'payroll_record_id' => $detachedPayroll->id,
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'payroll_month' => '2026-10',
            'employee_name_snapshot' => 'Employee One',
            'net_amount' => 1500,
            'previously_paid_amount' => 0,
            'requested_amount' => 1000,
            'payment_method' => 'cash',
            'data_fingerprint' => str_repeat('b', 64),
            'idempotency_key' => 'far:ded:3',
            'status' => FinancialApprovalItemStatus::PENDING->value,
            'snapshot' => [
                'reserved_deduction_keys' => ['missing-key-1', 'missing-key-2'],
            ],
        ]);

        $resolved = PayrollApprovalDeductionDetailsService::forItems(collect([$item]), $approvalRequest)[$item->id];
        $this->assertTrue($resolved['has_unavailable']);
        $this->assertCount(2, $resolved['entries']);
        $this->assertTrue($resolved['entries'][0]['unavailable']);
        $this->assertSame('unavailable', $resolved['entries'][0]['status']);
        $this->assertNull($resolved['entries'][0]['deduction_amount']);

        // 2) Batched captureForPayrolls runs at most 2 queries regardless of number of payroll records.
        $pay1 = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-08-01',
            'basic_salary' => 1000,
            'net_amount' => 1000,
            'remaining_amount' => 1000,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);
        $col1 = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-08-01',
            'basic_salary' => 0,
            'net_amount' => 200,
            'remaining_amount' => 200,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);
        PayrollCollectionDeductionService::execute($col1, $pay1, '200.00', 'batch-k-1', $this->owner);

        $pay2 = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-09-01',
            'basic_salary' => 1000,
            'net_amount' => 1000,
            'remaining_amount' => 1000,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);
        $col2 = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-09-01',
            'basic_salary' => 0,
            'net_amount' => 300,
            'remaining_amount' => 300,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);
        PayrollCollectionDeductionService::execute($col2, $pay2, '300.00', 'batch-k-2', $this->owner);

        $pay1Fresh = $pay1->fresh();
        $pay2Fresh = $pay2->fresh();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $snapshots = PayrollApprovalDeductionDetailsService::captureForPayrolls(
            collect([$pay1->id => $pay1Fresh, $pay2->id => $pay2Fresh]),
            [$pay1->id => ['batch-k-1'], $pay2->id => ['batch-k-2']],
        );
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, $queries);
        $this->assertCount(1, $snapshots[$pay1->id] ?? []);
        $this->assertCount(1, $snapshots[$pay2->id] ?? []);
    }

    public function test_historical_approval_item_without_deduction_details_snapshot_still_resolves_from_keys(): void
    {
        $this->actingAs($this->owner);

        $payroll = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'payroll',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 1500,
            'net_amount' => 1500,
            'remaining_amount' => 1500,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);

        $col = PayrollRecordFinancialService::activate(PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'operation_type' => 'collection',
            'payroll_month' => '2026-12-01',
            'basic_salary' => 0,
            'net_amount' => 500,
            'remaining_amount' => 500,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]), $this->owner);

        PayrollCollectionDeductionService::execute($col, $payroll, '500.00', 'legacy-key-1', $this->owner);
        $freshPayroll = $payroll->fresh();

        // Snapshot WITHOUT deduction_details_snapshot (simulating already-existing pending requests).
        $snapshot = PayrollApprovalSnapshotService::buildSnapshot(
            $freshPayroll,
            1000.00,
            FinancialPaymentMethod::CASH,
            '2026-12',
        );

        $approvalRequest = FinancialApprovalRequest::create([
            'request_number' => 'FAR-DED-002',
            'source_type' => 'payroll',
            'status' => FinancialApprovalStatus::PENDING_TREASURY->value,
            'submitted_by' => $this->owner->id,
            'submitted_at' => now(),
            'payroll_month' => '2026-12',
            'total_amount' => 1000,
            'version' => 1,
        ]);

        $item = FinancialApprovalRequestItem::create([
            'request_id' => $approvalRequest->id,
            'version' => 1,
            'payroll_record_id' => $freshPayroll->id,
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'payroll_month' => '2026-12',
            'employee_name_snapshot' => 'Employee One',
            'net_amount' => 1500,
            'previously_paid_amount' => 0,
            'requested_amount' => 1000,
            'payment_method' => 'cash',
            'data_fingerprint' => PayrollApprovalSnapshotService::computeFingerprint($snapshot),
            'idempotency_key' => 'far:ded:2',
            'status' => FinancialApprovalItemStatus::PENDING->value,
            'snapshot' => $snapshot,
        ]);

        $resolved = PayrollApprovalDeductionDetailsService::forItems(collect([$item]), $approvalRequest)[$item->id];
        $this->assertSame(500.0, $resolved['total_deduction']);
        $this->assertCount(1, $resolved['entries']);
        $this->assertSame($col->record_number, $resolved['entries'][0]['collection_record_number']);
        $this->assertSame('2026-12', $resolved['entries'][0]['collection_month']);
        $this->assertSame(500.0, $resolved['entries'][0]['collection_due_amount']);
        $this->assertSame('Ahmed Reviewer', $resolved['entries'][0]['executor_name']);
        $this->assertSame('reserved', $resolved['entries'][0]['status']);
    }
}
