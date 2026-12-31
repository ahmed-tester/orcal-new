<?php

namespace Tests\Feature;

use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Owner;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\UnifiedAuditLog;
use App\Models\User;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\PayrollCollectionReceiptConnector;
use App\Services\Payroll\PayrollCollectionDeletionService;
use App\Services\Payroll\PayrollRecordFinancialService;
use App\Services\Payroll\PayrollSheetService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PayrollCollectionDeletionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $otherCompany;

    private Branch $branchA;

    private Branch $branchB;

    private Branch $otherBranch;

    private User $owner;

    private Employee $ownerEmployee;

    public function createApplication()
    {
        $database = dirname(__DIR__, 2).'/storage/framework/testing/payroll_collection_deletion.sqlite';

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
            'trade_name' => 'Collection Deletion Co',
            'legal_name' => 'Collection Deletion Co LLC',
            'status' => 'active',
        ]);

        $this->otherCompany = Company::create([
            'trade_name' => 'Other Deletion Co',
            'legal_name' => 'Other Deletion Co LLC',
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

        $this->otherBranch = Branch::create([
            'company_id' => $this->otherCompany->id,
            'name' => 'Other Branch',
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
            'delete_payroll_record',
            'record_service_receipt',
            'confirm_service_receipt',
            'reverse_financial_transaction',
        ] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $this->owner->givePermissionTo([
            'view_any_payroll_record',
            'create_payroll_record',
            'update_payroll_record',
            'delete_payroll_record',
            'record_service_receipt',
            'confirm_service_receipt',
            'reverse_financial_transaction',
        ]);
    }

    protected function tearDown(): void
    {
        PayrollRecord::clearDeletedRecordNumbersCache();
        parent::tearDown();
    }

    public function test_deletes_managed_collection_with_multiple_rejected_bank_transfers_archives_receipts_and_reserves_number(): void
    {
        $this->actingAs($this->owner);

        $emp = $this->makeEmployee($this->branchA);
        $record = $this->makeCollectionRecord($emp, '2027-01-01', 600.0);
        $originalRecordId = (int) $record->id;
        $originalRecordNumber = (string) $record->record_number;

        $receipt1 = $this->recordAndRejectBankTransfer($record, 250.0, 'First rejected transfer');
        $receipt2 = $this->recordAndRejectBankTransfer($record, 350.0, 'Second rejected transfer');

        $record->refresh();
        $this->assertTrue(PayrollCollectionDeletionService::canDeleteFromUi($record, $this->owner));
        $this->assertTrue(PayrollCollectionDeletionService::hasRejectedTransfersToArchive($record));

        $this->assertTrue(PayrollCollectionDeletionService::delete($record, $this->owner));
        $this->assertNull(PayrollRecord::find($originalRecordId));

        foreach ([$receipt1, $receipt2] as $receipt) {
            $fresh = FinancialReceipt::findOrFail($receipt->id);
            $this->assertSame(0, (int) $fresh->source_id);
            $this->assertSame(FinancialReceiptStatus::CANCELLED, $fresh->status);
            $this->assertTrue($fresh->isArchivedDeletedPayrollSource());
            $archived = $fresh->archivedPayrollSource();
            $this->assertNotNull($archived);
            $this->assertSame($originalRecordId, $archived['record_id']);
            $this->assertSame($originalRecordNumber, $archived['record_number']);
            $this->assertSame((int) $this->owner->id, $archived['deleted_by']);
        }

        // Archived receipts are frozen and cannot be mutated back into active sources.
        try {
            $archivedReceipt = FinancialReceipt::findOrFail($receipt1->id);
            $archivedReceipt->update(['source_id' => 999]);
            $this->fail('Expected archived receipt update to be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('source_id', $e->errors());
        }

        // Connector throws ValidationException instead of ModelNotFoundException.
        $connector = app(PayrollCollectionReceiptConnector::class);
        foreach ([0, $originalRecordId] as $deletedSourceId) {
            try {
                $connector->find($deletedSourceId);
                $this->fail('Expected ValidationException for deleted source.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('source_id', $e->errors());
            }
        }

        // Audit log recorded with full metadata.
        $audit = UnifiedAuditLog::query()
            ->where('action_type', 'payroll_collection_record_deleted')
            ->where('company_id', $this->company->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($originalRecordNumber, $audit->payload['record_number'] ?? null);
        $this->assertCount(2, $audit->payload['archived_rejected_receipts'] ?? []);

        // New records never reuse the deleted record_number:
        // - deletedRecordNumbersForCompany() runs 1 bulk audit scan (cached statically for subsequent creates).
        // - isDeletedRecordNumberLive() runs 1 targeted payload->record_number check per candidate (3 total).
        PayrollRecord::clearDeletedRecordNumbersCache();
        DB::enableQueryLog();
        $new1 = $this->makeCollectionRecord($emp, '2027-01-01', 600.0);
        $new2 = $this->makeCollectionRecord($this->makeEmployee($this->branchA), '2027-01-01', 400.0);
        $new3 = $this->makeCollectionRecord($this->makeEmployee($this->branchA), '2027-01-01', 300.0);
        $auditLogQueries = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains((string) $q['query'], 'unified_audit_logs'));
        $bulkAuditScans = $auditLogQueries
            ->reject(fn (array $q): bool => str_contains((string) $q['query'], 'record_number'))
            ->count();
        $liveCandidateChecks = $auditLogQueries
            ->filter(fn (array $q): bool => str_contains((string) $q['query'], 'record_number'))
            ->count();
        DB::disableQueryLog();

        $this->assertNotSame($originalRecordNumber, $new1->record_number);
        $this->assertNotSame($originalRecordNumber, $new2->record_number);
        $this->assertNotSame($originalRecordNumber, $new3->record_number);
        $this->assertSame(1, $bulkAuditScans);
        $this->assertSame(3, $liveCandidateChecks);

        // New receipt does not reuse archived receipt numbers.
        $freshReceipt = FinancialReceiptService::recordFor(
            FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
            (int) $new1->id,
            [
                'request_key' => FinancialReceiptService::newRequestKey(),
                'amount' => 100.0,
                'payment_method' => FinancialPaymentMethod::CASH->value,
            ],
            $this->owner,
        );
        $this->assertNotSame($receipt1->receipt_number, $freshReceipt->receipt_number);
        $this->assertNotSame($receipt2->receipt_number, $freshReceipt->receipt_number);
    }

    public function test_sheet_delete_employee_record_uses_unified_service_for_rejected_transfer(): void
    {
        $this->actingAs($this->owner);

        $emp = $this->makeEmployee($this->branchA);
        $record = $this->makeCollectionRecord($emp, '2027-02-01', 500.0);
        $receipt = $this->recordAndRejectBankTransfer($record, 500.0, 'Wrong employee on sheet');

        $deleted = PayrollSheetService::deleteEmployeeRecord(
            employeeId: (int) $emp->id,
            operationType: 'collection',
            payrollMonth: '2027-02',
            recordId: (int) $record->id,
        );

        $this->assertTrue($deleted);
        $this->assertNull(PayrollRecord::find($record->id));

        $archived = FinancialReceipt::findOrFail($receipt->id);
        $this->assertTrue($archived->isArchivedDeletedPayrollSource());
        $this->assertSame((int) $record->id, $archived->archivedPayrollSource()['record_id'] ?? null);
    }

    public function test_blocks_deletion_for_pending_confirmed_reversed_mixed_deduction_approval_and_legacy_anomalies(): void
    {
        $this->actingAs($this->owner);

        // 1. Pending bank transfer
        $empPending = $this->makeEmployee($this->branchA);
        $pendingRec = $this->makeCollectionRecord($empPending, '2027-03-01', 400.0);
        FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $pendingRec->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 400.0,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
        ], $this->owner);
        $this->assertDeletionBlocked($pendingRec->refresh());

        // 2. Confirmed cash collection
        $empCash = $this->makeEmployee($this->branchA);
        $cashRec = $this->makeCollectionRecord($empCash, '2027-03-01', 400.0);
        $cashReceipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $cashRec->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 400.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $this->owner);
        $this->assertDeletionBlocked($cashRec->refresh());

        // 3. Reversed receipt
        FinancialReceiptService::reverse($cashReceipt, 'Cash reversed for test', $this->owner);
        $this->assertDeletionBlocked($cashRec->refresh());

        // 4. Mixed: 1 rejected bank transfer + 1 confirmed cash receipt
        $empMixed = $this->makeEmployee($this->branchA);
        $mixedRec = $this->makeCollectionRecord($empMixed, '2027-03-01', 700.0);
        $this->recordAndRejectBankTransfer($mixedRec, 300.0, 'Rejected part');
        FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $mixedRec->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 400.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $this->owner);
        $this->assertDeletionBlocked($mixedRec->refresh());

        // 5. Salary deduction allocation
        $empDed = $this->makeEmployee($this->branchA);
        $dedRec = $this->makeCollectionRecord($empDed, '2027-03-01', 500.0);
        $dedRec = PayrollRecordFinancialService::ensureManaged($dedRec, $this->owner);
        $meta = $dedRec->metadata ?? [];
        $meta['salary_deduction_allocations'] = ['k1' => ['status' => 'reserved', 'amount' => 200.0]];
        $dedRec->metadata = $meta;
        $dedRec->saveQuietly();
        $this->assertDeletionBlocked($dedRec->refresh());

        // 6. Active approval request
        $empAppr = $this->makeEmployee($this->branchA);
        $apprRec = $this->makeCollectionRecord($empAppr, '2027-03-01', 500.0);
        $approvalReq = FinancialApprovalRequest::create([
            'request_number' => 'FAR-TEST-0001',
            'payroll_month' => '2027-03',
            'submitted_by' => $this->owner->id,
            'submitted_at' => now(),
            'status' => FinancialApprovalStatus::PENDING_TREASURY->value,
            'total_amount' => 500.0,
            'employees_count' => 1,
        ]);
        FinancialApprovalRequestItem::create([
            'request_id' => $approvalReq->id,
            'version' => 1,
            'payroll_record_id' => $apprRec->id,
            'employee_id' => $empAppr->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'payroll_month' => '2027-03',
            'employee_name_snapshot' => 'Test Emp',
            'net_amount' => 500.0,
            'requested_amount' => 500.0,
            'data_fingerprint' => str_repeat('a', 64),
            'idempotency_key' => 'fari-test-1',
            'status' => FinancialApprovalItemStatus::PENDING->value,
        ]);
        $this->assertDeletionBlocked($apprRec->refresh());

        // 7. Legacy non-managed record with anomalous rejected receipt
        $empLegacy = $this->makeEmployee($this->branchA);
        $legacyRec = $this->makeCollectionRecord($empLegacy, '2027-03-01', 500.0);
        FinancialReceipt::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'source_type' => FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
            'source_id' => $legacyRec->id,
            'request_key' => FinancialReceiptService::newRequestKey(),
            'payer_name' => 'Legacy',
            'amount' => 500.0,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            'status' => FinancialReceiptStatus::CANCELLED->value,
            'created_by' => $this->owner->id,
            'metadata' => ['payroll_bank_rejected' => true],
        ]);
        $this->assertFalse($legacyRec->isManaged());
        $this->assertDeletionBlocked($legacyRec->refresh());
    }

    public function test_enforces_permission_branch_scope_corrupt_branch_and_observer_bypass_guards(): void
    {
        $this->actingAs($this->owner);

        // Staff restricted to Branch A with delete_payroll_record
        $staffBranchA = User::factory()->create([
            'user_type' => 'employee',
            'status' => 'active',
        ]);
        Employee::create([
            'user_id' => $staffBranchA->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'basic_salary' => 4000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $staffBranchA->givePermissionTo(['view_any_payroll_record', 'delete_payroll_record']);

        // Record created with employee in Branch B, rejected transfer stored with Branch B,
        // then employee moved to Branch A: Branch A staff MUST NOT delete Branch B's receipt.
        $empMoved = $this->makeEmployee($this->branchB);
        $recordB = $this->makeCollectionRecord($empMoved, '2027-04-01', 500.0);
        $receiptB = $this->recordAndRejectBankTransfer($recordB, 500.0, 'Rejected on B');
        $empMoved->update(['branch_id' => $this->branchA->id]);
        $recordB->refresh();

        $this->assertFalse(PayrollCollectionDeletionService::canDeleteFromUi($recordB, $staffBranchA));
        $this->expectException(AuthorizationException::class);
        try {
            PayrollCollectionDeletionService::delete($recordB, $staffBranchA);
        } finally {
            $this->assertNotNull(PayrollRecord::find($recordB->id));
            $this->assertSame((int) $recordB->id, (int) FinancialReceipt::findOrFail($receiptB->id)->source_id);
        }
    }

    public function test_blocks_branchless_receipt_for_branch_restricted_staff_and_corrupt_branch_for_super_admin(): void
    {
        $this->actingAs($this->owner);

        $staffBranchA = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
        Employee::create([
            'user_id' => $staffBranchA->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'basic_salary' => 4000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
        $staffBranchA->givePermissionTo(['view_any_payroll_record', 'delete_payroll_record']);

        $empNoBranch = $this->makeEmployee(null);
        $recNoBranch = $this->makeCollectionRecord($empNoBranch, '2027-05-01', 300.0);
        $this->recordAndRejectBankTransfer($recNoBranch, 300.0, 'Branchless rejection');
        $empNoBranch->update(['branch_id' => $this->branchA->id]);
        $recNoBranch->refresh();

        $this->assertFalse(PayrollCollectionDeletionService::canDeleteFromUi($recNoBranch, $staffBranchA));
        try {
            PayrollCollectionDeletionService::delete($recNoBranch, $staffBranchA);
            $this->fail('Expected AuthorizationException for branchless receipt with branch-restricted staff.');
        } catch (AuthorizationException) {
            $this->assertNotNull(PayrollRecord::find($recNoBranch->id));
        }

        // Corrupt cross-company branch_id blocked even for Super Admin.
        $superAdmin = User::factory()->create(['user_type' => 'super_admin', 'status' => 'active']);
        $empCorrupt = $this->makeEmployee($this->branchA);
        $recCorrupt = $this->makeCollectionRecord($empCorrupt, '2027-05-01', 350.0);
        $corruptReceipt = $this->recordAndRejectBankTransfer($recCorrupt, 350.0, 'Before corruption');
        DB::table('financial_receipts')
            ->where('id', $corruptReceipt->id)
            ->update(['branch_id' => $this->otherBranch->id]);

        $this->assertFalse(PayrollCollectionDeletionService::canDeleteFromUi($recCorrupt->refresh(), $superAdmin));
        try {
            PayrollCollectionDeletionService::delete($recCorrupt->refresh(), $superAdmin);
            $this->fail('Expected ValidationException for cross-company branch on receipt.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('branch_id', $e->errors());
        }

        // Direct bypass via $record->delete() and $receipt->update(['source_id' => 0]) are both blocked.
        $empBypass = $this->makeEmployee($this->branchA);
        $recBypass = $this->makeCollectionRecord($empBypass, '2027-05-01', 200.0);
        $receiptBypass = $this->recordAndRejectBankTransfer($recBypass, 200.0, 'Bypass guard test');

        try {
            $recBypass->refresh()->delete();
            $this->fail('Expected PayrollRecordObserver to block direct delete.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payroll_record', $e->errors());
        }

        try {
            $receiptBypass->refresh()->update(['source_id' => 0]);
            $this->fail('Expected FinancialReceipt::updating to block unauthorized source_id = 0.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('source_id', $e->errors());
        }
    }

    public function test_rollback_restores_record_receipts_and_does_not_pollute_reserved_number_cache(): void
    {
        $this->actingAs($this->owner);

        $emp = $this->makeEmployee($this->branchA);
        $record = $this->makeCollectionRecord($emp, '2027-06-01', 450.0);
        $receipt = $this->recordAndRejectBankTransfer($record, 450.0, 'Rollback test');
        $recordNumber = (string) $record->record_number;

        // Pre-warm cache before deletion attempt.
        $this->assertNotContains($recordNumber, PayrollRecord::deletedRecordNumbersForCompany((int) $this->company->id));

        $shouldFail = true;
        UnifiedAuditLog::creating(function (UnifiedAuditLog $log) use (&$shouldFail): void {
            if ($shouldFail && $log->action_type === 'payroll_collection_record_deleted') {
                $shouldFail = false;
                throw new \RuntimeException('Simulated audit failure');
            }
        });

        try {
            PayrollCollectionDeletionService::delete($record->refresh(), $this->owner);
            $this->fail('Expected simulated audit failure to roll back deletion.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated audit failure', $e->getMessage());
        }

        // Full rollback verified: record intact, receipt unarchived, cache unpolluted.
        $this->assertNotNull(PayrollRecord::find($record->id));
        $freshReceipt = FinancialReceipt::findOrFail($receipt->id);
        $this->assertSame((int) $record->id, (int) $freshReceipt->source_id);
        $this->assertArrayNotHasKey('deleted_source', $freshReceipt->metadata ?? []);
        $this->assertNotContains($recordNumber, PayrollRecord::deletedRecordNumbersForCompany((int) $this->company->id));
    }

    public function test_concurrent_new_collection_blocks_stale_delete_and_deleted_record_blocks_new_collection(): void
    {
        $this->actingAs($this->owner);

        // Case A: Stale record reference in memory while a new cash collection lands concurrently.
        $empA = $this->makeEmployee($this->branchA);
        $staleRecord = $this->makeCollectionRecord($empA, '2027-07-01', 500.0);
        $this->recordAndRejectBankTransfer($staleRecord, 500.0, 'Rejected first');
        $staleCopy = $staleRecord->fresh();

        FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $staleRecord->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 500.0,
            'payment_method' => FinancialPaymentMethod::CASH->value,
        ], $this->owner);

        try {
            PayrollCollectionDeletionService::delete($staleCopy, $this->owner);
            $this->fail('Expected locked re-check to reject deletion after concurrent collection.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payroll_record', $e->errors());
        }
        $this->assertNotNull(PayrollRecord::find($staleRecord->id));

        // Case B: Record deleted first, then concurrent collection attempt fails cleanly with ValidationException.
        $empB = $this->makeEmployee($this->branchA);
        $deletedRecord = $this->makeCollectionRecord($empB, '2027-07-01', 500.0);
        $this->recordAndRejectBankTransfer($deletedRecord, 500.0, 'Rejected before delete');
        $deletedId = (int) $deletedRecord->id;

        $this->assertTrue(PayrollCollectionDeletionService::delete($deletedRecord, $this->owner));

        try {
            FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $deletedId, [
                'request_key' => FinancialReceiptService::newRequestKey(),
                'amount' => 500.0,
                'payment_method' => FinancialPaymentMethod::CASH->value,
            ], $this->owner);
            $this->fail('Expected ValidationException when collecting against deleted record.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('source_id', $e->errors());
        }
    }

    public function test_table_eager_loading_prevents_n_plus_one_queries_for_ui_deletion_checks(): void
    {
        $this->actingAs($this->owner);

        for ($i = 0; $i < 4; $i++) {
            $emp = $this->makeEmployee($this->branchA);
            $rec = $this->makeCollectionRecord($emp, '2027-08-01', 300.0);
            $this->recordAndRejectBankTransfer($rec, 300.0, "Rejected #{$i}");
        }

        $loaded = PayrollRecord::query()
            ->where('company_id', $this->company->id)
            ->whereDate('payroll_month', '2027-08-01')
            ->with([
                'financialReceipts' => fn ($q) => $q
                    ->select(['id', 'company_id', 'branch_id', 'source_type', 'source_id', 'payment_method', 'status', 'metadata'])
                    ->with('branch:id,company_id')
                    ->withExists('handoverItems as has_handover_items'),
            ])
            ->withExists([
                'payments as has_payroll_payments',
                'approvalRequestItems as has_active_approval_request' => fn ($q) => $q
                    ->where('status', FinancialApprovalItemStatus::PENDING->value)
                    ->whereHas('request', fn ($r) => $r->whereIn('status', [
                        FinancialApprovalStatus::PENDING_TREASURY->value,
                        FinancialApprovalStatus::PENDING_MANAGER->value,
                    ])),
            ])
            ->get();

        $this->assertCount(4, $loaded);

        DB::enableQueryLog();
        foreach ($loaded as $record) {
            $this->assertTrue(PayrollCollectionDeletionService::canDeleteFromUi($record, $this->owner));
        }
        $perRowReceiptQueries = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains((string) $q['query'], 'financial_receipts')
                || str_contains((string) $q['query'], 'cash_handover_items')
                || str_contains((string) $q['query'], 'branches'))
            ->count();
        DB::disableQueryLog();

        $this->assertSame(0, $perRowReceiptQueries);
    }

    private function makeEmployee(?Branch $branch): Employee
    {
        $user = User::factory()->create([
            'user_type' => 'employee',
            'status' => 'active',
        ]);

        return Employee::create([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'branch_id' => $branch?->id,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);
    }

    private function makeCollectionRecord(Employee $employee, string $monthDate, float $amount): PayrollRecord
    {
        return PayrollRecord::create([
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'operation_type' => 'collection',
            'payroll_month' => $monthDate,
            'record_date' => now()->toDateString(),
            'basic_salary' => 0,
            'net_amount' => $amount,
            'paid_amount' => 0,
            'remaining_amount' => $amount,
            'payment_status' => PaymentStatus::UNPAID,
            'created_by' => $this->owner->id,
        ]);
    }

    private function recordAndRejectBankTransfer(PayrollRecord $record, float $amount, string $reason): FinancialReceipt
    {
        $receipt = FinancialReceiptService::recordFor(
            FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
            (int) $record->id,
            [
                'request_key' => FinancialReceiptService::newRequestKey(),
                'amount' => $amount,
                'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
            ],
            $this->owner,
        );

        return FinancialReceiptService::rejectPayrollBankTransfer($record, (int) $receipt->id, $reason, $this->owner);
    }

    private function assertDeletionBlocked(PayrollRecord $record): void
    {
        $this->assertFalse(PayrollCollectionDeletionService::canDeleteFromUi($record, $this->owner));

        try {
            PayrollCollectionDeletionService::delete($record, $this->owner);
            $this->fail("Expected deletion of record #{$record->id} to be blocked.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payroll_record', $e->errors());
        }

        $this->assertNotNull(PayrollRecord::find($record->id));
    }
}
