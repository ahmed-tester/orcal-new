<?php

namespace App\Services\Payroll;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Enums\TreasuryTransactionType;
use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\Company;
use App\Models\FinancialReceipt;
use App\Models\InstallmentPayment;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedSuspenseAmount;
use App\Services\Financial\FinancialTreasuryService;
use Illuminate\Support\Collection;

/**
 * Read-only dependency analysis, hard-blocker detection, ledger reconciliation,
 * treasury impact forecasting, and deterministic fingerprinting engine for
 * permanent payroll/collection record deletion.
 */
final class PayrollRecordDeletionAnalyzer
{
    /**
     * Batch-load dependents (read-only) and analyze a collection of selected PayrollRecords.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords  Keyed by PayrollRecord id
     * @return array<string, mixed>
     */
    public static function analyze(Collection $selectedRecords): array
    {
        $selectedIds = $selectedRecords->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $deps = self::loadDependents($selectedRecords, $selectedIds);

        return self::analyzeWithDependents($selectedRecords, $deps);
    }

    /**
     * Analyze using pre-loaded/locked dependents inside a DB transaction.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords  Keyed by PayrollRecord id
     * @param  array<string, mixed>  $deps
     * @return array<string, mixed>
     */
    public static function analyzeWithDependents(Collection $selectedRecords, array $deps): array
    {
        $selectedIds = $selectedRecords->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $selectedIdLookup = array_fill_keys($selectedIds, true);

        $blockers = [];
        $recordBlockers = [];
        $companyImpacts = [];
        $claimedOriginalTreasuryIds = [];

        /** @var Collection<int, PayrollRecord> $counterparts */
        $counterparts = $deps['counterparts'];
        /** @var Collection<int, PayrollPayment> $payments */
        $payments = $deps['payments'];
        /** @var Collection<int, FinancialApprovalRequestItem> $approvalItems */
        $approvalItems = $deps['approval_items'];
        /** @var Collection<int, FinancialApprovalRequest> $approvalRequests */
        $approvalRequests = $deps['approval_requests'];
        /** @var Collection<int, FinancialReceipt> $receipts */
        $receipts = $deps['receipts'];
        /** @var Collection<int, CashHandover> $handovers */
        $handovers = $deps['handovers'];
        /** @var Collection<int, UnifiedSuspenseAmount> $suspenseAmounts */
        $suspenseAmounts = $deps['suspense_amounts'];
        /** @var Collection<int, TreasuryTransaction> $treasuryMap */
        $treasuryMap = $deps['treasury_transactions'];
        /** @var array<int, list<TreasuryTransaction>> $reversalsByOriginalTreasuryId */
        $reversalsByOriginalTreasuryId = $deps['reversals_by_original_treasury_id'];
        /** @var Collection<int, InstallmentPayment> $installmentPayments */
        $installmentPayments = $deps['installment_payments'];
        /** @var array<int, int> $validBranchesById */
        $validBranchesById = $deps['branch_company_map'];
        /** @var Collection<int, Company> $companies */
        $companies = $deps['companies'];
        /** @var array<int, int> $currentBalancesHalalas */
        $currentBalancesHalalas = $deps['company_balances_halalas'];
        /** @var array<int, list<FinancialApprovalRequestItem>> $externalApprovalItemsByPaymentId */
        $externalApprovalItemsByPaymentId = $deps['external_approval_items_by_payment_id'];

        $allRecords = $selectedRecords->union($counterparts);

        $addBlocker = static function (string $code, string $message, ?PayrollRecord $record = null) use (&$blockers, &$recordBlockers): void {
            $entry = [
                'code' => $code,
                'message' => $message,
                'record_id' => $record ? (int) $record->id : null,
                'record_number' => $record ? (string) ($record->record_number ?? '#'.$record->id) : null,
            ];
            $blockers[] = $entry;

            if ($record !== null) {
                $recordBlockers[(int) $record->id][] = $message;
            }
        };

        $ensureCompanyImpact = static function (int $companyId) use (&$companyImpacts, $companies, $currentBalancesHalalas): void {
            if ($companyId <= 0 || isset($companyImpacts[$companyId])) {
                return;
            }

            $company = $companies->get($companyId);
            $currentHalalas = $currentBalancesHalalas[$companyId] ?? 0;

            $companyImpacts[$companyId] = [
                'company_id' => $companyId,
                'company_name' => $company?->trade_name ?: ('#'.$companyId),
                'balance_before_halalas' => $currentHalalas,
                'incoming_halalas' => 0,
                'outgoing_halalas' => 0,
                'net_delta_halalas' => 0,
                'balance_after_halalas' => $currentHalalas,
                'balance_before' => self::fromHalalas($currentHalalas),
                'incoming' => 0.0,
                'outgoing' => 0.0,
                'net_delta' => 0.0,
                'balance_after' => self::fromHalalas($currentHalalas),
            ];
        };

        foreach ($selectedRecords as $record) {
            $ensureCompanyImpact((int) $record->company_id);
        }

        // 1. Check linked installment payments (hard blocker).
        $installmentsByRecordId = $installmentPayments->groupBy('payroll_record_id');
        foreach ($selectedRecords as $record) {
            $linkedInstallments = $installmentsByRecordId->get((int) $record->id, collect());
            if ($linkedInstallments->isNotEmpty()) {
                $addBlocker(
                    'linked_installment_payments',
                    __('finance.payroll_records.permanent_deletion.blockers.linked_installment_payments', [
                        'number' => $record->record_number,
                        'count' => $linkedInstallments->count(),
                    ]),
                    $record,
                );
            }
        }

        // 2. Match execution's header check, including old items and payment-only links.
        $approvalItemsByRecordId = $approvalItems->groupBy('payroll_record_id');
        $pendingRequests = $approvalRequests->filter(
            fn (FinancialApprovalRequest $req): bool => $req->status instanceof FinancialApprovalStatus && $req->status->isPending()
        );
        $recordsWithPendingRequests = [];
        foreach ($approvalItems as $item) {
            if ($pendingRequests->has((int) $item->request_id)) {
                $recordsWithPendingRequests[(int) $item->payroll_record_id] = true;
            }
        }
        foreach ($payments as $payment) {
            if ($pendingRequests->has((int) ($payment->metadata['approval_request_id'] ?? 0))) {
                $recordsWithPendingRequests[(int) $payment->payroll_record_id] = true;
            }
            foreach ($externalApprovalItemsByPaymentId[(int) $payment->id] ?? [] as $item) {
                if ($pendingRequests->has((int) $item->request_id)) {
                    $recordsWithPendingRequests[(int) $payment->payroll_record_id] = true;
                }
            }
        }

        foreach ($allRecords as $record) {
            if (isset($recordsWithPendingRequests[(int) $record->id])) {
                $isCounterpart = ! isset($selectedIdLookup[(int) $record->id]);
                $addBlocker(
                    'active_approval_request',
                    $isCounterpart
                        ? __('finance.payroll_records.permanent_deletion.blockers.counterpart_active_approval', [
                            'number' => $record->record_number,
                        ])
                        : __('finance.payroll_records.permanent_deletion.blockers.active_approval_request', [
                            'number' => $record->record_number,
                        ]),
                    $record,
                );
            }
        }

        // 3. Check legacy deduction link (metadata.linked_payroll_deductions) on selected AND counterparts.
        foreach ($allRecords as $record) {
            if (! empty($record->metadata['linked_payroll_deductions'])) {
                $addBlocker(
                    'legacy_deduction_link',
                    __('finance.payroll_records.permanent_deletion.blockers.legacy_deduction_link', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }
        }

        // 4. Inspect selected records (legacy state, unresolved transfers, payments, approval links, receipts, paid_amount).
        $paymentsByRecordId = $payments->groupBy('payroll_record_id');
        $receiptsByRecordId = $receipts->groupBy('source_id');

        $paymentsToReverse = [];
        $receiptsToCancel = [];
        $receiptsToReverse = [];

        foreach ($selectedRecords as $record) {
            $recordId = (int) $record->id;
            $companyId = (int) $record->company_id;
            $recPayments = $paymentsByRecordId->get($recordId, collect())->sortBy('id')->values();
            $recReceipts = $receiptsByRecordId->get($recordId, collect())->sortBy('id')->values();
            $recItems = $approvalItemsByRecordId->get($recordId, collect())->sortBy('id')->values();
            $meta = is_array($record->metadata) ? $record->metadata : [];

            if ($companyId <= 0 || ! $companies->has($companyId)) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            // 4a. Legacy / unmanaged record guard.
            if (! $record->isManaged()) {
                $hasLegacyImpact = self::toHalalas($record->paid_amount) > 0
                    || ($record->payment_status !== null && $record->payment_status !== PaymentStatus::UNPAID)
                    || $recPayments->isNotEmpty()
                    || $recReceipts->isNotEmpty()
                    || $recItems->isNotEmpty()
                    || ! empty($meta['reversed_at'])
                    || ! empty($meta['salary_deduction_allocations'])
                    || ! empty($meta['linked_collection_deductions'])
                    || ! empty($meta['linked_payroll_deductions'])
                    || ! empty($meta['disbursement_requests'])
                    || ! empty($meta['pending_bank_transfers'])
                    || ! empty($meta['compensation_allocations']);

                if ($hasLegacyImpact) {
                    $addBlocker(
                        'legacy_unsupported_state',
                        __('finance.payroll_records.permanent_deletion.blockers.legacy_unsupported_state', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }

                continue;
            }

            // 4b. Unresolved payroll transfers / disbursement_requests check.
            self::inspectPayrollTransfers($record, $recPayments, $addBlocker);

            // 4c. Inspect PayrollPayments + treasury ledger + approval item links.
            self::inspectRecordPaymentsAndApprovals(
                record: $record,
                recPayments: $recPayments,
                recItems: $recItems,
                approvalRequests: $approvalRequests,
                externalApprovalItemsByPaymentId: $externalApprovalItemsByPaymentId,
                treasuryMap: $treasuryMap,
                reversalsByOriginalTreasuryId: $reversalsByOriginalTreasuryId,
                validBranchesById: $validBranchesById,
                claimedOriginalTreasuryIds: $claimedOriginalTreasuryIds,
                companyImpacts: $companyImpacts,
                ensureCompanyImpact: $ensureCompanyImpact,
                paymentsToReverse: $paymentsToReverse,
                addBlocker: $addBlocker,
            );

            // 4d. Inspect FinancialReceipts (for collection records; or unexpected receipts on payroll records).
            if ($record->isPayroll() && $recReceipts->isNotEmpty()) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            self::inspectRecordReceipts(
                record: $record,
                recReceipts: $recReceipts,
                treasuryMap: $treasuryMap,
                reversalsByOriginalTreasuryId: $reversalsByOriginalTreasuryId,
                validBranchesById: $validBranchesById,
                claimedOriginalTreasuryIds: $claimedOriginalTreasuryIds,
                companyImpacts: $companyImpacts,
                ensureCompanyImpact: $ensureCompanyImpact,
                receiptsToCancel: $receiptsToCancel,
                receiptsToReverse: $receiptsToReverse,
                addBlocker: $addBlocker,
            );

            // 4e. Paid amount consistency check (in halalas).
            self::inspectPaidAmountConsistency($record, $recPayments, $recReceipts, $addBlocker);
        }

        // 5. Inspect deductions two-way across selected + counterpart records, and forecast surviving counterpart changes.
        $deductionPlan = self::inspectDeductions(
            selectedRecords: $selectedRecords,
            counterparts: $counterparts,
            selectedIdLookup: $selectedIdLookup,
            addBlocker: $addBlocker,
        );

        // 6. Inspect handovers & suspense amounts (shared handover, refunded/allocated receipts, ledger matching).
        $handoverPlan = self::inspectHandovers(
            handovers: $handovers,
            suspenseAmounts: $suspenseAmounts,
            selectedIdLookup: $selectedIdLookup,
            selectedRecords: $selectedRecords,
            treasuryMap: $treasuryMap,
            reversalsByOriginalTreasuryId: $reversalsByOriginalTreasuryId,
            validBranchesById: $validBranchesById,
            claimedOriginalTreasuryIds: $claimedOriginalTreasuryIds,
            companyImpacts: $companyImpacts,
            ensureCompanyImpact: $ensureCompanyImpact,
            addBlocker: $addBlocker,
        );

        // 7. Check treasury balance sufficiency per company (no cross-company netting).
        ksort($companyImpacts);
        foreach ($companyImpacts as $companyId => &$impact) {
            $impact['net_delta_halalas'] = $impact['incoming_halalas'] - $impact['outgoing_halalas'];
            $impact['balance_after_halalas'] = $impact['balance_before_halalas'] + $impact['net_delta_halalas'];
            $impact['incoming'] = self::fromHalalas($impact['incoming_halalas']);
            $impact['outgoing'] = self::fromHalalas($impact['outgoing_halalas']);
            $impact['net_delta'] = self::fromHalalas($impact['net_delta_halalas']);
            $impact['balance_after'] = self::fromHalalas($impact['balance_after_halalas']);

            if ($impact['balance_after_halalas'] < 0) {
                $addBlocker(
                    'insufficient_treasury_balance',
                    __('finance.payroll_records.permanent_deletion.blockers.insufficient_treasury_balance', [
                        'company' => $impact['company_name'],
                        'current' => number_format($impact['balance_before'], 2),
                        'incoming' => number_format($impact['incoming'], 2),
                        'outgoing' => number_format($impact['outgoing'], 2),
                        'shortfall' => number_format(self::fromHalalas(abs($impact['balance_after_halalas'])), 2),
                    ]),
                );
            }
        }
        unset($impact);

        // 8. Build summary rows for UI preview.
        $recordSummaries = $selectedRecords->sortBy('id')->map(function (PayrollRecord $record) use ($recordBlockers, $paymentsByRecordId, $receiptsByRecordId, $approvalItemsByRecordId, $companies): array {
            $recId = (int) $record->id;
            $company = $companies->get((int) $record->company_id);

            return [
                'id' => $recId,
                'record_number' => (string) ($record->record_number ?? '#'.$recId),
                'operation_type' => (string) $record->operation_type,
                'company_id' => (int) $record->company_id,
                'company_name' => $company?->trade_name ?: ('#'.$record->company_id),
                'employee_id' => (int) $record->employee_id,
                'employee_name' => $record->employee?->user?->name ?? ('#'.$record->employee_id),
                'payroll_month' => $record->payroll_month?->format('Y-m') ?? '-',
                'net_amount' => round((float) $record->net_amount, 2),
                'paid_amount' => round((float) $record->paid_amount, 2),
                'remaining_amount' => round((float) $record->remaining_amount, 2),
                'payments_count' => $paymentsByRecordId->get($recId, collect())->count(),
                'receipts_count' => $receiptsByRecordId->get($recId, collect())->count(),
                'approval_items_count' => $approvalItemsByRecordId->get($recId, collect())->count(),
                'blockers' => array_values(array_unique($recordBlockers[$recId] ?? [])),
            ];
        })->values()->all();

        $fingerprint = self::buildFingerprint(
            selectedRecords: $selectedRecords,
            deps: $deps,
            companyImpacts: $companyImpacts,
        );

        return [
            'fingerprint' => $fingerprint,
            'has_blockers' => $blockers !== [],
            'blockers' => $blockers,
            'records' => $recordSummaries,
            'surviving_counterparts' => $deductionPlan['surviving_impacts'],
            'counts' => [
                'records' => $selectedRecords->count(),
                'payroll_records' => $selectedRecords->filter(fn (PayrollRecord $r): bool => $r->isPayroll())->count(),
                'collection_records' => $selectedRecords->filter(fn (PayrollRecord $r): bool => $r->isCollection())->count(),
                'payments' => $payments->count(),
                'payments_to_reverse' => count($paymentsToReverse),
                'approval_items' => $approvalItems->whereIn('payroll_record_id', $selectedIds)->count(),
                'receipts' => $receipts->count(),
                'receipts_to_reverse' => count($receiptsToReverse),
                'receipts_to_cancel' => count($receiptsToCancel),
                'handovers' => $handovers->count(),
                'handovers_to_reverse' => count($handoverPlan['to_reverse']),
                'handovers_to_cancel' => count($handoverPlan['to_cancel']),
                'deductions_to_cancel' => count($deductionPlan['to_cancel']),
                'deductions_to_reverse' => count($deductionPlan['to_reverse']),
                'suspense_amounts' => $suspenseAmounts->count(),
            ],
            'company_impacts' => array_values($companyImpacts),
            'company_impacts_by_id' => $companyImpacts,
            'plan' => [
                'payments_to_reverse' => $paymentsToReverse,
                'deductions_to_cancel' => $deductionPlan['to_cancel'],
                'deductions_to_reverse' => $deductionPlan['to_reverse'],
                'handovers_to_cancel' => $handoverPlan['to_cancel'],
                'handovers_to_reverse' => $handoverPlan['to_reverse'],
                'receipts_to_cancel' => $receiptsToCancel,
                'receipts_to_reverse' => $receiptsToReverse,
            ],
            'models' => $deps,
        ];
    }

    /**
     * Batch-load all dependent models (read-only) without N+1 queries.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  list<int>  $selectedIds
     * @return array<string, mixed>
     */
    private static function loadDependents(Collection $selectedRecords, array $selectedIds): array
    {
        $counterpartIds = self::extractCounterpartIds($selectedRecords, $selectedIds);
        $counterparts = $counterpartIds === []
            ? collect()
            : PayrollRecord::query()
                ->with(['company:id,trade_name', 'employee.user:id,name'])
                ->whereIn('id', $counterpartIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $allRecordIds = array_values(array_unique(array_merge($selectedIds, $counterparts->keys()->map(fn ($id): int => (int) $id)->all())));
        sort($allRecordIds);

        $payments = $selectedIds === []
            ? collect()
            : PayrollPayment::query()
                ->whereIn('payroll_record_id', $selectedIds)
                ->orderBy('id')
                ->get();

        $approvalItems = $allRecordIds === []
            ? collect()
            : FinancialApprovalRequestItem::query()
                ->whereIn('payroll_record_id', $allRecordIds)
                ->orderBy('id')
                ->get();

        $paymentIds = $payments->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $externalApprovalItems = $paymentIds === []
            ? collect()
            : FinancialApprovalRequestItem::query()
                ->whereIn('payroll_payment_id', $paymentIds)
                ->orderBy('id')
                ->get();

        $externalApprovalItemsByPaymentId = [];
        foreach ($externalApprovalItems as $extItem) {
            $pid = (int) $extItem->payroll_payment_id;
            $externalApprovalItemsByPaymentId[$pid][] = $extItem;
        }

        $approvalRequestIds = $approvalItems->pluck('request_id')
            ->merge($externalApprovalItems->pluck('request_id'))
            ->merge($payments->map(fn (PayrollPayment $p): int => (int) ($p->metadata['approval_request_id'] ?? 0)))
            ->filter(fn ($id): bool => (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $approvalRequests = $approvalRequestIds === []
            ? collect()
            : FinancialApprovalRequest::query()
                ->whereIn('id', $approvalRequestIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $receipts = $selectedIds === []
            ? collect()
            : FinancialReceipt::query()
                ->where('source_type', FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
                ->whereIn('source_id', $selectedIds)
                ->orderBy('id')
                ->get();

        $handoverIds = $receipts->isEmpty()
            ? []
            : CashHandoverItem::query()
                ->whereIn('financial_receipt_id', $receipts->pluck('id')->all())
                ->pluck('cash_handover_id')
                ->map(fn ($id): int => (int) $id)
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

        $suspenseIds = $handovers
            ->map(fn (CashHandover $h): int => (int) ($h->metadata['suspense_amount_id'] ?? 0))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $suspenseAmounts = $suspenseIds === []
            ? collect()
            : UnifiedSuspenseAmount::query()
                ->whereIn('id', $suspenseIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $installmentPayments = $selectedIds === []
            ? collect()
            : InstallmentPayment::query()
                ->whereIn('payroll_record_id', $selectedIds)
                ->orderBy('id')
                ->get();

        [$referencedTreasuryIds, $originalTreasuryIds] = self::collectReferencedTreasuryIds($payments, $receipts, $handovers);

        $treasuryTransactions = $referencedTreasuryIds === []
            ? collect()
            : TreasuryTransaction::query()
                ->whereIn('id', $referencedTreasuryIds)
                ->orderBy('id')
                ->get()
                ->keyBy('id');

        $reversalsByOriginal = self::loadReversalMovements($originalTreasuryIds, $treasuryTransactions);

        $companyIds = $selectedRecords->pluck('company_id')
            ->merge($counterparts->pluck('company_id'))
            ->merge($payments->pluck('company_id'))
            ->merge($receipts->pluck('company_id'))
            ->merge($handovers->pluck('company_id'))
            ->filter(fn ($id): bool => (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $companies = $companyIds === []
            ? collect()
            : Company::query()->whereIn('id', $companyIds)->orderBy('id')->get()->keyBy('id');

        $companyBalancesHalalas = [];
        foreach ($companyIds as $cid) {
            $companyBalancesHalalas[$cid] = self::toHalalas(FinancialTreasuryService::balance($cid));
        }

        $branchCompanyMap = self::loadBranchCompanyMap($receipts, $approvalItems, $handovers);

        return [
            'counterparts' => $counterparts,
            'payments' => $payments,
            'approval_items' => $approvalItems,
            'approval_requests' => $approvalRequests,
            'external_approval_items_by_payment_id' => $externalApprovalItemsByPaymentId,
            'receipts' => $receipts,
            'handovers' => $handovers,
            'suspense_amounts' => $suspenseAmounts,
            'installment_payments' => $installmentPayments,
            'treasury_transactions' => $treasuryTransactions,
            'reversals_by_original_treasury_id' => $reversalsByOriginal,
            'companies' => $companies,
            'company_balances_halalas' => $companyBalancesHalalas,
            'branch_company_map' => $branchCompanyMap,
        ];
    }

    /**
     * Extract IDs of counterpart PayrollRecords referenced by deduction metadata on selected records.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  list<int>  $selectedIds
     * @return list<int>
     */
    public static function extractCounterpartIds(Collection $selectedRecords, array $selectedIds): array
    {
        $selectedLookup = array_fill_keys($selectedIds, true);
        $counterpartIds = [];

        foreach ($selectedRecords as $record) {
            $meta = is_array($record->metadata) ? $record->metadata : [];

            foreach ((array) ($meta['salary_deduction_allocations'] ?? []) as $entry) {
                if (is_array($entry) && ! empty($entry['payroll_record_id'])) {
                    $pid = (int) $entry['payroll_record_id'];
                    if ($pid > 0 && ! isset($selectedLookup[$pid])) {
                        $counterpartIds[$pid] = true;
                    }
                }
            }

            foreach ((array) ($meta['linked_collection_deductions'] ?? []) as $entry) {
                if (is_array($entry) && ! empty($entry['collection_record_id'])) {
                    $cid = (int) $entry['collection_record_id'];
                    if ($cid > 0 && ! isset($selectedLookup[$cid])) {
                        $counterpartIds[$cid] = true;
                    }
                }
            }
        }

        // A damaged record may have lost its own half of a reservation. Search the
        // opposite direction too, without loading unrelated payroll models.
        $candidates = PayrollRecord::query()
            ->whereNotIn('id', $selectedIds)
            ->where(fn ($query) => $query->whereNotNull('metadata->salary_deduction_allocations')
                ->orWhereNotNull('metadata->linked_collection_deductions'))
            ->select(['id', 'metadata'])
            ->toBase()
            ->cursor();

        foreach ($candidates as $candidate) {
            if (isset($counterpartIds[(int) $candidate->id])) {
                continue;
            }
            $meta = json_decode($candidate->metadata, true, flags: JSON_THROW_ON_ERROR);
            foreach (['salary_deduction_allocations' => 'payroll_record_id', 'linked_collection_deductions' => 'collection_record_id'] as $map => $field) {
                foreach ((array) ($meta[$map] ?? []) as $entry) {
                    if (isset($selectedLookup[(int) ($entry[$field] ?? 0)])
                        && in_array($entry['status'] ?? null, ['reserved', 'confirmed'], true)) {
                        $counterpartIds[(int) $candidate->id] = true;

                        break 2;
                    }
                }
            }
        }

        $ids = array_map('intval', array_keys($counterpartIds));
        sort($ids);

        return $ids;
    }

    /**
     * Collect all referenced treasury transaction IDs (originals + reversals).
     *
     * @param  Collection<int, PayrollPayment>  $payments
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  Collection<int, CashHandover>  $handovers
     * @return array{0: list<int>, 1: list<int>}
     */
    public static function collectReferencedTreasuryIds(Collection $payments, Collection $receipts, Collection $handovers): array
    {
        $all = [];
        $originals = [];

        foreach ($payments as $p) {
            $orig = (int) ($p->treasury_transaction_id ?? 0);
            $rev = (int) ($p->metadata['reversal_treasury_transaction_id'] ?? 0);
            if ($orig > 0) {
                $all[$orig] = true;
                $originals[$orig] = true;
            }
            if ($rev > 0) {
                $all[$rev] = true;
            }
        }

        foreach ($receipts as $r) {
            $orig = (int) ($r->metadata['treasury_transaction_id'] ?? 0);
            $rev = (int) ($r->metadata['reversal_treasury_transaction_id'] ?? 0);
            if ($orig > 0) {
                $all[$orig] = true;
                $originals[$orig] = true;
            }
            if ($rev > 0) {
                $all[$rev] = true;
            }
        }

        foreach ($handovers as $h) {
            $orig = (int) ($h->treasury_transaction_id ?? 0);
            $rev = (int) ($h->metadata['reversal_treasury_transaction_id'] ?? 0);
            if ($orig > 0) {
                $all[$orig] = true;
                $originals[$orig] = true;
            }
            if ($rev > 0) {
                $all[$rev] = true;
            }
        }

        $allIds = array_map('intval', array_keys($all));
        $origIds = array_map('intval', array_keys($originals));
        sort($allIds);
        sort($origIds);

        return [$allIds, $origIds];
    }

    /**
     * Load any reversal TreasuryTransactions referencing our original treasury IDs,
     * catching unrecorded or duplicate reversals on the ledger.
     *
     * @param  list<int>  $originalTreasuryIds
     * @param  Collection<int, TreasuryTransaction>  $treasuryMap
     * @return array<int, list<TreasuryTransaction>>
     */
    public static function loadReversalMovements(array $originalTreasuryIds, Collection &$treasuryMap, bool $lock = false): array
    {
        if ($originalTreasuryIds === []) {
            return [];
        }

        $idVariants = [];
        foreach ($originalTreasuryIds as $id) {
            $idVariants[] = $id;
            $idVariants[] = (string) $id;
        }

        $query = TreasuryTransaction::query()
            ->whereIn('metadata->reversal_of_treasury_transaction_id', $idVariants)
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $found = $query->get();
        $grouped = [];

        foreach ($found as $tx) {
            $treasuryMap->put((int) $tx->id, $tx);
            $origId = (int) ($tx->metadata['reversal_of_treasury_transaction_id'] ?? 0);
            if ($origId > 0) {
                $grouped[$origId][] = $tx;
            }
        }

        return $grouped;
    }

    /**
     * Batch-load branch_id => company_id map for branch integrity checks without N+1.
     *
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  Collection<int, FinancialApprovalRequestItem>  $approvalItems
     * @param  Collection<int, CashHandover>  $handovers
     * @return array<int, int>
     */
    public static function loadBranchCompanyMap(Collection $receipts, Collection $approvalItems, Collection $handovers): array
    {
        $branchIds = [];
        foreach ($receipts as $r) {
            if (is_numeric($r->branch_id) && (int) $r->branch_id > 0) {
                $branchIds[(int) $r->branch_id] = true;
            }
        }
        foreach ($approvalItems as $item) {
            if (is_numeric($item->branch_id) && (int) $item->branch_id > 0) {
                $branchIds[(int) $item->branch_id] = true;
            }
        }
        foreach ($handovers as $h) {
            if (is_numeric($h->branch_id) && (int) $h->branch_id > 0) {
                $branchIds[(int) $h->branch_id] = true;
            }
            foreach ($h->items as $hi) {
                if ($hi->receipt && is_numeric($hi->receipt->branch_id) && (int) $hi->receipt->branch_id > 0) {
                    $branchIds[(int) $hi->receipt->branch_id] = true;
                }
            }
        }

        if ($branchIds === []) {
            return [];
        }

        return Branch::query()
            ->whereIn('id', array_keys($branchIds))
            ->pluck('company_id', 'id')
            ->mapWithKeys(fn ($companyId, $branchId): array => [(int) $branchId => (int) $companyId])
            ->all();
    }

    /**
     * Inspect pending_bank_transfers and disbursement_requests metadata on a payroll record.
     *
     * @param  Collection<int, PayrollPayment>  $recPayments
     */
    private static function inspectPayrollTransfers(PayrollRecord $record, Collection $recPayments, callable $addBlocker): void
    {
        $meta = is_array($record->metadata) ? $record->metadata : [];

        $pendingTransfers = $meta['pending_bank_transfers'] ?? [];
        if (is_array($pendingTransfers) && $pendingTransfers !== []) {
            foreach ($pendingTransfers as $key => $entry) {
                $status = is_array($entry) ? (string) ($entry['status'] ?? 'pending') : 'pending';
                if (! in_array($status, ['cancelled', 'rejected'], true)) {
                    $addBlocker(
                        'unresolved_payroll_transfer',
                        __('finance.payroll_records.permanent_deletion.blockers.unresolved_payroll_transfer', [
                            'number' => $record->record_number,
                            'key' => (string) $key,
                        ]),
                        $record,
                    );

                    return;
                }
            }
        }

        $disbursementRequests = $meta['disbursement_requests'] ?? [];
        if (is_array($disbursementRequests) && $disbursementRequests !== []) {
            $paymentsById = $recPayments->keyBy('id');

            foreach ($disbursementRequests as $key => $entry) {
                if (! is_array($entry)) {
                    $addBlocker(
                        'unresolved_payroll_transfer',
                        __('finance.payroll_records.permanent_deletion.blockers.unresolved_payroll_transfer', [
                            'number' => $record->record_number,
                            'key' => (string) $key,
                        ]),
                        $record,
                    );

                    return;
                }

                $status = (string) ($entry['status'] ?? '');
                if (in_array($status, ['cancelled', 'rejected'], true)) {
                    continue;
                }

                if ($status === 'executed') {
                    $pid = (int) ($entry['payment_id'] ?? 0);
                    /** @var PayrollPayment|null $matchedPayment */
                    $matchedPayment = $pid > 0 ? $paymentsById->get($pid) : null;
                    $entryReqKey = (string) ($entry['request_key'] ?? $key);
                    $paymentReqKey = (string) ($matchedPayment?->metadata['request_key'] ?? '');

                    if (! $matchedPayment || ($paymentReqKey !== '' && $paymentReqKey !== $entryReqKey)) {
                        $addBlocker(
                            'unresolved_payroll_transfer',
                            __('finance.payroll_records.permanent_deletion.blockers.unresolved_payroll_transfer', [
                                'number' => $record->record_number,
                                'key' => (string) $key,
                            ]),
                            $record,
                        );

                        return;
                    }

                    continue;
                }

                $addBlocker(
                    'unresolved_payroll_transfer',
                    __('finance.payroll_records.permanent_deletion.blockers.unresolved_payroll_transfer', [
                        'number' => $record->record_number,
                        'key' => (string) $key,
                    ]),
                    $record,
                );

                return;
            }
        }
    }

    /**
     * Inspect PayrollPayments, their TreasuryTransaction ledger links, and two-way FinancialApprovalRequestItem links.
     *
     * @param  Collection<int, PayrollPayment>  $recPayments
     * @param  Collection<int, FinancialApprovalRequestItem>  $recItems
     * @param  Collection<int, FinancialApprovalRequest>  $approvalRequests
     * @param  array<int, list<FinancialApprovalRequestItem>>  $externalApprovalItemsByPaymentId
     * @param  Collection<int, TreasuryTransaction>  $treasuryMap
     * @param  array<int, list<TreasuryTransaction>>  $reversalsByOriginalTreasuryId
     * @param  array<int, int>  $validBranchesById
     * @param  array<int, string>  $claimedOriginalTreasuryIds
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  list<int>  $paymentsToReverse
     */
    private static function inspectRecordPaymentsAndApprovals(
        PayrollRecord $record,
        Collection $recPayments,
        Collection $recItems,
        Collection $approvalRequests,
        array $externalApprovalItemsByPaymentId,
        Collection $treasuryMap,
        array $reversalsByOriginalTreasuryId,
        array $validBranchesById,
        array &$claimedOriginalTreasuryIds,
        array &$companyImpacts,
        callable $ensureCompanyImpact,
        array &$paymentsToReverse,
        callable $addBlocker,
    ): void {
        $companyId = (int) $record->company_id;
        $paymentsById = $recPayments->keyBy('id');

        // 1. Validate every approval item on this record.
        $executedItemsByPaymentId = [];
        foreach ($recItems as $item) {
            if ((int) $item->company_id !== $companyId
                || (int) $item->employee_id !== (int) $record->employee_id) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            if ($item->branch_id !== null) {
                if (! is_numeric($item->branch_id) || (int) $item->branch_id <= 0
                    || ($validBranchesById[(int) $item->branch_id] ?? null) !== $companyId) {
                    $addBlocker(
                        'invalid_branch_or_company_integrity',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }
            }

            if ($item->status !== FinancialApprovalItemStatus::EXECUTED) {
                if ($item->payroll_payment_id !== null) {
                    $addBlocker(
                        'invalid_approval_payment_link',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_approval_payment_link', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }

                continue;
            }

            // Executed item must match a payment + request header + version + amounts + keys.
            $pid = (int) ($item->payroll_payment_id ?? 0);
            /** @var PayrollPayment|null $payment */
            $payment = $pid > 0 ? $paymentsById->get($pid) : null;
            /** @var FinancialApprovalRequest|null $req */
            $req = $approvalRequests->get((int) $item->request_id);

            $allItemsForPayment = $externalApprovalItemsByPaymentId[$pid] ?? [];
            $executedCountForPayment = 0;
            foreach ($allItemsForPayment as $candidateItem) {
                if ($candidateItem->status === FinancialApprovalItemStatus::EXECUTED) {
                    $executedCountForPayment++;
                }
            }

            if (! $payment
                || ! $req
                || $req->status !== FinancialApprovalStatus::EXECUTED
                || (int) $req->version !== (int) $item->version
                || $executedCountForPayment !== 1
                || (int) $payment->payroll_record_id !== (int) $record->id
                || (int) $payment->company_id !== (int) $item->company_id
                || (int) $payment->employee_id !== (int) $item->employee_id
                || self::toHalalas($payment->amount) !== self::toHalalas($item->requested_amount)
                || (string) $payment->payment_method !== (string) $item->payment_method
                || (string) ($payment->metadata['request_key'] ?? '') !== (string) $item->idempotency_key) {
                $addBlocker(
                    'invalid_approval_payment_link',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_approval_payment_link', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );

                continue;
            }

            $executedItemsByPaymentId[$pid] = $item;
        }

        // 2. Validate every PayrollPayment on this record.
        foreach ($recPayments as $payment) {
            $pid = (int) $payment->id;
            $meta = is_array($payment->metadata) ? $payment->metadata : [];

            if ((int) $payment->company_id !== $companyId
                || (int) $payment->employee_id !== (int) $record->employee_id) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            // If payment indicates it came from an approval request, require exact two-way match.
            $requestKey = (string) ($meta['request_key'] ?? '');
            $claimsApproval = ! empty($meta['approval_request_id'])
                || ! empty($meta['approval_item_id'])
                || str_starts_with($requestKey, 'far:');

            if ($claimsApproval) {
                $matchedItem = $executedItemsByPaymentId[$pid] ?? null;
                if (! $matchedItem
                    || (! empty($meta['approval_item_id']) && (int) $meta['approval_item_id'] !== (int) $matchedItem->id)
                    || (! empty($meta['approval_request_id']) && (int) $meta['approval_request_id'] !== (int) $matchedItem->request_id)
                    || (! empty($meta['approval_version']) && (int) $meta['approval_version'] !== (int) $matchedItem->version)) {
                    $addBlocker(
                        'invalid_approval_payment_link',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_approval_payment_link', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }
            } else {
                // Direct disbursement must not be linked to any external approval item either.
                if (! empty($externalApprovalItemsByPaymentId[$pid])) {
                    $addBlocker(
                        'invalid_approval_payment_link',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_approval_payment_link', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }
            }

            // 3. Reconcile original & reversal TreasuryTransaction ledger rows.
            $paymentHalalas = self::toHalalas($payment->amount);
            $origTxId = (int) ($payment->treasury_transaction_id ?? 0);
            $origTx = $origTxId > 0 ? $treasuryMap->get($origTxId) : null;

            $origValid = $origTx instanceof TreasuryTransaction
                && (int) $origTx->company_id === $companyId
                && $origTx->transaction_type === TreasuryTransactionType::OUTGOING
                && self::toHalalas($origTx->amount) === $paymentHalalas
                && (string) ($origTx->metadata['source'] ?? '') === 'payroll_payment'
                && (int) ($origTx->metadata['payroll_record_id'] ?? 0) === (int) $record->id
                && ($requestKey === '' || (string) ($origTx->metadata['request_key'] ?? '') === $requestKey);

            if (! $origValid) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => $record->record_number,
                        'doc' => (string) ($payment->payment_number ?? '#'.$pid),
                    ]),
                    $record,
                );

                continue;
            }

            if (isset($claimedOriginalTreasuryIds[$origTxId])) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => $record->record_number,
                        'doc' => (string) ($payment->payment_number ?? '#'.$pid),
                    ]),
                    $record,
                );

                continue;
            }
            $claimedOriginalTreasuryIds[$origTxId] = 'payroll_payment:'.$pid;

            $hasReversedAt = ! empty($meta['reversed_at']);
            $revTxId = (int) ($meta['reversal_treasury_transaction_id'] ?? 0);
            $ledgerReversals = $reversalsByOriginalTreasuryId[$origTxId] ?? [];

            if ($hasReversedAt || $revTxId > 0 || $ledgerReversals !== []) {
                // Must be fully and uniquely reversed with exact ledger match.
                $revTx = $revTxId > 0 ? $treasuryMap->get($revTxId) : null;
                $revValid = $hasReversedAt
                    && $revTx instanceof TreasuryTransaction
                    && count($ledgerReversals) === 1
                    && (int) $ledgerReversals[0]->id === $revTxId
                    && (int) $revTx->company_id === $companyId
                    && $revTx->transaction_type === TreasuryTransactionType::INCOMING
                    && self::toHalalas($revTx->amount) === $paymentHalalas
                    && (string) ($revTx->metadata['source'] ?? '') === 'payroll_payment_reversal'
                    && (int) ($revTx->metadata['payroll_payment_id'] ?? 0) === $pid
                    && (int) ($revTx->metadata['payroll_record_id'] ?? 0) === (int) $record->id
                    && (int) ($revTx->metadata['reversal_of_treasury_transaction_id'] ?? 0) === $origTxId;

                if (! $revValid) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => $record->record_number,
                            'doc' => (string) ($payment->payment_number ?? '#'.$pid),
                        ]),
                        $record,
                    );
                }

                continue;
            }

            // Active unreversed payment -> reversing produces INCOMING movement to company treasury.
            $paymentsToReverse[] = $pid;
            $ensureCompanyImpact($companyId);
            $companyImpacts[$companyId]['incoming_halalas'] += $paymentHalalas;
        }
    }

    /**
     * Inspect FinancialReceipts for a selected collection record (branch/company integrity,
     * refunded/allocated guards, and non-cash treasury ledger reconciliation).
     *
     * @param  Collection<int, FinancialReceipt>  $recReceipts
     * @param  Collection<int, TreasuryTransaction>  $treasuryMap
     * @param  array<int, list<TreasuryTransaction>>  $reversalsByOriginalTreasuryId
     * @param  array<int, int>  $validBranchesById
     * @param  array<int, string>  $claimedOriginalTreasuryIds
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  list<int>  $receiptsToCancel
     * @param  list<int>  $receiptsToReverse
     */
    private static function inspectRecordReceipts(
        PayrollRecord $record,
        Collection $recReceipts,
        Collection $treasuryMap,
        array $reversalsByOriginalTreasuryId,
        array $validBranchesById,
        array &$claimedOriginalTreasuryIds,
        array &$companyImpacts,
        callable $ensureCompanyImpact,
        array &$receiptsToCancel,
        array &$receiptsToReverse,
        callable $addBlocker,
    ): void {
        $companyId = (int) $record->company_id;

        foreach ($recReceipts as $receipt) {
            $rid = (int) $receipt->id;
            $meta = is_array($receipt->metadata) ? $receipt->metadata : [];

            if ((int) $receipt->company_id !== $companyId) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            if ($receipt->branch_id !== null) {
                if (! is_numeric($receipt->branch_id) || (int) $receipt->branch_id <= 0
                    || ($validBranchesById[(int) $receipt->branch_id] ?? null) !== $companyId) {
                    $addBlocker(
                        'invalid_branch_or_company_integrity',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                            'number' => $record->record_number,
                        ]),
                        $record,
                    );
                }
            }

            if ($receipt->status === FinancialReceiptStatus::CONFIRMED && $receipt->isAllocatedTreasuryCash()) {
                $addBlocker(
                    'refunded_or_allocated_receipt',
                    __('finance.payroll_records.permanent_deletion.blockers.refunded_or_allocated_receipt', [
                        'number' => $record->record_number,
                        'receipt' => (string) ($receipt->receipt_number ?? '#'.$rid),
                    ]),
                    $record,
                );
            }

            if ($receipt->refundedAmount() > 0) {
                $addBlocker(
                    'refunded_or_allocated_receipt',
                    __('finance.payroll_records.permanent_deletion.blockers.refunded_or_allocated_receipt', [
                        'number' => $record->record_number,
                        'receipt' => (string) ($receipt->receipt_number ?? '#'.$rid),
                    ]),
                    $record,
                );
            }

            $receiptHalalas = self::toHalalas($receipt->amount);
            $origTxId = (int) ($meta['treasury_transaction_id'] ?? 0);
            $revTxId = (int) ($meta['reversal_treasury_transaction_id'] ?? 0);

            if ($receipt->isCash()) {
                // Cash receipts must never carry direct non-cash receipt treasury IDs.
                if ($origTxId > 0 || $revTxId > 0) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => $record->record_number,
                            'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                        ]),
                        $record,
                    );
                }

                if ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION) {
                    $receiptsToCancel[] = $rid;
                } elseif ($receipt->status === FinancialReceiptStatus::CONFIRMED) {
                    $receiptsToReverse[] = $rid;
                }

                continue;
            }

            // Non-cash receipt (bank_transfer / pos / etc.):
            if ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION
                || $receipt->status === FinancialReceiptStatus::CANCELLED) {
                if ($origTxId > 0 || $revTxId > 0) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => $record->record_number,
                            'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                        ]),
                        $record,
                    );
                }

                if ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION) {
                    $receiptsToCancel[] = $rid;
                }

                continue;
            }

            // Confirmed or reversed non-cash receipt must reconcile with original INCOMING treasury tx.
            $origTx = $origTxId > 0 ? $treasuryMap->get($origTxId) : null;
            $origValid = $origTx instanceof TreasuryTransaction
                && (int) $origTx->company_id === $companyId
                && $origTx->transaction_type === TreasuryTransactionType::INCOMING
                && self::toHalalas($origTx->amount) === $receiptHalalas
                && (string) ($origTx->metadata['source'] ?? '') === 'financial_receipt'
                && (int) ($origTx->metadata['financial_receipt_id'] ?? 0) === $rid
                && (! isset($origTx->metadata['source_type']) || (string) $origTx->metadata['source_type'] === FinancialReceipt::SOURCE_PAYROLL_COLLECTION)
                && (! isset($origTx->metadata['source_id']) || (int) $origTx->metadata['source_id'] === (int) $record->id);

            if (! $origValid || isset($claimedOriginalTreasuryIds[$origTxId])) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => $record->record_number,
                        'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                    ]),
                    $record,
                );

                continue;
            }

            $claimedOriginalTreasuryIds[$origTxId] = 'financial_receipt:'.$rid;
            $ledgerReversals = $reversalsByOriginalTreasuryId[$origTxId] ?? [];

            if ($receipt->status === FinancialReceiptStatus::REVERSED) {
                $revTx = $revTxId > 0 ? $treasuryMap->get($revTxId) : null;
                $revValid = $revTx instanceof TreasuryTransaction
                    && count($ledgerReversals) === 1
                    && (int) $ledgerReversals[0]->id === $revTxId
                    && (int) $revTx->company_id === $companyId
                    && $revTx->transaction_type === TreasuryTransactionType::OUTGOING
                    && self::toHalalas($revTx->amount) === $receiptHalalas
                    && (string) ($revTx->metadata['source'] ?? '') === 'financial_receipt_reversal'
                    && (int) ($revTx->metadata['financial_receipt_id'] ?? 0) === $rid
                    && (int) ($revTx->metadata['reversal_of_treasury_transaction_id'] ?? 0) === $origTxId;

                if (! $revValid) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => $record->record_number,
                            'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                        ]),
                        $record,
                    );
                }

                continue;
            }

            // Confirmed non-cash receipt must have NO prior reversal on the ledger.
            if ($revTxId > 0 || $ledgerReversals !== []) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => $record->record_number,
                        'doc' => (string) ($receipt->receipt_number ?? '#'.$rid),
                    ]),
                    $record,
                );

                continue;
            }

            $receiptsToReverse[] = $rid;
            $ensureCompanyImpact($companyId);
            $companyImpacts[$companyId]['outgoing_halalas'] += $receiptHalalas;
        }
    }

    /**
     * Reconcile stored paid_amount with active non-reversed payments (for payroll)
     * or net confirmed receipts + confirmed deductions (for collection) in halalas.
     *
     * @param  Collection<int, PayrollPayment>  $recPayments
     * @param  Collection<int, FinancialReceipt>  $recReceipts
     */
    private static function inspectPaidAmountConsistency(
        PayrollRecord $record,
        Collection $recPayments,
        Collection $recReceipts,
        callable $addBlocker,
    ): void {
        $storedPaidHalalas = self::toHalalas($record->paid_amount);

        if ($record->isPayroll()) {
            $activePaidHalalas = 0;
            foreach ($recPayments as $payment) {
                if (empty($payment->metadata['reversed_at'])) {
                    $activePaidHalalas += self::toHalalas($payment->amount);
                }
            }

            if ($storedPaidHalalas !== $activePaidHalalas) {
                $addBlocker(
                    'paid_amount_mismatch',
                    __('finance.payroll_records.permanent_deletion.blockers.paid_amount_mismatch', [
                        'number' => $record->record_number,
                        'stored' => number_format(self::fromHalalas($storedPaidHalalas), 2),
                        'expected' => number_format(self::fromHalalas($activePaidHalalas), 2),
                    ]),
                    $record,
                );
            }

            return;
        }

        // Collection: match PayrollRecordFinancialService::collectionSummary() formula.
        $dueHalalas = max(0, self::toHalalas($record->net_amount));
        $confirmedReceiptsHalalas = 0;
        $refundedHalalas = 0;

        foreach ($recReceipts as $receipt) {
            if ($receipt->status === FinancialReceiptStatus::CONFIRMED) {
                $confirmedReceiptsHalalas += self::toHalalas($receipt->amount);
                $refundedHalalas += self::toHalalas($receipt->refundedAmount());
            }
        }

        $netReceiptHalalas = max(0, $confirmedReceiptsHalalas - $refundedHalalas);
        $confirmedDeductionHalalas = 0;
        foreach ((array) ($record->metadata['salary_deduction_allocations'] ?? []) as $alloc) {
            if (is_array($alloc) && ($alloc['status'] ?? '') === 'confirmed') {
                $confirmedDeductionHalalas += self::toHalalas($alloc['amount'] ?? 0);
            }
        }

        $expectedSettledHalalas = min($dueHalalas, $netReceiptHalalas + $confirmedDeductionHalalas);

        if ($storedPaidHalalas !== $expectedSettledHalalas) {
            $addBlocker(
                'paid_amount_mismatch',
                __('finance.payroll_records.permanent_deletion.blockers.paid_amount_mismatch', [
                    'number' => $record->record_number,
                    'stored' => number_format(self::fromHalalas($storedPaidHalalas), 2),
                    'expected' => number_format(self::fromHalalas($expectedSettledHalalas), 2),
                ]),
                $record,
            );
        }
    }

    /**
     * Validate two-way salary_deduction_allocations <-> linked_collection_deductions links,
     * deduplicate pairs when both sides are selected, and forecast surviving counterpart changes.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, PayrollRecord>  $counterparts
     * @param  array<int, true>  $selectedIdLookup
     * @return array{to_cancel: list<array<string, mixed>>, to_reverse: list<array<string, mixed>>, surviving_impacts: list<array<string, mixed>>}
     */
    private static function inspectDeductions(
        Collection $selectedRecords,
        Collection $counterparts,
        array $selectedIdLookup,
        callable $addBlocker,
    ): array {
        $allRecords = $selectedRecords->union($counterparts);
        $seenPairs = [];
        $toCancel = [];
        $toReverse = [];
        $counterpartConfirmedDeltas = [];
        $counterpartReservedDeltas = [];

        // Inspect incoming active links even if the selected record has no entry.
        // Never schedule a deduction between two surviving records.
        foreach ($allRecords as $record) {
            $selected = isset($selectedIdLookup[(int) $record->id]);
            $meta = is_array($record->metadata) ? $record->metadata : [];

            if ($record->isCollection()) {
                $allocations = $meta['salary_deduction_allocations'] ?? [];
                if (! is_array($allocations)) {
                    continue;
                }

                foreach ($allocations as $reqKey => $alloc) {
                    if (! $selected && (! isset($selectedIdLookup[(int) ($alloc['payroll_record_id'] ?? 0)])
                        || ! in_array($alloc['status'] ?? null, ['reserved', 'confirmed'], true))) {
                        continue;
                    }
                    $keyStr = (string) $reqKey;
                    if (! is_array($alloc)) {
                        $addBlocker(
                            'invalid_deduction_link',
                            __('finance.payroll_records.permanent_deletion.blockers.invalid_deduction_link', [
                                'number' => $record->record_number,
                                'key' => $keyStr,
                            ]),
                            $record,
                        );

                        continue;
                    }

                    $status = (string) ($alloc['status'] ?? '');
                    $payrollId = (int) ($alloc['payroll_record_id'] ?? 0);
                    $pairKey = $record->id.':'.$payrollId.':'.$keyStr;
                    if (isset($seenPairs[$pairKey])) {
                        continue;
                    }
                    $seenPairs[$pairKey] = true;

                    /** @var PayrollRecord|null $payroll */
                    $payroll = $payrollId > 0 ? $allRecords->get($payrollId) : null;
                    $linked = $payroll ? ($payroll->metadata['linked_collection_deductions'][$keyStr] ?? null) : null;

                    if (in_array($status, ['reversed', 'cancelled'], true)
                        && ! in_array($linked['status'] ?? null, ['reserved', 'confirmed'], true)) {
                        continue;
                    }

                    if (! self::isValidDeductionPair($record, $payroll, $keyStr, $alloc, $linked)) {
                        $addBlocker(
                            'invalid_deduction_link',
                            __('finance.payroll_records.permanent_deletion.blockers.invalid_deduction_link', [
                                'number' => $record->record_number,
                                'key' => $keyStr,
                            ]),
                            $record,
                        );

                        continue;
                    }

                    $amountHalalas = self::toHalalas($alloc['amount'] ?? 0);
                    $actionEntry = [
                        'collection_record_id' => (int) $record->id,
                        'payroll_record_id' => (int) $payroll->id,
                        'request_key' => $keyStr,
                        'allocation_id' => (string) $alloc['id'],
                        'amount' => self::fromHalalas($amountHalalas),
                        'amount_halalas' => $amountHalalas,
                        'status' => $status,
                        'both_selected' => isset($selectedIdLookup[(int) $payroll->id]),
                    ];

                    if ($status === 'reserved') {
                        $toCancel[] = $actionEntry;
                        if (! isset($selectedIdLookup[(int) $payroll->id])) {
                            $counterpartReservedDeltas[(int) $payroll->id] = ($counterpartReservedDeltas[(int) $payroll->id] ?? 0) + $amountHalalas;
                        }
                    } elseif ($status === 'confirmed') {
                        $toReverse[] = $actionEntry;
                        if (! isset($selectedIdLookup[(int) $payroll->id])) {
                            $counterpartConfirmedDeltas[(int) $payroll->id] = ($counterpartConfirmedDeltas[(int) $payroll->id] ?? 0) + $amountHalalas;
                        }
                    }
                }
            } else {
                $linkedMap = $meta['linked_collection_deductions'] ?? [];
                if (! is_array($linkedMap)) {
                    continue;
                }

                foreach ($linkedMap as $reqKey => $linked) {
                    if (! $selected && (! isset($selectedIdLookup[(int) ($linked['collection_record_id'] ?? 0)])
                        || ! in_array($linked['status'] ?? null, ['reserved', 'confirmed'], true))) {
                        continue;
                    }
                    $keyStr = (string) $reqKey;
                    if (! is_array($linked)) {
                        $addBlocker(
                            'invalid_deduction_link',
                            __('finance.payroll_records.permanent_deletion.blockers.invalid_deduction_link', [
                                'number' => $record->record_number,
                                'key' => $keyStr,
                            ]),
                            $record,
                        );

                        continue;
                    }

                    $status = (string) ($linked['status'] ?? '');
                    $collectionId = (int) ($linked['collection_record_id'] ?? 0);
                    $pairKey = $collectionId.':'.$record->id.':'.$keyStr;
                    if (isset($seenPairs[$pairKey])) {
                        continue;
                    }
                    $seenPairs[$pairKey] = true;

                    /** @var PayrollRecord|null $collection */
                    $collection = $collectionId > 0 ? $allRecords->get($collectionId) : null;
                    $alloc = $collection ? ($collection->metadata['salary_deduction_allocations'][$keyStr] ?? null) : null;

                    if (in_array($status, ['reversed', 'cancelled'], true)
                        && ! in_array($alloc['status'] ?? null, ['reserved', 'confirmed'], true)) {
                        continue;
                    }

                    if (! self::isValidDeductionPair($collection, $record, $keyStr, $alloc, $linked)) {
                        $addBlocker(
                            'invalid_deduction_link',
                            __('finance.payroll_records.permanent_deletion.blockers.invalid_deduction_link', [
                                'number' => $record->record_number,
                                'key' => $keyStr,
                            ]),
                            $record,
                        );

                        continue;
                    }

                    $amountHalalas = self::toHalalas($alloc['amount'] ?? 0);
                    $actionEntry = [
                        'collection_record_id' => (int) $collection->id,
                        'payroll_record_id' => (int) $record->id,
                        'request_key' => $keyStr,
                        'allocation_id' => (string) $alloc['id'],
                        'amount' => self::fromHalalas($amountHalalas),
                        'amount_halalas' => $amountHalalas,
                        'status' => $status,
                        'both_selected' => isset($selectedIdLookup[(int) $collection->id]),
                    ];

                    if ($status === 'reserved') {
                        $toCancel[] = $actionEntry;
                        if (! isset($selectedIdLookup[(int) $collection->id])) {
                            $counterpartReservedDeltas[(int) $collection->id] = ($counterpartReservedDeltas[(int) $collection->id] ?? 0) + $amountHalalas;
                        }
                    } elseif ($status === 'confirmed') {
                        $toReverse[] = $actionEntry;
                        if (! isset($selectedIdLookup[(int) $collection->id])) {
                            $counterpartConfirmedDeltas[(int) $collection->id] = ($counterpartConfirmedDeltas[(int) $collection->id] ?? 0) + $amountHalalas;
                        }
                    }
                }
            }
        }

        // Sort deterministically by collection_id, payroll_id, request_key.
        $sorter = static fn (array $a, array $b): int => [$a['collection_record_id'], $a['payroll_record_id'], $a['request_key']]
            <=> [$b['collection_record_id'], $b['payroll_record_id'], $b['request_key']];
        usort($toCancel, $sorter);
        usort($toReverse, $sorter);

        // Forecast remaining/effective net impact on surviving counterpart records.
        $survivingImpacts = [];
        $impactedIds = array_values(array_unique(array_merge(
            array_keys($counterpartConfirmedDeltas),
            array_keys($counterpartReservedDeltas),
        )));
        sort($impactedIds);

        foreach ($impactedIds as $cpId) {
            /** @var PayrollRecord|null $cp */
            $cp = $counterparts->get($cpId);
            if (! $cp) {
                continue;
            }

            $confirmedDeltaHalalas = $counterpartConfirmedDeltas[$cpId] ?? 0;
            $reservedDeltaHalalas = $counterpartReservedDeltas[$cpId] ?? 0;

            if ($cp->isPayroll()) {
                $summary = PayrollRecordFinancialService::payrollSummary($cp);
                $beforeRemaining = self::toHalalas($summary['remaining']);
                $beforeEffectiveNet = self::toHalalas($summary['effective_net']);
                $afterDeductions = self::toHalalas($summary['deduction_confirmed']) - $confirmedDeltaHalalas;
                $afterEffectiveNet = max(0, self::toHalalas($summary['gross_net']) - $afterDeductions);
                $afterRemaining = max(0, $afterEffectiveNet - self::toHalalas($summary['paid']));
            } else {
                $summary = PayrollRecordFinancialService::collectionSummary($cp);
                $beforeRemaining = self::toHalalas($summary['remaining']);
                $beforeEffectiveNet = self::toHalalas($summary['due']);
                $afterEffectiveNet = $beforeEffectiveNet;
                $afterSettled = self::toHalalas($summary['receipt_received'])
                    + self::toHalalas($summary['deduction_settled']) - $confirmedDeltaHalalas;
                $afterRemaining = max(0, $beforeEffectiveNet - $afterSettled);
            }

            $survivingImpacts[] = [
                'id' => (int) $cp->id,
                'record_number' => (string) ($cp->record_number ?? '#'.$cp->id),
                'operation_type' => (string) $cp->operation_type,
                'employee_name' => $cp->employee?->user?->name ?? ('#'.$cp->employee_id),
                'effective_net_before' => self::fromHalalas($beforeEffectiveNet),
                'effective_net_after' => self::fromHalalas($afterEffectiveNet),
                'remaining_before' => self::fromHalalas($beforeRemaining),
                'remaining_after' => self::fromHalalas($afterRemaining),
                'confirmed_reversed' => self::fromHalalas($confirmedDeltaHalalas),
                'reserved_cancelled' => self::fromHalalas($reservedDeltaHalalas),
            ];
        }

        return [
            'to_cancel' => $toCancel,
            'to_reverse' => $toReverse,
            'surviving_impacts' => $survivingImpacts,
        ];
    }

    private static function isValidDeductionPair(
        ?PayrollRecord $collection,
        ?PayrollRecord $payroll,
        string $requestKey,
        mixed $alloc,
        mixed $linked,
    ): bool {
        if (! $collection || ! $payroll || ! $collection->isCollection() || ! $payroll->isPayroll()) {
            return false;
        }

        if ((int) $collection->company_id !== (int) $payroll->company_id
            || (int) $collection->employee_id !== (int) $payroll->employee_id) {
            return false;
        }

        if (! is_array($alloc) || ! is_array($linked)) {
            return false;
        }

        $allocStatus = (string) ($alloc['status'] ?? '');
        $linkedStatus = (string) ($linked['status'] ?? '');
        if (! in_array($allocStatus, ['reserved', 'confirmed'], true) || $allocStatus !== $linkedStatus) {
            return false;
        }

        $allocId = (string) ($alloc['id'] ?? '');
        $linkedId = (string) ($linked['id'] ?? '');
        $allocHalalas = self::toHalalas($alloc['amount'] ?? 0);
        $linkedHalalas = self::toHalalas($linked['amount'] ?? 0);

        return $allocId !== ''
            && $allocId === $linkedId
            && (string) ($alloc['request_key'] ?? $requestKey) === $requestKey
            && (string) ($linked['request_key'] ?? $requestKey) === $requestKey
            && (int) ($alloc['collection_record_id'] ?? 0) === (int) $collection->id
            && (int) ($alloc['payroll_record_id'] ?? 0) === (int) $payroll->id
            && (int) ($linked['collection_record_id'] ?? 0) === (int) $collection->id
            && $allocHalalas > 0
            && $allocHalalas === $linkedHalalas;
    }

    /**
     * Inspect CashHandovers and linked UnifiedSuspenseAmounts (each handover counted once).
     *
     * @param  Collection<int, CashHandover>  $handovers
     * @param  Collection<int, UnifiedSuspenseAmount>  $suspenseAmounts
     * @param  array<int, true>  $selectedIdLookup
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, TreasuryTransaction>  $treasuryMap
     * @param  array<int, list<TreasuryTransaction>>  $reversalsByOriginalTreasuryId
     * @param  array<int, int>  $validBranchesById
     * @param  array<int, string>  $claimedOriginalTreasuryIds
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @return array{to_cancel: list<int>, to_reverse: list<int>}
     */
    private static function inspectHandovers(
        Collection $handovers,
        Collection $suspenseAmounts,
        array $selectedIdLookup,
        Collection $selectedRecords,
        Collection $treasuryMap,
        array $reversalsByOriginalTreasuryId,
        array $validBranchesById,
        array &$claimedOriginalTreasuryIds,
        array &$companyImpacts,
        callable $ensureCompanyImpact,
        callable $addBlocker,
    ): array {
        $toCancel = [];
        $toReverse = [];

        foreach ($handovers->sortBy('id') as $handover) {
            $hid = (int) $handover->id;
            $companyId = (int) $handover->company_id;
            $meta = is_array($handover->metadata) ? $handover->metadata : [];

            $isActiveStatus = in_array($handover->status, [
                FinancialHandoverStatus::SUBMITTED,
                FinancialHandoverStatus::CONFIRMED,
            ], true);

            // Check if handover is shared with any receipt outside the selected batch.
            $isShared = false;
            $itemsConfirmedSumHalalas = 0;

            foreach ($handover->items as $item) {
                $receipt = $item->receipt;
                if ((int) $item->company_id !== $companyId || ($receipt && (int) $receipt->company_id !== $companyId)) {
                    $addBlocker(
                        'invalid_branch_or_company_integrity',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                            'number' => $handover->handover_number,
                        ]),
                    );
                }
                if (! $receipt
                    || (string) $receipt->source_type !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION
                    || ! isset($selectedIdLookup[(int) $receipt->source_id])) {
                    $isShared = true;
                } else {
                    $srcRecord = $selectedRecords->get((int) $receipt->source_id);
                    if ($srcRecord && (int) $srcRecord->company_id !== $companyId) {
                        $addBlocker(
                            'invalid_branch_or_company_integrity',
                            __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                                'number' => $srcRecord->record_number,
                            ]),
                            $srcRecord,
                        );
                    }
                }

                if ($isActiveStatus && $receipt && $receipt->refundedAmount() > 0 && (float) $item->confirmed_amount > 0) {
                    $addBlocker(
                        'refunded_or_allocated_receipt',
                        __('finance.payroll_records.permanent_deletion.blockers.refunded_or_allocated_receipt', [
                            'number' => $handover->handover_number,
                            'receipt' => (string) ($receipt->receipt_number ?? '#'.$receipt->id),
                        ]),
                    );
                }

                $itemsConfirmedSumHalalas += self::toHalalas($item->confirmed_amount);
            }

            if ($handover->branch_id !== null) {
                if (! is_numeric($handover->branch_id) || (int) $handover->branch_id <= 0
                    || ($validBranchesById[(int) $handover->branch_id] ?? null) !== $companyId) {
                    $addBlocker(
                        'invalid_branch_or_company_integrity',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                            'number' => (string) ($handover->handover_number ?? '#'.$hid),
                        ]),
                    );
                }
            }

            if ($isActiveStatus && $isShared) {
                $addBlocker(
                    'shared_handover',
                    __('finance.payroll_records.permanent_deletion.blockers.shared_handover', [
                        'handover' => (string) ($handover->handover_number ?? '#'.$hid),
                    ]),
                );

                continue;
            }

            if ($handover->status === FinancialHandoverStatus::SUBMITTED) {
                $toCancel[] = $hid;

                continue;
            }

            if ($handover->status === FinancialHandoverStatus::CANCELLED
                || $handover->status === FinancialHandoverStatus::REJECTED) {
                continue;
            }

            // Confirmed or Reversed handover: reconcile items sum, suspense amount, and treasury ledger.
            $confirmedTotalHalalas = self::toHalalas($handover->total_confirmed_amount);
            $extraHalalas = self::toHalalas($meta['extra_amount'] ?? 0);
            $expectedTreasuryHalalas = $confirmedTotalHalalas + $extraHalalas;

            if ($confirmedTotalHalalas !== $itemsConfirmedSumHalalas || $expectedTreasuryHalalas <= 0) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => (string) ($handover->handover_number ?? '#'.$hid),
                        'doc' => (string) ($handover->handover_number ?? '#'.$hid),
                    ]),
                );

                continue;
            }

            // Suspense consistency & allocation check.
            $suspenseId = (int) ($meta['suspense_amount_id'] ?? 0);
            if ($extraHalalas > 0 || $suspenseId > 0) {
                /** @var UnifiedSuspenseAmount|null $suspense */
                $suspense = $suspenseId > 0 ? $suspenseAmounts->get($suspenseId) : null;
                if (! $suspense
                    || (int) $suspense->company_id !== $companyId
                    || self::toHalalas($suspense->amount) !== $extraHalalas
                    || ($handover->status === FinancialHandoverStatus::REVERSED && $suspense->status !== 'cancelled')) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => (string) ($handover->handover_number ?? '#'.$hid),
                            'doc' => (string) ($handover->handover_number ?? '#'.$hid),
                        ]),
                    );

                    continue;
                }

                if ($handover->status === FinancialHandoverStatus::CONFIRMED && $suspense->status === 'allocated') {
                    $addBlocker(
                        'allocated_suspense_amount',
                        __('finance.payroll_records.permanent_deletion.blockers.allocated_suspense_amount', [
                            'handover' => (string) ($handover->handover_number ?? '#'.$hid),
                            'suspense' => (string) ($suspense->suspense_number ?? '#'.$suspenseId),
                        ]),
                    );

                    continue;
                }
            }

            // Original INCOMING treasury movement validation.
            $origTxId = (int) ($handover->treasury_transaction_id ?? 0);
            $origTx = $origTxId > 0 ? $treasuryMap->get($origTxId) : null;
            $origValid = $origTx instanceof TreasuryTransaction
                && (int) $origTx->company_id === $companyId
                && $origTx->transaction_type === TreasuryTransactionType::INCOMING
                && self::toHalalas($origTx->amount) === $expectedTreasuryHalalas
                && (string) ($origTx->metadata['source'] ?? '') === 'cash_handover'
                && (int) ($origTx->metadata['cash_handover_id'] ?? 0) === $hid;

            if (! $origValid || isset($claimedOriginalTreasuryIds[$origTxId])) {
                $addBlocker(
                    'invalid_treasury_transaction',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                        'number' => (string) ($handover->handover_number ?? '#'.$hid),
                        'doc' => (string) ($handover->handover_number ?? '#'.$hid),
                    ]),
                );

                continue;
            }

            $claimedOriginalTreasuryIds[$origTxId] = 'cash_handover:'.$hid;
            $revTxId = (int) ($meta['reversal_treasury_transaction_id'] ?? 0);
            $ledgerReversals = $reversalsByOriginalTreasuryId[$origTxId] ?? [];

            if ($handover->status === FinancialHandoverStatus::REVERSED || ! empty($meta['reversed_at']) || $revTxId > 0 || $ledgerReversals !== []) {
                $revTx = $revTxId > 0 ? $treasuryMap->get($revTxId) : null;
                $revValid = $handover->status === FinancialHandoverStatus::REVERSED
                    && ! empty($meta['reversed_at'])
                    && $revTx instanceof TreasuryTransaction
                    && count($ledgerReversals) === 1
                    && (int) $ledgerReversals[0]->id === $revTxId
                    && (int) $revTx->company_id === $companyId
                    && $revTx->transaction_type === TreasuryTransactionType::OUTGOING
                    && self::toHalalas($revTx->amount) === $expectedTreasuryHalalas
                    && (string) ($revTx->metadata['source'] ?? '') === 'cash_handover_reversal'
                    && (int) ($revTx->metadata['cash_handover_id'] ?? 0) === $hid
                    && (int) ($revTx->metadata['reversal_of_treasury_transaction_id'] ?? 0) === $origTxId;

                if (! $revValid) {
                    $addBlocker(
                        'invalid_treasury_transaction',
                        __('finance.payroll_records.permanent_deletion.blockers.invalid_treasury_transaction', [
                            'number' => (string) ($handover->handover_number ?? '#'.$hid),
                            'doc' => (string) ($handover->handover_number ?? '#'.$hid),
                        ]),
                    );
                }

                continue;
            }

            // Active confirmed handover -> reversing creates OUTGOING movement of total_confirmed_amount + extra_amount once.
            $toReverse[] = $hid;
            $ensureCompanyImpact($companyId);
            $companyImpacts[$companyId]['outgoing_halalas'] += $expectedTreasuryHalalas;
        }

        return [
            'to_cancel' => $toCancel,
            'to_reverse' => $toReverse,
        ];
    }

    /**
     * Build a deterministic SHA-256 fingerprint covering every selected record,
     * counterpart record, payment, approval request/item, receipt, handover/item,
     * suspense row, installment link, ledger movement, and displayed company balance.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  array<string, mixed>  $deps
     * @param  array<int, array<string, mixed>>  $companyImpacts
     */
    public static function buildFingerprint(Collection $selectedRecords, array $deps, array $companyImpacts): string
    {
        $mapRecord = static fn (PayrollRecord $r): array => [
            'id' => (int) $r->id,
            'record_number' => (string) ($r->record_number ?? ''),
            'operation_type' => (string) $r->operation_type,
            'company_id' => (int) $r->company_id,
            'employee_id' => (int) $r->employee_id,
            'payroll_month' => $r->payroll_month?->toDateString(),
            'basic_salary_halalas' => self::toHalalas($r->basic_salary),
            'additional_halalas' => self::toHalalas($r->additional_amount),
            'deduction_halalas' => self::toHalalas($r->deduction_amount),
            'notes' => $r->notes,
            'net_halalas' => self::toHalalas($r->net_amount),
            'paid_halalas' => self::toHalalas($r->paid_amount),
            'remaining_halalas' => self::toHalalas($r->remaining_amount),
            'payment_status' => $r->payment_status?->value,
            'metadata' => self::canonicalize($r->metadata ?? []),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];

        $mapApprovalItem = static fn (FinancialApprovalRequestItem $item): array => [
            'id' => (int) $item->id,
            'request_id' => (int) $item->request_id,
            'version' => (int) $item->version,
            'payroll_record_id' => $item->payroll_record_id ? (int) $item->payroll_record_id : null,
            'company_id' => (int) $item->company_id,
            'employee_id' => (int) $item->employee_id,
            'branch_id' => $item->branch_id !== null ? (int) $item->branch_id : null,
            'status' => $item->status?->value,
            'requested_halalas' => self::toHalalas($item->requested_amount),
            'payment_method' => (string) $item->payment_method,
            'idempotency_key' => (string) $item->idempotency_key,
            'payroll_payment_id' => $item->payroll_payment_id ? (int) $item->payroll_payment_id : null,
            'proof_path' => $item->proof_path,
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];

        $payload = [
            'selected_ids' => $selectedRecords->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all(),
            'counterpart_ids' => $deps['counterparts']->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all(),
            'selected_records' => $selectedRecords->sortBy('id')->map($mapRecord)->values()->all(),
            'counterpart_records' => $deps['counterparts']->sortBy('id')->map($mapRecord)->values()->all(),
            'payments' => $deps['payments']->sortBy('id')->map(fn (PayrollPayment $p): array => [
                'id' => (int) $p->id,
                'payment_number' => (string) ($p->payment_number ?? ''),
                'payroll_record_id' => (int) $p->payroll_record_id,
                'company_id' => (int) $p->company_id,
                'employee_id' => (int) $p->employee_id,
                'payment_method' => (string) $p->payment_method,
                'amount_halalas' => self::toHalalas($p->amount),
                'treasury_transaction_id' => $p->treasury_transaction_id ? (int) $p->treasury_transaction_id : null,
                'metadata' => self::canonicalize($p->metadata ?? []),
                'updated_at' => $p->updated_at?->toIso8601String(),
            ])->values()->all(),
            'approval_requests' => $deps['approval_requests']->sortBy('id')->map(fn (FinancialApprovalRequest $req): array => [
                'id' => (int) $req->id,
                'request_number' => (string) ($req->request_number ?? ''),
                'status' => $req->status?->value,
                'version' => (int) $req->version,
                'updated_at' => $req->updated_at?->toIso8601String(),
            ])->values()->all(),
            'approval_items' => $deps['approval_items']->sortBy('id')->map($mapApprovalItem)->values()->all(),
            'external_approval_items' => collect($deps['external_approval_items_by_payment_id'])
                ->collapse()->sortBy('id')->map($mapApprovalItem)->values()->all(),
            'receipts' => $deps['receipts']->sortBy('id')->map(fn (FinancialReceipt $r): array => [
                'id' => (int) $r->id,
                'receipt_number' => (string) ($r->receipt_number ?? ''),
                'source_id' => (int) $r->source_id,
                'company_id' => (int) $r->company_id,
                'branch_id' => $r->branch_id !== null ? (int) $r->branch_id : null,
                'status' => $r->status?->value,
                'payment_method' => $r->payment_method?->value,
                'amount_halalas' => self::toHalalas($r->amount),
                'refunded_halalas' => self::toHalalas($r->refundedAmount()),
                'proof_path' => $r->proof_path,
                'metadata' => self::canonicalize($r->metadata ?? []),
                'updated_at' => $r->updated_at?->toIso8601String(),
            ])->values()->all(),
            'handovers' => $deps['handovers']->sortBy('id')->map(fn (CashHandover $h): array => [
                'id' => (int) $h->id,
                'handover_number' => (string) ($h->handover_number ?? ''),
                'company_id' => (int) $h->company_id,
                'branch_id' => $h->branch_id !== null ? (int) $h->branch_id : null,
                'status' => $h->status?->value,
                'requested_halalas' => self::toHalalas($h->total_requested_amount),
                'confirmed_halalas' => self::toHalalas($h->total_confirmed_amount),
                'treasury_transaction_id' => $h->treasury_transaction_id ? (int) $h->treasury_transaction_id : null,
                'metadata' => self::canonicalize($h->metadata ?? []),
                'updated_at' => $h->updated_at?->toIso8601String(),
                'items' => $h->items->sortBy('id')->map(fn (CashHandoverItem $hi): array => [
                    'id' => (int) $hi->id,
                    'company_id' => (int) $hi->company_id,
                    'financial_receipt_id' => (int) $hi->financial_receipt_id,
                    'requested_halalas' => self::toHalalas($hi->requested_amount),
                    'confirmed_halalas' => self::toHalalas($hi->confirmed_amount),
                    'confirmed_at' => $hi->getRawOriginal('confirmed_at'),
                    'metadata' => self::canonicalize($hi->metadata ?? []),
                    'updated_at' => $hi->updated_at?->toIso8601String(),
                ])->values()->all(),
            ])->values()->all(),
            'suspense_amounts' => $deps['suspense_amounts']->sortBy('id')->map(fn (UnifiedSuspenseAmount $s): array => [
                'id' => (int) $s->id,
                'company_id' => (int) $s->company_id,
                'amount_halalas' => self::toHalalas($s->amount),
                'status' => (string) $s->status,
                'updated_at' => $s->updated_at?->toIso8601String(),
            ])->values()->all(),
            'installment_payment_ids' => $deps['installment_payments']->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all(),
            'treasury_transactions' => $deps['treasury_transactions']->sortBy('id')->map(fn (TreasuryTransaction $tx): array => [
                'id' => (int) $tx->id,
                'company_id' => (int) $tx->company_id,
                'type' => $tx->transaction_type?->value,
                'amount_halalas' => self::toHalalas($tx->amount),
                'balance_after_halalas' => self::toHalalas($tx->balance_after),
                'metadata' => self::canonicalize($tx->metadata ?? []),
            ])->values()->all(),
            'company_balances' => collect($companyImpacts)->sortBy('company_id')->map(fn (array $impact): array => [
                'company_id' => (int) $impact['company_id'],
                'balance_before_halalas' => (int) $impact['balance_before_halalas'],
                'incoming_halalas' => (int) $impact['incoming_halalas'],
                'outgoing_halalas' => (int) $impact['outgoing_halalas'],
                'balance_after_halalas' => (int) $impact['balance_after_halalas'],
            ])->values()->all(),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public static function toHalalas(mixed $amount): int
    {
        return (int) round((float) ($amount ?? 0) * 100);
    }

    public static function fromHalalas(int $halalas): float
    {
        return round($halalas / 100, 2);
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $k => $v) {
            $value[$k] = self::canonicalize($v);
        }

        return $value;
    }
}
