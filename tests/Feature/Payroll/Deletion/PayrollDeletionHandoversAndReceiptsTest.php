<?php

namespace Tests\Feature\Payroll\Deletion;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\FinancialReceiptStatus;
use App\Models\FinancialReceipt;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedSuspenseAmount;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Payroll\FinancialApprovalService;
use App\Services\Payroll\PayrollRecordDeletionService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Payroll\Deletion\Concerns\CreatesPayrollDeletionFixtures;
use Tests\TestCase;

class PayrollDeletionHandoversAndReceiptsTest extends TestCase
{
    use CreatesPayrollDeletionFixtures;

    public function test_permanent_deletion_reverses_cash_handover_with_unallocated_suspense_and_archives_receipt(): void
    {
        [$collection, $receipt, $confirmedHandover, $suspenseId] = $this->createHandoverWithSurplus();

        $this->assertSame(1050.0, FinancialTreasuryService::balance($this->company->id));
        $this->assertGreaterThan(0, $suspenseId);

        $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(1050.0, $preview['company_impacts'][0]['outgoing']);
        $this->assertSame(0.0, $preview['company_impacts'][0]['balance_after']);

        $result = PayrollRecordDeletionService::execute(
            [$collection->id],
            'Wrong collection employee',
            $this->superAdmin,
            $preview['fingerprint'],
        );

        $this->assertSame(1, $result['deleted_count']);
        $this->assertDatabaseMissing('payroll_records', ['id' => $collection->id]);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));

        $confirmedHandover->refresh();
        $this->assertSame(FinancialHandoverStatus::REVERSED, $confirmedHandover->status);

        $suspense = UnifiedSuspenseAmount::find($suspenseId);
        $this->assertSame('cancelled', $suspense->status);

        $archivedReceipt = FinancialReceipt::find($receipt->id);
        $this->assertNotNull($archivedReceipt);
        $this->assertSame(0, (int) $archivedReceipt->source_id);
        $this->assertSame(FinancialReceiptStatus::REVERSED, $archivedReceipt->status);
        $this->assertTrue($archivedReceipt->isArchivedDeletedPayrollSource());
        $this->assertSame($collection->record_number, $archivedReceipt->archivedPayrollSource()['record_number']);

        $this->assertDatabaseHas('unified_audit_logs', [
            'action_type' => 'payroll_record_deleted_permanently',
            'company_id' => $this->company->id,
        ]);
    }

    public function test_reversed_handover_requires_cancelled_surplus(): void
    {
        [$collection, , $handover, $suspenseId] = $this->createHandoverWithSurplus();
        CashHandoverService::reverse($handover, 'Reverse before preview', $this->owner);
        $this->assertTrue(PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin)['can_proceed']);

        foreach (['pending', 'allocated'] as $status) {
            UnifiedSuspenseAmount::whereKey($suspenseId)->update(['status' => $status]);
            $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
            $this->assertContains('invalid_treasury_transaction', array_column($preview['blockers'], 'code'));
        }
    }

    public function test_new_handover_after_discovery_invalidates_the_preview_before_reversals(): void
    {
        [$collection, $receipt] = $this->createCashCollection();
        $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);

        // Simulate a submission immediately after the initial lookup returned no handovers.
        $submitted = false;
        DB::listen(function (QueryExecuted $event) use (&$submitted, $receipt): void {
            if ($submitted || ! str_starts_with($event->sql, 'select "cash_handover_id" from "cash_handover_items"')) {
                return;
            }

            $submitted = true;
            CashHandoverService::request([$receipt->id => 1000], [
                'request_key' => CashHandoverService::newRequestKey(),
            ], $this->owner);
        });

        try {
            PayrollRecordDeletionService::execute([$collection->id], 'New handover', $this->superAdmin, $preview['fingerprint']);
            $this->fail('Expected the handover to invalidate the preview.');
        } catch (ValidationException $e) {
            $this->assertTrue($submitted);
            $this->assertArrayHasKey('preview_fingerprint', $e->errors());
        }

        $this->assertSame(FinancialReceiptStatus::CONFIRMED, $receipt->fresh()->status);
        $this->assertModelExists($collection);
    }

    public function test_permanent_deletion_reverses_bank_receipt_and_preserves_proof_and_pending_receipt(): void
    {
        $collection = $this->createManagedRecord('collection', 1500);

        $confirmedBank = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $collection->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 1000,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
        ], $this->owner);

        $confirmedBank = FinancialReceiptService::confirm($confirmedBank, [
            'destination_type' => 'company_bank',
            'destination_reference' => 'IBAN-100',
            'reference_number' => 'REF-BANK-100',
            'proof_path' => 'proofs/bank-100.pdf',
        ], $this->owner);

        $pendingBank = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $collection->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 500,
            'payment_method' => FinancialPaymentMethod::BANK_TRANSFER->value,
        ], $this->owner);

        $this->assertSame(1000.0, FinancialTreasuryService::balance($this->company->id));

        $preview = PayrollRecordDeletionService::preview([$collection->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(1000.0, $preview['company_impacts'][0]['outgoing']);

        PayrollRecordDeletionService::execute([$collection->id], 'Bank collection reversed', $this->superAdmin, $preview['fingerprint']);

        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));
        $this->assertSame(FinancialReceiptStatus::REVERSED, $confirmedBank->fresh()->status);
        $this->assertSame('proofs/bank-100.pdf', $confirmedBank->fresh()->proof_path);
        $this->assertSame(0, (int) $confirmedBank->fresh()->source_id);
        $this->assertSame(FinancialReceiptStatus::CANCELLED, $pendingBank->fresh()->status);
        $this->assertSame(0, (int) $pendingBank->fresh()->source_id);

        $audit = UnifiedAuditLog::where('action_type', 'payroll_record_deleted_permanently')->latest('id')->first();
        $this->assertNotNull($audit);
        $proofPaths = array_column($audit->payload['preserved_financial_proofs'] ?? [], 'path');
        $this->assertContains('proofs/bank-100.pdf', $proofPaths);
    }

    public function test_incoming_payment_reversal_runs_before_outgoing_handover_reversal_on_zero_balance(): void
    {
        $this->seedTreasury($this->company->id, 2000);

        $payroll = $this->createManagedRecord('payroll', 2000, $this->employee, '2026-08-01');
        $req = FinancialApprovalService::submitPayrollBatch([
            ['payroll_record_id' => $payroll->id, 'amount' => 2000, 'payment_method' => FinancialPaymentMethod::CASH->value],
        ], $this->owner, '2026-08', attemptKey: 'attempt:zero-net');
        $rev = FinancialApprovalService::approveByTreasury($req, $this->owner);
        FinancialApprovalService::approveByManager($rev, $this->owner);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));

        // Now collect + hand over 2000, then spend 2000 elsewhere so balance is 0 while payroll (+2000) and handover (-2000) net to 0.
        $collection = $this->createManagedRecord('collection', 2000, $this->employee, '2026-08-01');
        $receipt = FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, $collection->id, [
            'request_key' => FinancialReceiptService::newRequestKey(),
            'amount' => 2000,
            'payment_method' => FinancialPaymentMethod::CASH->value,
            'collector_employee_id' => $this->employee->id,
        ], $this->owner);
        $handover = CashHandoverService::request([$receipt->id => 2000], [
            'request_key' => CashHandoverService::newRequestKey(),
        ], $this->owner);
        $sig = CashHandoverService::signatureCodeForDelivery($handover, $this->owner);
        CashHandoverService::confirm($handover, [
            'confirmation_key' => CashHandoverService::newConfirmationKey(),
            'signature_code' => $sig,
            'confirmed_amounts' => [$receipt->id => 2000],
        ], $this->owner);

        FinancialTreasuryService::post(
            companyId: $this->company->id,
            direction: FinancialCashDirection::OUTGOING,
            amount: 2000,
            description: 'External expense',
        );
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));

        $preview = PayrollRecordDeletionService::preview([$collection->id, $payroll->id], $this->superAdmin);
        $this->assertTrue($preview['can_proceed']);
        $this->assertSame(2000.0, $preview['company_impacts'][0]['incoming']);
        $this->assertSame(2000.0, $preview['company_impacts'][0]['outgoing']);
        $this->assertSame(0.0, $preview['company_impacts'][0]['balance_after']);

        PayrollRecordDeletionService::execute([$collection->id, $payroll->id], 'INCOMING before OUTGOING', $this->superAdmin, $preview['fingerprint']);

        $this->assertDatabaseMissing('payroll_records', ['id' => $payroll->id]);
        $this->assertDatabaseMissing('payroll_records', ['id' => $collection->id]);
        $this->assertSame(0.0, FinancialTreasuryService::balance($this->company->id));
    }

    public function test_changed_handover_item_and_ledger_balance_require_a_new_preview(): void
    {
        [$collection, , $handover, $suspenseId] = $this->createHandoverWithSurplus();
        $ids = [$collection->id];
        $preview = PayrollRecordDeletionService::preview($ids, $this->superAdmin);
        $handover->items()->update(['updated_at' => now()->addSeconds(10)]);
        $changed = PayrollRecordDeletionService::preview($ids, $this->superAdmin);
        $this->assertNotSame($preview['fingerprint'], $changed['fingerprint']);
        $this->assertThrows(fn () => PayrollRecordDeletionService::execute($ids, 'Stale', $this->superAdmin, $preview['fingerprint']), ValidationException::class);
        $this->seedTreasury($this->company->id, 100);
        $this->assertThrows(fn () => PayrollRecordDeletionService::execute($ids, 'Stale', $this->superAdmin, $changed['fingerprint']), ValidationException::class);
        UnifiedSuspenseAmount::whereKey($suspenseId)->update(['status' => 'allocated']);
        $this->assertBlocked($collection, 'allocated_suspense_amount');
    }
}
