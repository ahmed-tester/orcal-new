<?php

namespace App\Services\Payroll\Deletion;

use App\Models\CashHandover;
use App\Models\FinancialReceipt;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use Illuminate\Support\Collection;

final class DeletionSnapshotBuilder
{
    /**
     * Capture independent in-memory snapshots before executing any reversals.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, PayrollPayment>  $payments
     * @param  Collection<int, FinancialApprovalRequestItem>  $approvalItems
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  Collection<int, CashHandover>  $handovers
     * @param  array<int, int>  $companyBalancesBeforeHalalas
     * @return array<string, mixed>
     */
    public static function capturePreReversalSnapshots(
        Collection $selectedRecords,
        Collection $payments,
        Collection $approvalItems,
        Collection $receipts,
        Collection $handovers,
        array $companyBalancesBeforeHalalas,
        string $reason,
        User $actor,
        string $deletedAt,
        string $batchId,
    ): array {
        $paymentsByRec = $payments->groupBy('payroll_record_id');
        $itemsByRec = $approvalItems->groupBy('payroll_record_id');
        $receiptsByRec = $receipts->groupBy('source_id');
        $handoversByRecord = [];
        $selectedLookup = array_fill_keys($selectedRecords->keys()->all(), true);
        foreach ($handovers as $handover) {
            foreach (DeletionRecordHelper::handoverAffectedRecordIds($handover, $selectedLookup) as $id) {
                $handoversByRecord[$id][] = $handover->only([
                    'id', 'handover_number', 'status', 'total_confirmed_amount', 'treasury_transaction_id', 'metadata',
                ]);
            }
        }

        $recordSnapshots = [];
        foreach ($selectedRecords as $record) {
            $recId = (int) $record->id;
            $companyId = (int) $record->company_id;
            $recordNumber = (string) ($record->record_number ?? '');
            $employeeName = $record->employee?->user?->name;
            $payrollMonth = $record->payroll_month?->toDateString();
            $netAmount = round((float) $record->net_amount, 2);
            $paidBefore = round((float) $record->paid_amount, 2);
            $remainingBefore = round((float) $record->remaining_amount, 2);

            $proofs = [];
            foreach ($receiptsByRec->get($recId, collect()) as $r) {
                if (! empty($r->proof_path)) {
                    $proofs[] = [
                        'source' => 'financial_receipt',
                        'id' => (int) $r->id,
                        'number' => (string) $r->receipt_number,
                        'path' => (string) $r->proof_path,
                    ];
                }
            }
            foreach ($itemsByRec->get($recId, collect()) as $item) {
                if (! empty($item->proof_path)) {
                    $proofs[] = [
                        'source' => 'financial_approval_request_item',
                        'id' => (int) $item->id,
                        'request_id' => (int) $item->request_id,
                        'path' => (string) $item->proof_path,
                    ];
                }
            }
            foreach ($paymentsByRec->get($recId, collect()) as $p) {
                $pProof = is_array($p->metadata) ? ($p->metadata['proof_path'] ?? null) : null;
                if (! empty($pProof)) {
                    $proofs[] = [
                        'source' => 'payroll_payment',
                        'id' => (int) $p->id,
                        'number' => (string) $p->payment_number,
                        'path' => (string) $pProof,
                    ];
                }
            }

            $deletedSource = [
                'source_type' => $record->isCollection() ? FinancialReceipt::SOURCE_PAYROLL_COLLECTION : 'payroll',
                'record_id' => $recId,
                'record_number' => $recordNumber,
                'operation_type' => (string) $record->operation_type,
                'company_id' => $companyId,
                'employee_id' => (int) $record->employee_id,
                'employee_name' => $employeeName,
                'payroll_month' => $payrollMonth,
                'net_amount' => $netAmount,
                'paid_amount_before' => $paidBefore,
                'reason' => $reason,
                'deleted_by' => (int) $actor->id,
                'deleted_at' => $deletedAt,
                'batch_id' => $batchId,
            ];

            $recordSnapshots[$recId] = [
                'record_id' => $recId,
                'record_number' => $recordNumber,
                'company_id' => $companyId,
                'employee_id' => (int) $record->employee_id,
                'employee_name' => $employeeName,
                'operation_type' => (string) $record->operation_type,
                'payroll_month' => $payrollMonth,
                'net_amount' => $netAmount,
                'paid_amount_before' => $paidBefore,
                'remaining_amount_before' => $remainingBefore,
                'old_status' => $record->payment_status?->value,
                'deductions_before' => [
                    'salary_deduction_allocations' => $record->metadata['salary_deduction_allocations'] ?? [],
                    'linked_collection_deductions' => $record->metadata['linked_collection_deductions'] ?? [],
                ],
                'documents_before' => [
                    'receipts' => $receiptsByRec->get($recId, collect())->map(fn ($r) => $r->only(['id', 'receipt_number', 'status', 'amount', 'proof_path', 'metadata']))->values()->all(),
                    'payments' => $paymentsByRec->get($recId, collect())->map(fn ($p) => $p->only(['id', 'payment_number', 'amount', 'treasury_transaction_id', 'metadata']))->values()->all(),
                    'handovers' => $handoversByRecord[$recId] ?? [],
                ],
                'compensation_allocations_before' => is_array($record->metadata['compensation_allocations'] ?? null)
                    ? $record->metadata['compensation_allocations']
                    : [],
                'preserved_financial_proofs' => $proofs,
                'deleted_source' => $deletedSource,
            ];
        }

        return [
            'records' => $recordSnapshots,
            'company_balances_before_halalas' => $companyBalancesBeforeHalalas,
            'handover_count' => $handovers->count(),
        ];
    }
}
