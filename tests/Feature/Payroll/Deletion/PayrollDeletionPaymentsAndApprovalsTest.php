<?php

namespace Tests\Feature\Payroll\Deletion;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedSuspenseAmount;
use App\Models\User;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Payroll\FinancialApprovalService;
use App\Services\Payroll\PayrollDeductionSettlementService;
use App\Services\Payroll\PayrollRecordDeletionService;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Payroll\Deletion\Concerns\CreatesPayrollDeletionFixtures;
use Tests\TestCase;

class PayrollDeletionPaymentsAndApprovalsTest extends TestCase
{
    use CreatesPayrollDeletionFixtures;

    public function test_permanent_deletion_of_disbursed_payroll_archives_payment_and_approval_item_and_preserves_shared_request(): void
    {
        $this->seedTreasury($this->company->id, 10000);

        $otherUser = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
        $otherEmp = Employee::create([
            'user_id' => $otherUser->id,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'basic_salary' => 3000,
            'daily_work_hours' => 8,
            'status' => 'active',
        ]);

        $payroll1 = $this->createManagedRecord('payroll', 4000, $this->employee, '2026-11-01');
        $payroll2 = $this->createManagedRecord('payroll', 3000, $otherEmp, '2026-11-01');

        $req = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll1->id, 'amount' => 4000, 'payment_method' => FinancialPaymentMethod::CASH->value],
            ['payroll_record_id' => $payroll2->id, 'amount' => 3000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-11', attemptKey: 'attempt:shared-req-1');

        $reviewed = FinancialApprovalService::approveByTreasury($req, $this->owner);
        $executed = FinancialApprovalService::approveByManager($reviewed, $this->owner);
        $this->assertSame(FinancialApprovalStatus::EXECUTED, $executed->status);
        $this->assertSame(3000.0, FinancialTreasuryService::balance($this->company->id));

        $payment1 = PayrollPayment::where('payroll_record_id', $payroll1->id)->firstOrFail();
        $item1 = FinancialApprovalRequestItem::where('payroll_record_id', $payroll1->id)->firstOrFail();
        $item2 = FinancialApprovalRequestItem::where('payroll_record_id', $payroll2->id)->firstOrFail();

        $preview = PayrollRecordDeletionService::preview([$payroll1->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(4000.0, $preview['company_impacts'][0]['incoming']);
        $this->assertSame(7000.0, $preview['company_impacts'][0]['balance_after']);

        PayrollRecordDeletionService::execute([$payroll1->id], 'Wrong payroll record', $this->superAdmin, $preview['fingerprint']);

        $this->assertDatabaseMissing('payroll_records', ['id' => $payroll1->id]);
        $this->assertDatabaseHas('payroll_records', ['id' => $payroll2->id]);
        $this->assertSame(7000.0, FinancialTreasuryService::balance($this->company->id));

        // Archived payment & approval item stay frozen with null payroll_record_id and snapshot.
        $payment1->refresh();
        $this->assertNull($payment1->payroll_record_id);
        $this->assertTrue($payment1->isArchivedDeletedPayrollSource());
        $this->assertSame($payroll1->record_number, $payment1->archivedPayrollSource()['record_number']);

        $item1->refresh();
        $this->assertNull($item1->payroll_record_id);
        $this->assertTrue($item1->isArchivedDeletedPayrollSource());
        $this->assertSame($payroll1->record_number, $item1->archivedPayrollSource()['record_number']);

        // Shared approval request totals & other employee's item remain untouched.
        $executed->refresh();
        $this->assertSame(7000.0, (float) $executed->total_amount);
        $this->assertThrows(fn () => $executed->delete(), ValidationException::class);
        $this->assertModelExists($executed);
        $this->assertModelExists($item1);
        $this->assertSame($payroll2->id, (int) $item2->fresh()->payroll_record_id);

        // Archived payment & item are immutable against edits, re-linking, and deletion.
        $this->assertThrows(fn () => $payment1->update(['payroll_record_id' => $payroll2->id]), ValidationException::class);
        $this->assertThrows(fn () => $payment1->delete(), ValidationException::class);
        $this->assertThrows(fn () => $item1->update(['payroll_record_id' => $payroll2->id]), ValidationException::class);
        $this->assertThrows(fn () => $item1->delete(), ValidationException::class);
    }

    public function test_pending_header_blocks_both_sides_even_when_its_item_is_cancelled(): void
    {
        $this->seedTreasury($this->company->id, 5000);
        $payroll = $this->createManagedRecord('payroll', 5000);
        $collection = $this->createManagedRecord('collection', 1000);
        PayrollDeductionSettlementService::reserve($collection, $payroll, 1000, 'ded-pending', $this->owner);
        $request = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 4000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-11', attemptKey: 'attempt:pending-header');
        $this->assertTrue($request->status->isPending());
        FinancialApprovalRequestItem::where('request_id', $request->id)
            ->update(['status' => FinancialApprovalItemStatus::CANCELLED->value]);

        foreach ([$payroll, $collection] as $record) {
            $preview = PayrollRecordDeletionService::preview([$record->id], $this->superAdmin);
            $this->assertContains('active_approval_request', array_column($preview['blockers'], 'code'));
            $this->assertThrows(
                fn () => PayrollRecordDeletionService::execute([$record->id], 'Pending header', $this->superAdmin, $preview['fingerprint']),
                ValidationException::class,
            );
        }
    }

    public function test_missing_payment_request_key_blocks_both_request_and_ledger_matching(): void
    {
        $this->seedTreasury($this->company->id, 5000);
        $record = $this->createManagedRecord('payroll', 1000);
        $request = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $record->id, 'amount' => 1000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-11', attemptKey: 'missing-payment-key');
        FinancialApprovalService::approveByManager(FinancialApprovalService::approveByTreasury($request, $this->owner), $this->owner);
        $payment = $record->payments()->firstOrFail();
        $meta = $payment->metadata;
        unset($meta['request_key']);
        $payment->metadata = $meta;
        $payment->saveQuietly();
        $this->assertBlocked($record, 'unresolved_payroll_transfer');
        $this->assertBlocked($record, 'invalid_treasury_transaction');
        $this->assertSame(4000.0, FinancialTreasuryService::balance($this->company->id));
    }

    public function test_vetoed_archive_and_audit_roll_back_all_documents_balances_and_numbers(): void
    {
        [$collection, $receipt, $handover, $suspenseId] = $this->createHandoverWithSurplus();
        $payroll = $this->createManagedRecord('payroll', 1000);
        $request = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 1000, 'payment_method' => 'cash'],
        ], $this->owner, '2026-11', attemptKey: 'attempt:rollback');
        FinancialApprovalService::approveByManager(FinancialApprovalService::approveByTreasury($request, $this->owner), $this->owner);
        $payment = PayrollPayment::where('payroll_record_id', $payroll->id)->firstOrFail();
        $item = $request->items()->firstOrFail();
        $ids = [$collection->id, $payroll->id];
        $preview = PayrollRecordDeletionService::preview($ids, $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $before = PayrollRecord::deletedRecordNumbersForCompany($this->company->id);
        $movements = TreasuryTransaction::count();
        $stage = null;
        PayrollPayment::saving(static function ($row) use (&$stage) {
            if ($stage === 'payment' && $row->payroll_record_id === null) {
                return false;
            }
        });
        FinancialApprovalRequestItem::saving(static function ($row) use (&$stage) {
            if ($stage === 'item' && $row->payroll_record_id === null) {
                return false;
            }
        });
        PayrollRecord::deleting(static function ($row) use (&$stage, $payroll) {
            if ($stage === 'delete' && $row->is($payroll)) {
                return false;
            }
        });
        FinancialReceipt::saving(static function ($row) use (&$stage) {
            if ($stage === 'receipt' && (int) $row->source_id === 0) {
                return false;
            }
        });
        UnifiedAuditLog::creating(static function ($row) use (&$stage, $payroll) {
            if ($stage === 'audit' && $row->action_type === 'payroll_record_deleted_permanently'
                && (int) $row->auditable_id === (int) $payroll->id) {
                return false;
            }
        });

        foreach (['payment', 'item', 'delete', 'receipt', 'audit'] as $stage) {
            try {
                PayrollRecordDeletionService::execute($ids, 'Test rollback', $this->superAdmin, $preview['fingerprint']);
                $this->fail("The $stage veto was ignored.");
            } catch (ValidationException $e) {
                $key = $stage === 'delete' ? 'delete_failed' : 'write_failed';
                $this->assertSame(__('finance.payroll_records.permanent_deletion.errors.'.$key), $e->getMessage());
            }
            $this->assertModelExists($payroll);
            $this->assertModelExists($collection);
            $this->assertSame($collection->id, (int) $receipt->fresh()->source_id);
            $this->assertSame(FinancialReceiptStatus::CONFIRMED, $receipt->fresh()->status);
            $this->assertSame(FinancialHandoverStatus::CONFIRMED, $handover->fresh()->status);
            $this->assertSame('pending', UnifiedSuspenseAmount::findOrFail($suspenseId)->status);
            $this->assertSame($payroll->id, (int) $payment->fresh()->payroll_record_id);
            $this->assertSame($payroll->id, (int) $item->fresh()->payroll_record_id);
            $this->assertSame($movements, TreasuryTransaction::count());
            $this->assertSame(50.0, FinancialTreasuryService::balance($this->company->id));
            $this->assertDatabaseMissing('unified_audit_logs', ['action_type' => 'payroll_record_deleted_permanently']);
            $this->assertSame($before, PayrollRecord::deletedRecordNumbersForCompany($this->company->id));
            $this->assertFalse(PayrollRecordDeletionService::isAuthorizedDeletionInProgress($payroll->id));
            $this->assertFalse(PayrollRecordDeletionService::isAuthorizedReceiptArchivingInProgress($receipt->id));
        }
        $stage = null;
        $result = PayrollRecordDeletionService::execute($ids, 'Retry', $this->superAdmin, $preview['fingerprint']);
        $this->assertSame(2, $result['deleted_count']);
    }

    public function test_previously_reversed_receipt_and_compensation_are_archived_once(): void
    {
        [$collection, $receipt] = $this->createCashCollection();
        FinancialReceiptService::reverse($receipt, 'Prior reversal', $this->owner);
        $payroll = $this->createManagedRecord('payroll', 2000);
        $meta = $payroll->metadata;
        $meta['compensation_allocations'] = [['status' => 'confirmed', 'minutes' => 90]];
        $payroll->updateQuietly(['metadata' => $meta]);
        $ids = [$payroll->id, $collection->id];
        $preview = PayrollRecordDeletionService::preview($ids, $this->superAdmin);
        $this->assertSame(0, $preview['counts']['receipts_to_reverse']);
        PayrollRecordDeletionService::execute($ids, 'Previously reversed', $this->superAdmin, $preview['fingerprint']);
        $this->assertTrue($receipt->fresh()->isArchivedDeletedPayrollSource());
        $this->assertSame(0, TreasuryTransaction::count());
        $payload = UnifiedAuditLog::where('action_type', 'payroll_record_deleted_permanently')
            ->where('auditable_id', $payroll->id)->firstOrFail()->payload;
        $this->assertSame('confirmed', $payload['compensation_allocations_before'][0]['status']);
        $this->assertSame('reversed', $payload['compensation_allocations_after'][0]['status']);
    }
}
