<?php

namespace App\Services\ServiceTransactions;

use App\Enums\FinancialDisbursementStatus;
use App\Enums\FinancialDisbursementType;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentStatus;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\Debt;
use App\Models\FinancialDisbursement;
use App\Models\FinancialDisbursementPayment;
use App\Models\FinancialReceipt;
use App\Models\Invoice;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\ServiceTransaction;
use App\Models\UnifiedAuditLog;
use App\Models\UnifiedBatchDeposit;
use App\Models\UnifiedBatchDepositItem;
use App\Models\UnifiedSuspenseAmount;
use App\Models\User;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialDisbursementService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Operations\OperationsSettlementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ServiceTransactionDeletionService
{
    /**
     * Transaction IDs currently authorized to pass ServiceTransactionObserver::deleting
     * inside an active locked database transaction.
     *
     * @var array<int, true>
     */
    private static array $authorizedTransactionIds = [];

    /**
     * Financial proof metadata file keys that must never be auto-deleted
     * and must be preserved in audit logs before deleting the source transaction.
     *
     * @var array<int, string>
     */
    private const FINANCIAL_PROOF_ATTACHMENT_KEYS = [
        'payment_proof',
        'gov_payment_receipt',
        'bank_deposit_receipt',
    ];

    /**
     * Operational metadata file keys eligible for post-commit cleanup if exclusive.
     *
     * @var array<int, string>
     */
    private const OPERATIONAL_ATTACHMENT_KEYS = [
        'escalation_attachment',
    ];

    public static function isAuthorizedDeletionContext(int $transactionId): bool
    {
        return DB::transactionLevel() > 0 && isset(self::$authorizedTransactionIds[$transactionId]);
    }

    /**
     * Read-only preview of all linked records, expected financial deltas,
     * blockers, and a deterministic state fingerprint.
     *
     * @param  array<int|string>  $transactionIds
     * @return array<string, mixed>
     */
    public static function preview(array $transactionIds, User $user): array
    {
        self::assertActiveSuperAdmin($user);
        $ids = self::normalizeIds($transactionIds);

        $transactions = ServiceTransaction::query()
            ->with(['company'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        self::assertAllFound($ids, $transactions);
        $analysis = ServiceTransactionDeletionAnalyzer::analyze($transactions);

        return [
            'fingerprint' => $analysis['fingerprint'],
            'can_proceed' => ! $analysis['has_blockers'],
            'has_blockers' => $analysis['has_blockers'],
            'blockers' => $analysis['blockers'],
            'transaction_count' => $transactions->count(),
            'transactions' => $analysis['transactions'],
            'counts' => $analysis['counts'],
            'company_impacts' => $analysis['company_impacts'],
        ];
    }

    /**
     * Atomically reverse all financial effects, settle linked documents,
     * record immutable audit logs, and hard-delete the selected transactions.
     *
     * @param  array<int|string>  $transactionIds
     * @return array<string, mixed>
     */
    public static function execute(
        array $transactionIds,
        string $reason,
        User $user,
        string $expectedFingerprint,
    ): array {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'deletion_reason' => __('financial.errors.deletion_reason_required'),
            ]);
        }

        $expectedFingerprint = trim($expectedFingerprint);
        if ($expectedFingerprint === '') {
            throw ValidationException::withMessages([
                'fingerprint' => __('financial.errors.deletion_preview_required'),
            ]);
        }

        $actor = self::assertActiveSuperAdmin($user);
        $ids = self::normalizeIds($transactionIds);
        $operationId = 'srv-del:'.Str::uuid()->toString();
        $filesToClean = [];

        $result = DB::transaction(function () use (
            $ids,
            $reason,
            $actor,
            $expectedFingerprint,
            $operationId,
            &$filesToClean,
        ): array {
            $actor = self::assertActiveSuperAdmin($actor);
            [$companyIds, $transactions] = self::lockCompaniesAndTransactions($ids);
            self::lockFinancialDependents($ids, $transactions);

            $analysis = ServiceTransactionDeletionAnalyzer::analyze($transactions);
            self::assertAnalysisValid($analysis, $expectedFingerprint);

            $balancesBefore = self::snapshotBalances($companyIds);
            $auditRefsByTx = self::initAuditBuckets($ids);
            $models = $analysis['models'];

            // Reverse INCOMING disbursements first, then surplus, handovers, and OUTGOING receipts.
            self::reverseDisbursements($models['disbursements'], $reason, $actor, $auditRefsByTx);
            self::reverseSurplusAllocations($transactions, $models['receipts'], $models['suspense_amounts'], $ids, $reason, $actor, $auditRefsByTx);
            self::reverseHandovers($models['handovers'], $ids, $reason, $actor, $auditRefsByTx);
            self::reverseReceipts($models['receipts'], $reason, $actor, $auditRefsByTx);

            self::settleInvoices($models['invoices_by_tx'], $operationId, $reason, $actor, $auditRefsByTx);
            self::settleDebts($models['debts_by_tx'], $operationId, $reason, $actor, $auditRefsByTx);
            $batchDepositProtectedProofs = self::settleBatchDeposits($models['batch_deposits'], $ids, $auditRefsByTx);
            self::closeDeficiencyTasks($models['tasks'], $reason, $actor, $auditRefsByTx);

            $balancesAfter = self::verifyTreasuryDeltas($companyIds, $balancesBefore, $analysis['company_impacts']);

            [$auditLogIds, $deleted, $candidateFiles, $auditProtectedProofs] = self::recordAuditLogs(
                $transactions,
                $operationId,
                $reason,
                $actor,
                $balancesBefore,
                $balancesAfter,
                $auditRefsByTx,
            );

            self::deleteTransactions($transactions, $ids);
            $filesToClean = self::filterExclusiveFiles(
                array_values(array_unique($candidateFiles)),
                array_values(array_unique(array_merge($batchDepositProtectedProofs, $auditProtectedProofs))),
            );

            return [
                'operation_id' => $operationId,
                'deleted_count' => count($deleted),
                'deleted' => $deleted,
                'audit_log_ids' => $auditLogIds,
                'company_balances_before' => $balancesBefore,
                'company_balances_after' => $balancesAfter,
            ];
        });

        self::schedulePostCommitFileCleanup($filesToClean);

        return $result;
    }

    /**
     * @param  array<int, int>  $ids
     * @return array{0: array<int, int>, 1: Collection<int, ServiceTransaction>}
     */
    private static function lockCompaniesAndTransactions(array $ids): array
    {
        $companyIds = ServiceTransaction::query()
            ->whereIn('id', $ids)
            ->pluck('company_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($companyIds !== []) {
            DB::table('companies')->whereIn('id', $companyIds)->orderBy('id')->lockForUpdate()->get();
        }

        $transactions = ServiceTransaction::query()
            ->with(['company'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        self::assertAllFound($ids, $transactions);

        return [$companyIds, $transactions];
    }

    /**
     * @param  array<int, int>  $ids
     * @param  Collection<int, ServiceTransaction>  $transactions
     */
    private static function lockFinancialDependents(array $ids, Collection $transactions): void
    {
        $receiptIds = FinancialReceipt::query()
            ->where('source_type', FinancialReceipt::SOURCE_SERVICE_TRANSACTION)
            ->whereIn('source_id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        if ($receiptIds !== []) {
            $handoverIds = CashHandoverItem::query()
                ->whereIn('financial_receipt_id', $receiptIds)
                ->pluck('cash_handover_id')
                ->unique()
                ->sort()
                ->values()
                ->all();

            if ($handoverIds !== []) {
                CashHandover::query()->whereIn('id', $handoverIds)->orderBy('id')->lockForUpdate()->get();
            }
        }

        $disbursementIds = FinancialDisbursement::query()
            ->where('source_type', FinancialDisbursement::SOURCE_SERVICE_TRANSACTION)
            ->whereIn('source_id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        if ($disbursementIds !== []) {
            FinancialDisbursementPayment::query()
                ->whereIn('financial_disbursement_id', $disbursementIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }

        $batchDepositIds = UnifiedBatchDepositItem::query()
            ->whereIn('service_transaction_id', $ids)
            ->pluck('batch_deposit_id')
            ->merge($transactions->map(fn (ServiceTransaction $tx) => $tx->metadata['batch_deposit_id'] ?? null))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($batchDepositIds !== []) {
            UnifiedBatchDeposit::query()
                ->whereIn('id', $batchDepositIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            UnifiedBatchDepositItem::query()
                ->whereIn('batch_deposit_id', $batchDepositIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
        }
    }

    /**
     * @param  array<string, mixed>  $analysis
     */
    private static function assertAnalysisValid(array $analysis, string $expectedFingerprint): void
    {
        $expectedFingerprint = trim($expectedFingerprint);

        if ($expectedFingerprint === '') {
            throw ValidationException::withMessages([
                'fingerprint' => __('financial.errors.deletion_preview_required'),
            ]);
        }

        if (! hash_equals($analysis['fingerprint'], $expectedFingerprint)) {
            throw ValidationException::withMessages([
                'fingerprint' => __('financial.errors.deletion_preview_stale'),
            ]);
        }

        if ($analysis['has_blockers']) {
            throw ValidationException::withMessages([
                'delete' => $analysis['blockers'][0]['message'] ?? __('financial.errors.deletion_blocked'),
            ]);
        }
    }

    /**
     * @param  array<int, int>  $companyIds
     * @return array<int, float>
     */
    private static function snapshotBalances(array $companyIds): array
    {
        $balances = [];
        foreach ($companyIds as $companyId) {
            $balances[$companyId] = FinancialTreasuryService::balance($companyId);
        }

        return $balances;
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string, array<int, array<string, mixed>>>>
     */
    private static function initAuditBuckets(array $ids): array
    {
        $buckets = [];
        foreach ($ids as $txId) {
            $buckets[$txId] = [
                'reversed_payments' => [],
                'reversed_direct_disbursements' => [],
                'cancelled_claims' => [],
                'reversed_surplus_allocations' => [],
                'cancelled_handovers' => [],
                'reversed_handovers' => [],
                'reversed_receipts' => [],
                'cancelled_receipts' => [],
                'settled_invoices' => [],
                'settled_debts' => [],
                'settled_batch_deposits' => [],
                'closed_tasks' => [],
            ];
        }

        return $buckets;
    }

    /**
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     */
    private static function reverseDisbursements(
        Collection $disbursements,
        string $reason,
        User $actor,
        array &$auditRefsByTx,
    ): void {
        foreach ($disbursements->sortBy('id') as $disbursement) {
            $txId = (int) $disbursement->source_id;

            foreach ($disbursement->payments->sortBy('id') as $payment) {
                if ($payment->isReversed()) {
                    continue;
                }

                $reversed = FinancialDisbursementService::reversePayment($payment, $reason, $actor, suppressSideEffects: true);
                $auditRefsByTx[$txId]['reversed_payments'][] = [
                    'payment_id' => $reversed->id,
                    'payment_number' => $reversed->payment_number,
                    'amount' => (float) $reversed->amount,
                    'original_treasury_id' => $reversed->treasury_transaction_id,
                    'reversal_treasury_id' => $reversed->metadata['reversal_treasury_transaction_id'] ?? null,
                ];
            }

            $disbursement->refresh();

            if ($disbursement->disbursement_type === FinancialDisbursementType::TREASURY_DIRECT
                && ! $disbursement->isReversed()
                && ! empty($disbursement->treasury_transaction_id)) {
                $reversed = FinancialDisbursementService::reverseDirect($disbursement, $reason, $actor, suppressSideEffects: true);
                $auditRefsByTx[$txId]['reversed_direct_disbursements'][] = [
                    'disbursement_id' => $reversed->id,
                    'disbursement_number' => $reversed->disbursement_number,
                    'amount' => (float) $reversed->amount,
                    'original_treasury_id' => $reversed->treasury_transaction_id,
                    'reversal_treasury_id' => $reversed->metadata['reversal_treasury_transaction_id'] ?? null,
                ];
            } elseif ($disbursement->disbursement_type === FinancialDisbursementType::EMPLOYEE_PERSONAL
                && $disbursement->status !== FinancialDisbursementStatus::CANCELLED) {
                $cancelled = FinancialDisbursementService::cancelClaim($disbursement, $reason, $actor);
                $auditRefsByTx[$txId]['cancelled_claims'][] = [
                    'disbursement_id' => $cancelled->id,
                    'disbursement_number' => $cancelled->disbursement_number,
                    'amount' => (float) $cancelled->amount,
                ];
            }
        }
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<int, int>  $ids
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     */
    private static function reverseSurplusAllocations(
        Collection $transactions,
        Collection $receipts,
        Collection $suspenseAmounts,
        array $ids,
        string $reason,
        User $actor,
        array &$auditRefsByTx,
    ): void {
        foreach ($receipts->sortBy('id') as $receipt) {
            if ($receipt->status !== FinancialReceiptStatus::CONFIRMED || ! $receipt->isAllocatedTreasuryCash()) {
                continue;
            }

            $txId = (int) $receipt->source_id;
            OperationsSettlementService::reverseCashSurplusAllocation(
                $transactions->get($txId),
                $receipt,
                $reason,
                $actor,
                suppressSideEffects: true,
            );

            $auditRefsByTx[$txId]['reversed_surplus_allocations'][] = [
                'receipt_id' => $receipt->id,
                'receipt_number' => $receipt->receipt_number,
                'suspense_amount_id' => $receipt->metadata['suspense_amount_id'] ?? null,
                'amount' => (float) $receipt->amount,
            ];
        }

        foreach ($suspenseAmounts->sortBy('id') as $suspense) {
            $suspense->refresh();
            if ($suspense->status === 'allocated' && in_array((int) $suspense->allocated_service_transaction_id, $ids, true)) {
                $suspense->update([
                    'status' => 'pending',
                    'allocated_service_transaction_id' => null,
                    'allocated_at' => null,
                    'allocated_by' => null,
                    'approved_by' => null,
                ]);
            }
        }
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     */
    private static function reverseHandovers(
        Collection $handovers,
        array $ids,
        string $reason,
        User $actor,
        array &$auditRefsByTx,
    ): void {
        foreach ($handovers->sortBy('id') as $handover) {
            $handover->refresh();
            $affectedTxIds = $handover->items
                ->map(fn (CashHandoverItem $item) => $item->receipt?->source_id)
                ->filter(fn ($id) => in_array((int) $id, $ids, true))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($handover->status === FinancialHandoverStatus::SUBMITTED) {
                $cancelled = CashHandoverService::cancel($handover, $actor, $reason);
                foreach ($affectedTxIds as $txId) {
                    $auditRefsByTx[$txId]['cancelled_handovers'][] = [
                        'handover_id' => $cancelled->id,
                        'handover_number' => $cancelled->handover_number,
                        'requested_amount' => (float) $cancelled->total_requested_amount,
                    ];
                }
            } elseif ($handover->status === FinancialHandoverStatus::CONFIRMED) {
                $reversed = CashHandoverService::reverse($handover, $reason, $actor, suppressSideEffects: true);
                foreach ($affectedTxIds as $txId) {
                    $auditRefsByTx[$txId]['reversed_handovers'][] = [
                        'handover_id' => $reversed->id,
                        'handover_number' => $reversed->handover_number,
                        'confirmed_amount' => (float) $reversed->total_confirmed_amount,
                        'extra_amount' => (float) ($reversed->metadata['extra_amount'] ?? 0),
                        'original_treasury_id' => $reversed->treasury_transaction_id,
                        'reversal_treasury_id' => $reversed->metadata['reversal_treasury_transaction_id'] ?? null,
                    ];
                }
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     */
    private static function reverseReceipts(
        Collection $receipts,
        string $reason,
        User $actor,
        array &$auditRefsByTx,
    ): void {
        foreach ($receipts->sortBy('id') as $receipt) {
            $receipt->refresh();
            $txId = (int) $receipt->source_id;

            if ($receipt->status === FinancialReceiptStatus::CONFIRMED) {
                $reversed = FinancialReceiptService::reverse($receipt, $reason, $actor, suppressSideEffects: true);
                $auditRefsByTx[$txId]['reversed_receipts'][] = [
                    'receipt_id' => $reversed->id,
                    'receipt_number' => $reversed->receipt_number,
                    'amount' => (float) $reversed->amount,
                    'payment_method' => $reversed->payment_method?->value,
                    'original_treasury_id' => $reversed->metadata['treasury_transaction_id'] ?? null,
                    'reversal_treasury_id' => $reversed->metadata['reversal_treasury_transaction_id'] ?? null,
                ];
            } elseif ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION) {
                $cancelled = FinancialReceiptService::cancelPending($receipt, $reason, $actor);
                $auditRefsByTx[$txId]['cancelled_receipts'][] = [
                    'receipt_id' => $cancelled->id,
                    'receipt_number' => $cancelled->receipt_number,
                    'amount' => (float) $cancelled->amount,
                    'payment_method' => $cancelled->payment_method?->value,
                ];
            }
        }
    }

    /**
     * @param  array<int, Collection<int, Invoice>>  $invoicesByTx
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     */
    private static function settleInvoices(
        array $invoicesByTx,
        string $operationId,
        string $reason,
        User $actor,
        array &$auditRefsByTx,
    ): void {
        $handled = [];
        foreach ($invoicesByTx as $txId => $txInvoices) {
            foreach ($txInvoices as $invoice) {
                if (isset($handled[$invoice->id])) {
                    continue;
                }
                $handled[$invoice->id] = true;

                $isEmptyMirror = ($invoice->metadata['financial_flow'] ?? null) === 'service_mirror'
                    && ! $invoice->items()->exists()
                    && ! FinancialReceipt::forSource(FinancialReceipt::SOURCE_INVOICE, $invoice->id)->exists();

                if ($isEmptyMirror) {
                    $auditRefsByTx[$txId]['settled_invoices'][] = [
                        'invoice_id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'action' => 'deleted_empty_mirror',
                    ];
                    $invoice->delete();

                    continue;
                }

                $invoice->payment_status = PaymentStatus::CANCELLED;
                $invoice->remaining_amount = 0;
                $invoice->metadata = array_merge($invoice->metadata ?? [], [
                    'cancelled_by_service_deletion' => true,
                    'deletion_operation_id' => $operationId,
                    'cancellation_reason' => $reason,
                    'cancelled_at' => now()->toDateTimeString(),
                    'cancelled_by' => $actor->id,
                ]);
                $invoice->saveQuietly();

                $auditRefsByTx[$txId]['settled_invoices'][] = [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'action' => 'cancelled',
                ];
            }
        }
    }

    /**
     * @param  array<int, Collection<int, Debt>>  $debtsByTx
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     */
    private static function settleDebts(
        array $debtsByTx,
        string $operationId,
        string $reason,
        User $actor,
        array &$auditRefsByTx,
    ): void {
        $handled = [];
        foreach ($debtsByTx as $txId => $txDebts) {
            foreach ($txDebts as $debt) {
                if (isset($handled[$debt->id])) {
                    continue;
                }
                $handled[$debt->id] = true;

                $debt->status = 'cancelled';
                $debt->remaining_amount = 0;
                $debt->metadata = array_merge($debt->metadata ?? [], [
                    'cancelled_by_service_deletion' => true,
                    'deletion_operation_id' => $operationId,
                    'cancellation_reason' => $reason,
                    'cancelled_at' => now()->toDateTimeString(),
                    'cancelled_by' => $actor->id,
                ]);
                $debt->saveQuietly();

                $auditRefsByTx[$txId]['settled_debts'][] = [
                    'debt_id' => $debt->id,
                    'debt_number' => $debt->debt_number,
                    'action' => 'cancelled',
                ];
            }
        }
    }

    /**
     * Settle fully-selected batch deposits by removing their items and the deposit record,
     * while preserving financial proof references for audit logs and file protection.
     *
     * @param  Collection<int, UnifiedBatchDeposit>  $batchDeposits
     * @param  array<int, int>  $ids
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     * @return array<int, string>
     */
    private static function settleBatchDeposits(
        Collection $batchDeposits,
        array $ids,
        array &$auditRefsByTx,
    ): array {
        $protectedProofs = [];

        foreach ($batchDeposits->sortBy('id') as $deposit) {
            $deposit->refresh();
            $items = $deposit->items()->orderBy('id')->get();

            if (! empty($deposit->receipt_path) && is_string($deposit->receipt_path)) {
                $protectedProofs[] = $deposit->receipt_path;
            }

            $amountsByTx = [];
            foreach ($items as $item) {
                $txId = (int) $item->service_transaction_id;
                if (in_array($txId, $ids, true)) {
                    $amountsByTx[$txId] = round(($amountsByTx[$txId] ?? 0.0) + (float) $item->amount, 2);
                }
            }

            foreach ($amountsByTx as $txId => $allocatedAmount) {
                $auditRefsByTx[$txId]['settled_batch_deposits'][] = [
                    'batch_deposit_id' => $deposit->id,
                    'deposit_number' => $deposit->deposit_number,
                    'deposit_date' => $deposit->deposit_date?->toDateString(),
                    'bank_name' => $deposit->bank_name,
                    'reference_number' => $deposit->reference_number,
                    'total_amount' => (float) $deposit->total_amount,
                    'allocated_amount' => $allocatedAmount,
                    'receipt_path' => $deposit->receipt_path,
                    'action' => 'deleted',
                ];
            }

            $deposit->items()->delete();
            $deposit->delete();
        }

        return array_values(array_unique($protectedProofs));
    }

    /**
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     */
    private static function closeDeficiencyTasks(
        Collection $tasks,
        string $reason,
        User $actor,
        array &$auditRefsByTx,
    ): void {
        foreach ($tasks->sortBy('id') as $task) {
            if ($task->status !== 'open') {
                continue;
            }

            $task->update([
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolved_by_user_id' => $actor->id,
                'resolution_notes' => $reason,
            ]);

            $txId = (int) ($task->service_transaction_id ?: $task->taskable_id);
            if (isset($auditRefsByTx[$txId])) {
                $auditRefsByTx[$txId]['closed_tasks'][] = [
                    'task_id' => $task->id,
                    'task_code' => $task->task_code,
                ];
            }
        }
    }

    /**
     * @param  array<int, int>  $companyIds
     * @param  array<int, float>  $balancesBefore
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @return array<int, float>
     */
    private static function verifyTreasuryDeltas(
        array $companyIds,
        array $balancesBefore,
        array $companyImpacts,
    ): array {
        $balancesAfter = [];
        foreach ($companyIds as $companyId) {
            $balancesAfter[$companyId] = FinancialTreasuryService::balance($companyId);
            $actual = round($balancesAfter[$companyId] - $balancesBefore[$companyId], 2);
            $expected = round((float) ($companyImpacts[$companyId]['treasury_delta'] ?? 0.0), 2);

            if (abs($actual - $expected) > 0.009) {
                throw ValidationException::withMessages([
                    'treasury' => __('financial.errors.deletion_treasury_mismatch', [
                        'expected' => number_format($expected, 2),
                        'actual' => number_format($actual, 2),
                    ]),
                ]);
            }
        }

        return $balancesAfter;
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<int, float>  $balancesBefore
     * @param  array<int, float>  $balancesAfter
     * @param  array<int, array<string, mixed>>  $auditRefsByTx
     * @return array{0: array<int, int>, 1: array<int, array<string, mixed>>, 2: array<int, string>, 3: array<int, string>}
     */
    private static function recordAuditLogs(
        Collection $transactions,
        string $operationId,
        string $reason,
        User $actor,
        array $balancesBefore,
        array $balancesAfter,
        array $auditRefsByTx,
    ): array {
        $auditLogIds = [];
        $deleted = [];
        $candidateFiles = [];
        $protectedProofs = [];

        foreach ($transactions->sortBy('id') as $transaction) {
            $txId = (int) $transaction->id;
            $companyId = (int) ($transaction->company_id ?? 0);
            $meta = $transaction->metadata ?? [];
            $preservedFinancialProofs = [];

            foreach (self::FINANCIAL_PROOF_ATTACHMENT_KEYS as $key) {
                if (! empty($meta[$key]) && is_string($meta[$key])) {
                    $preservedFinancialProofs[$key] = $meta[$key];
                    $protectedProofs[] = $meta[$key];
                }
            }

            $batchDepositProofs = collect($auditRefsByTx[$txId]['settled_batch_deposits'] ?? [])
                ->pluck('receipt_path')
                ->filter(fn ($path) => is_string($path) && $path !== '')
                ->unique()
                ->values()
                ->all();

            if ($batchDepositProofs !== []) {
                $preservedFinancialProofs['batch_deposit_receipts'] = $batchDepositProofs;
                foreach ($batchDepositProofs as $path) {
                    $protectedProofs[] = $path;
                }
            }

            foreach (self::OPERATIONAL_ATTACHMENT_KEYS as $key) {
                if (! empty($meta[$key]) && is_string($meta[$key])) {
                    $candidateFiles[] = $meta[$key];
                }
            }

            $log = UnifiedAuditLog::create([
                'company_id' => $companyId > 0 ? $companyId : 1,
                'auditable_type' => ServiceTransaction::class,
                'auditable_id' => $txId,
                'service_transaction_id' => $txId,
                'user_id' => $actor->id,
                'action_type' => 'service_transaction_deleted_permanently',
                'old_status' => $transaction->workflow_status,
                'new_status' => 'deleted_permanently',
                'payload' => [
                    'operation_id' => $operationId,
                    'service_transaction_id' => $txId,
                    'transaction_number' => $transaction->transaction_number,
                    'company_id' => $transaction->company_id,
                    'total_amount' => (float) $transaction->total_amount,
                    'paid_amount' => (float) $transaction->paid_amount,
                    'actor_id' => $actor->id,
                    'reason' => $reason,
                    'executed_at' => now()->toDateTimeString(),
                    'treasury_before' => $companyId > 0 ? ($balancesBefore[$companyId] ?? null) : null,
                    'treasury_after' => $companyId > 0 ? ($balancesAfter[$companyId] ?? null) : null,
                    'treasury_delta' => $companyId > 0
                        ? round(($balancesAfter[$companyId] ?? 0.0) - ($balancesBefore[$companyId] ?? 0.0), 2)
                        : 0.0,
                    'preserved_financial_proofs' => $preservedFinancialProofs,
                    'reversals' => $auditRefsByTx[$txId],
                ],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            $auditLogIds[] = $log->id;
            $deleted[] = [
                'id' => $txId,
                'transaction_number' => $transaction->transaction_number,
                'company_id' => $transaction->company_id,
            ];
        }

        return [$auditLogIds, $deleted, $candidateFiles, array_values(array_unique($protectedProofs))];
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<int, int>  $ids
     */
    private static function deleteTransactions(Collection $transactions, array $ids): void
    {
        try {
            foreach ($ids as $txId) {
                self::$authorizedTransactionIds[$txId] = true;
            }

            foreach ($transactions->sortBy('id') as $transaction) {
                $transaction->delete();
            }
        } finally {
            self::$authorizedTransactionIds = [];
        }
    }

    /**
     * @param  array<int, string>  $filesToClean
     */
    private static function schedulePostCommitFileCleanup(array $filesToClean): void
    {
        if ($filesToClean === []) {
            return;
        }

        DB::afterCommit(function () use ($filesToClean): void {
            $disk = Storage::disk('public');
            foreach ($filesToClean as $path) {
                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            }
        });
    }

    private static function assertActiveSuperAdmin(User $user): User
    {
        $freshUser = User::query()->find($user->getKey());

        if ($freshUser === null
            || $freshUser->status !== 'active'
            || ! $freshUser->isSuperAdmin()
            || ! Gate::forUser($freshUser)->allows('deletePermanently', ServiceTransaction::class)) {
            throw new AuthorizationException(__('financial.errors.super_admin_only_permanent_deletion'));
        }

        return $freshUser;
    }

    /**
     * @param  array<int|string>  $transactionIds
     * @return array<int, int>
     */
    private static function normalizeIds(array $transactionIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(fn ($id) => (int) $id, $transactionIds),
            fn (int $id) => $id > 0,
        )));

        sort($ids);

        if ($ids === []) {
            throw ValidationException::withMessages([
                'transaction_ids' => __('financial.errors.transaction_ids_required'),
            ]);
        }

        return $ids;
    }

    /**
     * @param  array<int, int>  $ids
     * @param  Collection<int, ServiceTransaction>  $transactions
     */
    private static function assertAllFound(array $ids, Collection $transactions): void
    {
        $missing = array_values(array_diff($ids, $transactions->keys()->map(fn ($id) => (int) $id)->all()));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'transaction_ids' => __('financial.errors.transactions_not_found', [
                    'ids' => implode(', ', $missing),
                ]),
            ]);
        }
    }

    /**
     * @param  array<int, string>  $paths
     * @param  array<int, string>  $protectedPaths
     * @return array<int, string>
     */
    private static function filterExclusiveFiles(array $paths, array $protectedPaths = []): array
    {
        $paths = array_values(array_diff($paths, $protectedPaths));

        if ($paths === []) {
            return [];
        }

        $allTxAttachmentKeys = array_values(array_unique(array_merge(
            self::OPERATIONAL_ATTACHMENT_KEYS,
            self::FINANCIAL_PROOF_ATTACHMENT_KEYS,
        )));

        $txShared = ServiceTransaction::query()
            ->where(function ($query) use ($paths, $allTxAttachmentKeys): void {
                foreach ($allTxAttachmentKeys as $key) {
                    $query->orWhereIn("metadata->{$key}", $paths);
                }
            })
            ->get(['metadata'])
            ->flatMap(function (ServiceTransaction $tx) use ($allTxAttachmentKeys): array {
                $meta = $tx->metadata ?? [];
                $found = [];
                foreach ($allTxAttachmentKeys as $key) {
                    if (! empty($meta[$key]) && is_string($meta[$key])) {
                        $found[] = $meta[$key];
                    }
                }

                return $found;
            });

        $invoiceShared = Invoice::query()
            ->whereIn('metadata->proof_path', $paths)
            ->get(['metadata'])
            ->map(fn (Invoice $invoice) => $invoice->metadata['proof_path'] ?? null);

        $shared = collect()
            ->merge(FinancialReceipt::query()->whereIn('proof_path', $paths)->pluck('proof_path'))
            ->merge(FinancialDisbursement::query()->whereIn('receipt_proof', $paths)->pluck('receipt_proof'))
            ->merge(UnifiedBatchDeposit::query()->whereIn('receipt_path', $paths)->pluck('receipt_path'))
            ->merge(UnifiedSuspenseAmount::query()->whereIn('receipt_path', $paths)->pluck('receipt_path'))
            ->merge(FinancialApprovalRequestItem::query()->whereIn('proof_path', $paths)->pluck('proof_path'))
            ->merge($txShared)
            ->merge($invoiceShared)
            ->filter()
            ->unique()
            ->all();

        return array_values(array_diff($paths, $shared));
    }
}
