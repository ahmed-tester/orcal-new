<?php

namespace App\Services\Payroll\Deletion;

use App\Models\CashHandover;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollPayment;
use App\Models\User;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\PayrollDeductionSettlementService;
use App\Services\Payroll\PayrollDisbursementService;
use App\Services\Payroll\SaudiCompensationGrantService;
use Illuminate\Support\Collection;

final class DeletionReversalExecutor
{
    /**
     * Execute reversals in strict accounting order against the locked state.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $preSnapshots
     * @return array{audit_trail: array<int, array<string, array<int, mixed>>>, payments_by_id: Collection, handovers_by_id: Collection, receipts_by_id: Collection}
     */
    public static function reverse(
        array $ids,
        array $plan,
        Collection $lockedAllRecords,
        Collection $lockedSelected,
        Collection $lockedCounterparts,
        Collection $lockedPayments,
        Collection $lockedHandovers,
        Collection $lockedSelectedReceipts,
        array $preSnapshots,
        string $reason,
        User $actor,
    ): array {
        $selectedLookup = array_fill_keys($ids, true);

        // 10. Execute reversals in strict accounting order:
        //     1) INCOMING: PayrollPayments
        //     2) Deductions: cancel reserved, reverse confirmed
        //     3) Saudi compensation grant allocations
        //     4) OUTGOING: CashHandovers (cancel submitted, reverse confirmed)
        //     5) OUTGOING (non-cash): FinancialReceipts (cancel pending, reverse confirmed)
        $auditTrailByRecord = [];
        foreach ($ids as $recId) {
            $auditTrailByRecord[$recId] = [
                'payments' => [],
                'approval_items' => [],
                'deductions_cancelled' => [],
                'deductions_reversed' => [],
                'handovers_cancelled' => [],
                'handovers_reversed' => [],
                'receipts' => [],
            ];
        }

        // 10.1 Reverse active PayrollPayments (INCOMING first).
        $paymentsById = $lockedPayments->keyBy('id');
        foreach ($plan['payments_to_reverse'] as $paymentId) {
            /** @var PayrollPayment $payment */
            $payment = $paymentsById->get($paymentId)->fresh(['payrollRecord']);
            $reversedPayment = PayrollDisbursementService::reverse(
                payment: $payment,
                reason: $reason,
                actor: $actor,
                suppressSideEffects: true,
            );
            $paymentsById->put($paymentId, $reversedPayment);
        }

        // Refresh all locked records after payment reversals.
        DeletionRecordHelper::refreshRecordsMap($lockedAllRecords);
        DeletionRecordHelper::refreshRecordsMap($lockedSelected);
        DeletionRecordHelper::refreshRecordsMap($lockedCounterparts);

        // 10.2 Cancel reserved & reverse confirmed deductions (once per pair).
        foreach ($plan['deductions_to_cancel'] as $ded) {
            $colId = (int) $ded['collection_record_id'];
            $payId = (int) $ded['payroll_record_id'];
            $reqKey = (string) $ded['request_key'];

            $colRecord = $lockedAllRecords->get($colId)->fresh();
            $payRecord = $lockedAllRecords->get($payId)->fresh();
            $deletedContext = DeletionRecordHelper::resolveDeletedCounterpartContext($colId, $payId, $selectedLookup, $preSnapshots);

            $cancelled = PayrollDeductionSettlementService::cancelReserved(
                collection: $colRecord,
                payroll: $payRecord,
                requestKey: $reqKey,
                reason: $reason,
                actor: $actor,
                deletedRecordContext: $deletedContext,
            );

            if (isset($auditTrailByRecord[$colId])) {
                $auditTrailByRecord[$colId]['deductions_cancelled'][] = $cancelled;
            }
            if (isset($auditTrailByRecord[$payId])) {
                $auditTrailByRecord[$payId]['deductions_cancelled'][] = $cancelled;
            }

            $lockedAllRecords->put($colId, $colRecord->fresh());
            $lockedAllRecords->put($payId, $payRecord->fresh());
        }

        foreach ($plan['deductions_to_reverse'] as $ded) {
            $colId = (int) $ded['collection_record_id'];
            $payId = (int) $ded['payroll_record_id'];
            $reqKey = (string) $ded['request_key'];

            $colRecord = $lockedAllRecords->get($colId)->fresh();
            $payRecord = $lockedAllRecords->get($payId)->fresh();
            $deletedContext = DeletionRecordHelper::resolveDeletedCounterpartContext($colId, $payId, $selectedLookup, $preSnapshots);

            $reversed = PayrollDeductionSettlementService::reverse(
                collection: $colRecord,
                payroll: $payRecord,
                requestKey: $reqKey,
                reason: $reason,
                actor: $actor,
                deletedRecordContext: $deletedContext,
            );

            if (isset($auditTrailByRecord[$colId])) {
                $auditTrailByRecord[$colId]['deductions_reversed'][] = $reversed;
            }
            if (isset($auditTrailByRecord[$payId])) {
                $auditTrailByRecord[$payId]['deductions_reversed'][] = $reversed;
            }

            $lockedAllRecords->put($colId, $colRecord->fresh());
            $lockedAllRecords->put($payId, $payRecord->fresh());
        }

        DeletionRecordHelper::refreshRecordsMap($lockedSelected);
        DeletionRecordHelper::refreshRecordsMap($lockedCounterparts);

        // 10.3 Reverse Saudi compensation grant allocations on selected payroll records.
        foreach ($lockedSelected->sortBy('id') as $selectedRec) {
            if ($selectedRec->isPayroll()) {
                $freshRec = $selectedRec->fresh();
                SaudiCompensationGrantService::reverseAllocationsForRecord($freshRec, $reason);
                $lockedSelected->put((int) $freshRec->id, $freshRec->fresh());
            }
        }

        // 10.4 Cancel SUBMITTED and reverse CONFIRMED exclusive CashHandovers (OUTGOING).
        $handoversById = $lockedHandovers->keyBy('id');
        foreach ($plan['handovers_to_cancel'] as $handoverId) {
            /** @var CashHandover $handover */
            $handover = $handoversById->get($handoverId)->fresh(['items.receipt']);
            $affectedRecIds = DeletionRecordHelper::handoverAffectedRecordIds($handover, $selectedLookup);
            $cancelledHandover = CashHandoverService::cancel($handover, $actor, $reason);
            $handoversById->put($handoverId, $cancelledHandover);

            foreach ($affectedRecIds as $recId) {
                $auditTrailByRecord[$recId]['handovers_cancelled'][] = [
                    'handover_id' => (int) $cancelledHandover->id,
                    'handover_number' => (string) $cancelledHandover->handover_number,
                    'requested_amount' => round((float) $cancelledHandover->total_requested_amount, 2),
                ];
            }
        }

        foreach ($plan['handovers_to_reverse'] as $handoverId) {
            /** @var CashHandover $handover */
            $handover = $handoversById->get($handoverId)->fresh(['items.receipt']);
            $affectedRecIds = DeletionRecordHelper::handoverAffectedRecordIds($handover, $selectedLookup);
            $reversedHandover = CashHandoverService::reverse(
                handover: $handover,
                reason: $reason,
                user: $actor,
                suppressSideEffects: true,
            );
            $handoversById->put($handoverId, $reversedHandover);

            foreach ($affectedRecIds as $recId) {
                $auditTrailByRecord[$recId]['handovers_reversed'][] = [
                    'handover_id' => (int) $reversedHandover->id,
                    'handover_number' => (string) $reversedHandover->handover_number,
                    'confirmed_amount' => round((float) $reversedHandover->total_confirmed_amount, 2),
                    'extra_amount' => round((float) ($reversedHandover->metadata['extra_amount'] ?? 0), 2),
                    'original_treasury_id' => $reversedHandover->treasury_transaction_id ? (int) $reversedHandover->treasury_transaction_id : null,
                    'reversal_treasury_id' => isset($reversedHandover->metadata['reversal_treasury_transaction_id'])
                        ? (int) $reversedHandover->metadata['reversal_treasury_transaction_id']
                        : null,
                ];
            }
        }

        // 10.5 Cancel PENDING and reverse CONFIRMED FinancialReceipts (OUTGOING for non-cash).
        $receiptsById = $lockedSelectedReceipts->keyBy('id');
        foreach ($plan['receipts_to_cancel'] as $receiptId) {
            /** @var FinancialReceipt $receipt */
            $receipt = $receiptsById->get($receiptId)->fresh();
            $cancelledReceipt = FinancialReceiptService::cancelPending($receipt, $reason, $actor);
            $receiptsById->put($receiptId, $cancelledReceipt);
        }

        foreach ($plan['receipts_to_reverse'] as $receiptId) {
            /** @var FinancialReceipt $receipt */
            $receipt = $receiptsById->get($receiptId)->fresh();
            $reversedReceipt = FinancialReceiptService::reverse(
                receipt: $receipt,
                reason: $reason,
                user: $actor,
                suppressSideEffects: true,
            );
            $receiptsById->put($receiptId, $reversedReceipt);
        }

        return [
            'audit_trail' => $auditTrailByRecord,
            'payments_by_id' => $paymentsById,
            'handovers_by_id' => $handoversById,
            'receipts_by_id' => $receiptsById,
        ];
    }
}
