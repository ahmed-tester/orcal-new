<?php

namespace App\Services\ServiceTransactions;

use App\Enums\FinancialDisbursementType;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\Company;
use App\Models\Debt;
use App\Models\FinancialDisbursement;
use App\Models\FinancialDisbursementPayment;
use App\Models\FinancialReceipt;
use App\Models\Invoice;
use App\Models\ServiceTransaction;
use App\Models\UnifiedBatchDepositItem;
use App\Models\UnifiedDeficiencyTask;
use App\Models\UnifiedSuspenseAmount;
use App\Services\Financial\FinancialTreasuryService;
use Illuminate\Support\Collection;

class ServiceTransactionDeletionAnalyzer
{
    /**
     * Read-only inspection engine shared by preview() and execute().
     *
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @return array<string, mixed>
     */
    public static function analyze(Collection $transactions): array
    {
        $ids = $transactions->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
        $deps = self::loadDependents($transactions, $ids);

        $blockers = [];
        $companyImpacts = [];

        $transactionSummaries = self::inspectTransactions(
            $transactions,
            $deps,
            $companyImpacts,
            $blockers,
        );

        self::inspectHandovers(
            $deps['handovers'],
            $deps['suspense_amounts'],
            $ids,
            $companyImpacts,
            $blockers,
        );

        self::checkTreasuryBalances($companyImpacts, $blockers);

        $fingerprint = self::buildFingerprint($transactions, $deps);

        return [
            'fingerprint' => $fingerprint,
            'has_blockers' => $blockers !== [],
            'blockers' => $blockers,
            'transactions' => $transactionSummaries,
            'counts' => [
                'transactions' => $transactions->count(),
                'receipts' => $deps['receipts']->count(),
                'handovers' => $deps['handovers']->count(),
                'disbursements' => $deps['disbursements']->count(),
                'invoices' => $deps['invoices']->count(),
                'debts' => $deps['debts']->count(),
                'suspense_amounts' => $deps['suspense_amounts']->count(),
                'batch_deposits' => $deps['batch_deposit_items']->pluck('batch_deposit_id')->unique()->count(),
                'open_tasks' => $deps['tasks']->where('status', 'open')->count(),
            ],
            'company_impacts' => $companyImpacts,
            'models' => [
                'receipts' => $deps['receipts'],
                'handovers' => $deps['handovers'],
                'disbursements' => $deps['disbursements'],
                'invoices_by_tx' => $deps['invoices_by_tx'],
                'debts_by_tx' => $deps['debts_by_tx'],
                'suspense_amounts' => $deps['suspense_amounts'],
                'tasks' => $deps['tasks'],
            ],
        ];
    }

    /**
     * Batch-load all linked records without N+1 queries.
     *
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<int, int>  $ids
     * @return array<string, mixed>
     */
    private static function loadDependents(Collection $transactions, array $ids): array
    {
        $receipts = FinancialReceipt::query()
            ->where('source_type', FinancialReceipt::SOURCE_SERVICE_TRANSACTION)
            ->whereIn('source_id', $ids)
            ->orderBy('id')
            ->get();

        $handoverIds = $receipts->isEmpty()
            ? []
            : CashHandoverItem::query()
                ->whereIn('financial_receipt_id', $receipts->pluck('id')->all())
                ->pluck('cash_handover_id')
                ->unique()
                ->sort()
                ->values()
                ->all();

        $handovers = $handoverIds === []
            ? collect()
            : CashHandover::query()
                ->with(['items.receipt'])
                ->whereIn('id', $handoverIds)
                ->orderBy('id')
                ->get();

        $disbursements = FinancialDisbursement::query()
            ->with(['payments'])
            ->where('source_type', FinancialDisbursement::SOURCE_SERVICE_TRANSACTION)
            ->whereIn('source_id', $ids)
            ->orderBy('id')
            ->get();

        $invoices = self::loadInvoices($transactions, $ids);
        $debts = self::loadDebts($transactions, $ids);
        $suspenseAmounts = self::loadSuspenseAmounts($transactions, $receipts, $handovers, $ids);

        $batchDepositItems = UnifiedBatchDepositItem::query()
            ->whereIn('service_transaction_id', $ids)
            ->orderBy('id')
            ->get();

        $tasks = UnifiedDeficiencyTask::query()
            ->where(function ($query) use ($ids): void {
                $query->whereIn('service_transaction_id', $ids)
                    ->orWhere(function ($sub) use ($ids): void {
                        $sub->where('taskable_type', ServiceTransaction::class)
                            ->whereIn('taskable_id', $ids);
                    });
            })
            ->orderBy('id')
            ->get();

        [$invoicesByTx, $debtsByTx] = self::groupMirrorDocuments($transactions, $invoices, $debts, $ids);

        return [
            'receipts' => $receipts,
            'handovers' => $handovers,
            'disbursements' => $disbursements,
            'invoices' => $invoices,
            'debts' => $debts,
            'invoices_by_tx' => $invoicesByTx,
            'debts_by_tx' => $debtsByTx,
            'suspense_amounts' => $suspenseAmounts,
            'batch_deposit_items' => $batchDepositItems,
            'tasks' => $tasks,
        ];
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<int, int>  $ids
     */
    private static function loadInvoices(Collection $transactions, array $ids): Collection
    {
        $autoIds = $transactions
            ->map(fn (ServiceTransaction $tx) => $tx->metadata['auto_invoice_id'] ?? null)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return Invoice::query()
            ->where(function ($query) use ($autoIds, $ids): void {
                if ($autoIds !== []) {
                    $query->whereIn('id', $autoIds);
                }
                foreach ($ids as $txId) {
                    $query->orWhere('metadata->service_transaction_id', $txId);
                }
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<int, int>  $ids
     */
    private static function loadDebts(Collection $transactions, array $ids): Collection
    {
        $autoIds = $transactions
            ->map(fn (ServiceTransaction $tx) => $tx->metadata['auto_debt_id'] ?? null)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return Debt::query()
            ->withCount('collections')
            ->where(function ($query) use ($autoIds, $ids): void {
                if ($autoIds !== []) {
                    $query->whereIn('id', $autoIds);
                }
                foreach ($ids as $txId) {
                    $query->orWhere('metadata->service_transaction_id', $txId);
                }
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<int, int>  $ids
     */
    private static function loadSuspenseAmounts(
        Collection $transactions,
        Collection $receipts,
        Collection $handovers,
        array $ids,
    ): Collection {
        $metaIds = collect()
            ->merge($transactions->map(fn (ServiceTransaction $tx) => $tx->metadata['suspense_amount_id'] ?? null))
            ->merge($receipts->map(fn (FinancialReceipt $r) => $r->metadata['suspense_amount_id'] ?? null))
            ->merge($handovers->map(fn (CashHandover $h) => $h->metadata['suspense_amount_id'] ?? null))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return UnifiedSuspenseAmount::query()
            ->where(function ($query) use ($ids, $metaIds): void {
                $query->whereIn('allocated_service_transaction_id', $ids);
                if ($metaIds !== []) {
                    $query->orWhereIn('id', $metaIds);
                }
            })
            ->orderBy('id')
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<int, int>  $ids
     * @return array{0: array<int, Collection<int, Invoice>>, 1: array<int, Collection<int, Debt>>}
     */
    private static function groupMirrorDocuments(
        Collection $transactions,
        Collection $invoices,
        Collection $debts,
        array $ids,
    ): array {
        $invoicesByTx = [];
        $debtsByTx = [];

        foreach ($ids as $txId) {
            $tx = $transactions->get($txId);
            $autoInvId = (int) ($tx->metadata['auto_invoice_id'] ?? 0);
            $invoicesByTx[$txId] = $invoices->filter(
                fn (Invoice $inv) => $inv->id === $autoInvId
                    || (int) ($inv->metadata['service_transaction_id'] ?? 0) === $txId
            )->values();

            $autoDebtId = (int) ($tx->metadata['auto_debt_id'] ?? 0);
            $debtsByTx[$txId] = $debts->filter(
                fn (Debt $debt) => $debt->id === $autoDebtId
                    || (int) ($debt->metadata['service_transaction_id'] ?? 0) === $txId
            )->values();
        }

        return [$invoicesByTx, $debtsByTx];
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<string, mixed>  $deps
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  array<int, array<string, mixed>>  $blockers
     * @return array<int, array<string, mixed>>
     */
    private static function inspectTransactions(
        Collection $transactions,
        array $deps,
        array &$companyImpacts,
        array &$blockers,
    ): array {
        $receiptsByTx = $deps['receipts']->groupBy(fn (FinancialReceipt $r) => (int) $r->source_id);
        $disbursementsByTx = $deps['disbursements']->groupBy(fn (FinancialDisbursement $d) => (int) $d->source_id);
        $summaries = [];

        foreach ($transactions->sortBy('id') as $transaction) {
            $txId = (int) $transaction->id;
            $companyId = (int) ($transaction->company_id ?? 0);
            self::ensureCompanyImpact($companyImpacts, $companyId, $transaction->company);

            $txReceipts = $receiptsByTx->get($txId, collect());
            $txDisbursements = $disbursementsByTx->get($txId, collect());
            $txBlockers = [];

            $hasLinkedSuspense = $deps['suspense_amounts']->contains(
                fn (UnifiedSuspenseAmount $s) => (int) $s->allocated_service_transaction_id === $txId
            );
            if ((float) $transaction->paid_amount > 0.009 && $txReceipts->isEmpty() && ! $hasLinkedSuspense) {
                $txBlockers[] = __('financial.errors.deletion_unmatched_legacy_payment');
            }

            self::inspectTransactionReceipts($txReceipts, $companyId, $companyImpacts, $txBlockers);
            self::inspectTransactionDisbursements($txDisbursements, $companyId, $companyImpacts, $txBlockers);
            self::inspectTransactionMirrors(
                $deps['invoices_by_tx'][$txId],
                $deps['debts_by_tx'][$txId],
                $companyId,
                $companyImpacts,
                $txBlockers,
            );

            $uniqueBlockers = array_values(array_unique($txBlockers));
            foreach ($uniqueBlockers as $message) {
                $blockers[] = [
                    'transaction_id' => $txId,
                    'transaction_number' => $transaction->transaction_number,
                    'message' => $message,
                ];
            }

            $summaries[] = [
                'id' => $txId,
                'transaction_number' => $transaction->transaction_number,
                'company_id' => $companyId,
                'company_name' => $companyImpacts[$companyId]['company_name'],
                'service_name' => $transaction->display_service_name,
                'beneficiary_name' => $transaction->display_beneficiary,
                'total_amount' => (float) $transaction->total_amount,
                'paid_amount' => (float) $transaction->paid_amount,
                'receipts_count' => $txReceipts->count(),
                'disbursements_count' => $txDisbursements->count(),
                'blockers' => $uniqueBlockers,
            ];
        }

        return $summaries;
    }

    /**
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  array<int, string>  $txBlockers
     */
    private static function inspectTransactionReceipts(
        Collection $receipts,
        int $companyId,
        array &$companyImpacts,
        array &$txBlockers,
    ): void {
        foreach ($receipts as $receipt) {
            if ((int) $receipt->company_id !== $companyId) {
                $txBlockers[] = __('financial.errors.deletion_company_mismatch', ['document' => $receipt->receipt_number]);
            }

            if ($receipt->status === FinancialReceiptStatus::CONFIRMED && $receipt->refundedAmount() > 0.009) {
                $txBlockers[] = __('financial.errors.deletion_surplus_already_refunded', ['receipt' => $receipt->receipt_number]);
            }

            if ($receipt->status !== FinancialReceiptStatus::CONFIRMED || $receipt->isAllocatedTreasuryCash()) {
                continue;
            }

            if (! $receipt->isCash()
                && ! empty($receipt->metadata['treasury_transaction_id'])
                && empty($receipt->metadata['reversal_treasury_transaction_id'])) {
                $companyImpacts[$companyId]['treasury_delta'] = round(
                    $companyImpacts[$companyId]['treasury_delta'] - (float) $receipt->amount,
                    2
                );
            } elseif ($receipt->isCash()) {
                $unhanded = max(0.0, round((float) $receipt->amount - $receipt->handedOverAmount(), 2));
                if ($unhanded > 0.009) {
                    $companyImpacts[$companyId]['custody_delta'] = round(
                        $companyImpacts[$companyId]['custody_delta'] - $unhanded,
                        2
                    );
                }
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  array<int, string>  $txBlockers
     */
    private static function inspectTransactionDisbursements(
        Collection $disbursements,
        int $companyId,
        array &$companyImpacts,
        array &$txBlockers,
    ): void {
        foreach ($disbursements as $disbursement) {
            if ((int) $disbursement->company_id !== $companyId) {
                $txBlockers[] = __('financial.errors.deletion_company_mismatch', ['document' => $disbursement->disbursement_number]);
            }

            if ($disbursement->disbursement_type === FinancialDisbursementType::TREASURY_DIRECT
                && ! $disbursement->isReversed()
                && ! empty($disbursement->treasury_transaction_id)) {
                $companyImpacts[$companyId]['treasury_delta'] = round(
                    $companyImpacts[$companyId]['treasury_delta'] + (float) $disbursement->amount,
                    2
                );
            }

            foreach ($disbursement->payments as $payment) {
                if (! $payment->isReversed()) {
                    $companyImpacts[$companyId]['treasury_delta'] = round(
                        $companyImpacts[$companyId]['treasury_delta'] + (float) $payment->amount,
                        2
                    );
                }
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  array<int, string>  $txBlockers
     */
    private static function inspectTransactionMirrors(
        Collection $invoices,
        Collection $debts,
        int $companyId,
        array &$companyImpacts,
        array &$txBlockers,
    ): void {
        foreach ($debts as $debt) {
            if ((int) ($debt->collections_count ?? 0) > 0) {
                $txBlockers[] = __('financial.errors.deletion_debt_has_independent_collections', ['debt' => $debt->debt_number]);
            }

            if ($debt->status !== 'cancelled' && (float) $debt->remaining_amount > 0.009) {
                $companyImpacts[$companyId]['receivables_delta'] = round(
                    $companyImpacts[$companyId]['receivables_delta'] - (float) $debt->remaining_amount,
                    2
                );
            }
        }

        foreach ($invoices as $invoice) {
            $hasIndependentReceipts = FinancialReceipt::forSource(FinancialReceipt::SOURCE_INVOICE, $invoice->id)
                ->whereIn('status', [
                    FinancialReceiptStatus::CONFIRMED->value,
                    FinancialReceiptStatus::PENDING_CONFIRMATION->value,
                ])
                ->exists();

            if ($hasIndependentReceipts) {
                $txBlockers[] = __('financial.errors.deletion_invoice_has_independent_receipts', ['invoice' => $invoice->invoice_number]);
            }
        }
    }

    /**
     * Block partial selection of shared handovers and accumulate full handover OUTGOING delta.
     *
     * @param  array<int, int>  $ids
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  array<int, array<string, mixed>>  $blockers
     */
    private static function inspectHandovers(
        Collection $handovers,
        Collection $suspenseAmounts,
        array $ids,
        array &$companyImpacts,
        array &$blockers,
    ): void {
        $outsideIdsToFetch = [];
        $partialHandovers = [];

        foreach ($handovers as $handover) {
            if (! in_array($handover->status, [FinancialHandoverStatus::SUBMITTED, FinancialHandoverStatus::CONFIRMED], true)) {
                continue;
            }

            $outsideSourceIds = [];
            $hasNonService = false;

            foreach ($handover->items as $item) {
                $receipt = $item->receipt;
                if (! $receipt) {
                    continue;
                }

                if ($receipt->source_type !== FinancialReceipt::SOURCE_SERVICE_TRANSACTION) {
                    $hasNonService = true;
                } elseif (! in_array((int) $receipt->source_id, $ids, true)) {
                    $outsideSourceIds[] = (int) $receipt->source_id;
                    $outsideIdsToFetch[] = (int) $receipt->source_id;
                }
            }

            if ($hasNonService || $outsideSourceIds !== []) {
                $partialHandovers[] = [
                    'handover' => $handover,
                    'outside_ids' => array_values(array_unique($outsideSourceIds)),
                ];

                continue;
            }

            if ($handover->status === FinancialHandoverStatus::CONFIRMED) {
                self::accumulateConfirmedHandoverImpact($handover, $suspenseAmounts, $ids, $companyImpacts, $blockers);
            }
        }

        if ($partialHandovers === []) {
            return;
        }

        $outsideNumbers = $outsideIdsToFetch === []
            ? collect()
            : ServiceTransaction::query()
                ->whereIn('id', array_values(array_unique($outsideIdsToFetch)))
                ->pluck('transaction_number', 'id');

        foreach ($partialHandovers as $entry) {
            $handover = $entry['handover'];
            $siblings = collect($entry['outside_ids'])
                ->map(fn ($id) => $outsideNumbers->get($id) ?? ('#'.$id))
                ->values()
                ->all();

            $blockers[] = [
                'transaction_id' => null,
                'transaction_number' => $handover->handover_number,
                'message' => __('financial.errors.deletion_partial_shared_handover', [
                    'handover' => $handover->handover_number,
                    'transactions' => $siblings !== [] ? implode(', ', $siblings) : '—',
                ]),
            ];
        }
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  array<int, array<string, mixed>>  $blockers
     */
    private static function accumulateConfirmedHandoverImpact(
        CashHandover $handover,
        Collection $suspenseAmounts,
        array $ids,
        array &$companyImpacts,
        array &$blockers,
    ): void {
        $companyId = (int) $handover->company_id;
        self::ensureCompanyImpact($companyImpacts, $companyId);

        $suspenseId = $handover->metadata['suspense_amount_id'] ?? null;
        if ($suspenseId) {
            $suspense = $suspenseAmounts->get((int) $suspenseId) ?? UnifiedSuspenseAmount::find($suspenseId);
            if ($suspense && $suspense->status === 'allocated'
                && ! in_array((int) $suspense->allocated_service_transaction_id, $ids, true)) {
                $blockers[] = [
                    'transaction_id' => null,
                    'transaction_number' => $handover->handover_number,
                    'message' => __('financial.errors.deletion_handover_surplus_allocated_elsewhere', [
                        'handover' => $handover->handover_number,
                    ]),
                ];
            }
        }

        $amount = round((float) $handover->total_confirmed_amount + (float) ($handover->metadata['extra_amount'] ?? 0), 2);
        $companyImpacts[$companyId]['treasury_delta'] = round($companyImpacts[$companyId]['treasury_delta'] - $amount, 2);
    }

    /**
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  array<int, array<string, mixed>>  $blockers
     */
    private static function checkTreasuryBalances(array &$companyImpacts, array &$blockers): void
    {
        foreach ($companyImpacts as $companyId => $impact) {
            if ($companyId <= 0) {
                continue;
            }

            $projected = round($impact['current_treasury_balance'] + $impact['treasury_delta'], 2);
            $companyImpacts[$companyId]['projected_treasury_balance'] = $projected;

            if ($impact['treasury_delta'] < -0.009 && $projected < -0.009) {
                $blockers[] = [
                    'transaction_id' => null,
                    'transaction_number' => $impact['company_name'],
                    'message' => __('financial.errors.deletion_insufficient_treasury_balance', [
                        'company' => $impact['company_name'],
                        'balance' => number_format($impact['current_treasury_balance'], 2),
                        'delta' => number_format($impact['treasury_delta'], 2),
                    ]),
                ];
            }
        }
    }

    /**
     * @param  Collection<int, ServiceTransaction>  $transactions
     * @param  array<string, mixed>  $deps
     */
    private static function buildFingerprint(Collection $transactions, array $deps): string
    {
        $payload = [
            'transactions' => $transactions->sortBy('id')->map(fn (ServiceTransaction $tx) => [
                'id' => $tx->id,
                'updated_at' => $tx->updated_at?->toDateTimeString(),
                'total' => (string) $tx->total_amount,
                'paid' => (string) $tx->paid_amount,
                'status' => $tx->workflow_status,
            ])->values()->all(),
            'receipts' => $deps['receipts']->sortBy('id')->map(fn (FinancialReceipt $r) => [
                'id' => $r->id,
                'status' => $r->status?->value,
                'amount' => (string) $r->amount,
                'updated_at' => $r->updated_at?->toDateTimeString(),
            ])->values()->all(),
            'handovers' => $deps['handovers']->sortBy('id')->map(fn (CashHandover $h) => [
                'id' => $h->id,
                'status' => $h->status?->value,
                'confirmed' => (string) $h->total_confirmed_amount,
                'updated_at' => $h->updated_at?->toDateTimeString(),
            ])->values()->all(),
            'disbursements' => $deps['disbursements']->sortBy('id')->map(fn (FinancialDisbursement $d) => [
                'id' => $d->id,
                'status' => $d->status?->value,
                'reversed' => $d->isReversed(),
                'payments' => $d->payments->sortBy('id')->map(fn (FinancialDisbursementPayment $p) => [
                    'id' => $p->id,
                    'reversed' => $p->isReversed(),
                    'amount' => (string) $p->amount,
                ])->values()->all(),
            ])->values()->all(),
            'invoices' => $deps['invoices']->sortBy('id')->map(fn (Invoice $i) => [
                'id' => $i->id,
                'status' => $i->payment_status?->value,
                'paid' => (string) $i->paid_amount,
            ])->values()->all(),
            'debts' => $deps['debts']->sortBy('id')->map(fn (Debt $d) => [
                'id' => $d->id,
                'status' => $d->status,
                'paid' => (string) $d->paid_amount,
            ])->values()->all(),
            'suspense' => $deps['suspense_amounts']->sortBy('id')->map(fn (UnifiedSuspenseAmount $s) => [
                'id' => $s->id,
                'status' => $s->status,
                'allocated_tx' => $s->allocated_service_transaction_id,
            ])->values()->all(),
            'tasks' => $deps['tasks']->sortBy('id')->map(fn (UnifiedDeficiencyTask $t) => [
                'id' => $t->id,
                'status' => $t->status,
            ])->values()->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<int, array<string, mixed>>  $companyImpacts
     */
    private static function ensureCompanyImpact(array &$companyImpacts, int $companyId, ?Company $company = null): void
    {
        if (isset($companyImpacts[$companyId])) {
            return;
        }

        $model = $company ?? ($companyId > 0 ? Company::find($companyId) : null);
        $companyImpacts[$companyId] = [
            'company_id' => $companyId,
            'company_name' => $model?->trade_name ?: ($model?->name ?? '—'),
            'current_treasury_balance' => $companyId > 0 ? FinancialTreasuryService::balance($companyId) : 0.0,
            'treasury_delta' => 0.0,
            'custody_delta' => 0.0,
            'receivables_delta' => 0.0,
        ];
    }
}
