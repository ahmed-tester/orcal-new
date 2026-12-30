<?php

namespace App\Services\Payroll\Deletion;

use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Operations\OperationsAuditService;
use App\Services\Payroll\PayrollRecordDeletionAnalyzer;

final class DeletionAuditWriter
{
    /**
     * Write immutable audit logs for each deleted record.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $preSnapshots
     * @param  array<int, PayrollRecord>  $deletedModels
     * @param  array<int, array<string, array<int, mixed>>>  $auditTrailByRecord
     * @param  array<int, int>  $companyBalancesBeforeHalalas
     * @param  array<int, int>  $companyBalancesAfterHalalas
     * @return array{retired_numbers: list<array{0: int, 1: string}>, balances_summary: array<int, array<string, float>>}
     */
    public static function write(
        array $ids,
        array $preSnapshots,
        array $deletedModels,
        array $auditTrailByRecord,
        array $companyBalancesBeforeHalalas,
        array $companyBalancesAfterHalalas,
        string $batchId,
        string $reason,
        User $actor,
    ): array {
        // 15. Write immutable UnifiedAuditLog entries & mark uncommitted retired numbers.
        $retiredNumbers = [];
        $balancesSummary = [];
        foreach ($companyBalancesBeforeHalalas as $cid => $beforeHalalas) {
            $afterHalalas = $companyBalancesAfterHalalas[$cid] ?? $beforeHalalas;
            $balancesSummary[$cid] = [
                'before' => PayrollRecordDeletionAnalyzer::fromHalalas($beforeHalalas),
                'after' => PayrollRecordDeletionAnalyzer::fromHalalas($afterHalalas),
            ];
        }

        foreach ($ids as $recId) {
            $snap = $preSnapshots['records'][$recId];
            $companyId = (int) $snap['company_id'];
            $recordNumber = (string) $snap['record_number'];

            $audit = OperationsAuditService::recordFor(
                model: $deletedModels[$recId],
                actionType: 'payroll_record_deleted_permanently',
                oldStatus: $snap['old_status'],
                newStatus: 'deleted_permanently',
                payload: [
                    'batch_id' => $batchId,
                    'reason' => $reason,
                    'company_id' => $companyId,
                    'record_id' => $recId,
                    'record_number' => $recordNumber,
                    'employee_id' => (int) $snap['employee_id'],
                    'employee_name' => $snap['employee_name'],
                    'operation_type' => $snap['operation_type'],
                    'payroll_month' => $snap['payroll_month'],
                    'net_amount' => $snap['net_amount'],
                    'paid_amount_before' => $snap['paid_amount_before'],
                    'remaining_amount_before' => $snap['remaining_amount_before'],
                    'compensation_allocations_before' => $snap['compensation_allocations_before'],
                    'deductions_before' => $snap['deductions_before'],
                    'documents_before' => $snap['documents_before'],
                    'compensation_allocations_after' => $deletedModels[$recId]->metadata['compensation_allocations'] ?? [],
                    'remaining_amount_after' => (float) $deletedModels[$recId]->remaining_amount,
                    'paid_amount_after' => (float) $deletedModels[$recId]->paid_amount,
                    'preserved_financial_proofs' => $snap['preserved_financial_proofs'],
                    'archived_receipts' => $auditTrailByRecord[$recId]['receipts'],
                    'cancelled_handovers' => $auditTrailByRecord[$recId]['handovers_cancelled'],
                    'reversed_handovers' => $auditTrailByRecord[$recId]['handovers_reversed'],
                    'archived_payments' => $auditTrailByRecord[$recId]['payments'],
                    'cancelled_deductions' => $auditTrailByRecord[$recId]['deductions_cancelled'],
                    'reversed_deductions' => $auditTrailByRecord[$recId]['deductions_reversed'],
                    'archived_approval_items' => $auditTrailByRecord[$recId]['approval_items'],
                    'company_balances' => $balancesSummary[$companyId] ?? null,
                ],
                userId: (int) $actor->id,
                companyId: $companyId,
            );

            DeletionGuards::requireWrite($audit->exists && $audit->wasRecentlyCreated && $audit->getKey() !== null);

            if ($recordNumber !== '') {
                PayrollRecord::markUncommittedDeletedRecordNumber($companyId);
                $retiredNumbers[] = [$companyId, $recordNumber];
            }
        }

        return [
            'retired_numbers' => $retiredNumbers,
            'balances_summary' => $balancesSummary,
        ];
    }
}
