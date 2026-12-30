<?php

namespace App\Services\Payroll;

use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\FinancialReceipt;
use App\Models\InstallmentPayment;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Services\Payroll\Deletion\DeductionInspector;
use App\Services\Payroll\Deletion\DeletionAmounts;
use App\Services\Payroll\Deletion\DeletionDependencyLoader;
use App\Services\Payroll\Deletion\DeletionFingerprintBuilder;
use App\Services\Payroll\Deletion\HandoverInspector;
use App\Services\Payroll\Deletion\PaymentLedgerInspector;
use App\Services\Payroll\Deletion\PayrollTransferInspector;
use App\Services\Payroll\Deletion\ReceiptInspector;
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
        $deps = DeletionDependencyLoader::loadDependents($selectedRecords, $selectedIds);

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

        $allRecords = $selectedRecords->union($deps['counterparts']);
        $addBlocker = self::makeBlockerRecorder($blockers, $recordBlockers);
        $ensureCompanyImpact = self::makeCompanyImpactInitializer(
            $companyImpacts,
            $deps['companies'],
            $deps['company_balances_halalas'],
        );

        foreach ($selectedRecords as $record) {
            $ensureCompanyImpact((int) $record->company_id);
        }

        // 1. Check linked installment payments (hard blocker).
        self::checkLinkedInstallments($selectedRecords, $deps['installment_payments'], $addBlocker);

        // 2. Match execution's header check, including old items and payment-only links.
        self::checkPendingApprovalRequests(
            $allRecords,
            $selectedIdLookup,
            $deps['approval_requests'],
            $deps['approval_items'],
            $deps['payments'],
            $deps['external_approval_items_by_payment_id'],
            $addBlocker,
        );

        // 3. Check legacy deduction link (metadata.linked_payroll_deductions) on selected AND counterparts.
        self::checkLegacyDeductionLinks($allRecords, $addBlocker);

        // 4. Inspect selected records (legacy state, unresolved transfers, payments, approval links, receipts, paid_amount).
        $paymentsByRecordId = $deps['payments']->groupBy('payroll_record_id');
        $receiptsByRecordId = $deps['receipts']->groupBy('source_id');
        $approvalItemsByRecordId = $deps['approval_items']->groupBy('payroll_record_id');

        [$paymentsToReverse, $receiptsToCancel, $receiptsToReverse] = self::inspectSelectedRecords(
            selectedRecords: $selectedRecords,
            paymentsByRecordId: $paymentsByRecordId,
            receiptsByRecordId: $receiptsByRecordId,
            approvalItemsByRecordId: $approvalItemsByRecordId,
            deps: $deps,
            claimedOriginalTreasuryIds: $claimedOriginalTreasuryIds,
            companyImpacts: $companyImpacts,
            ensureCompanyImpact: $ensureCompanyImpact,
            addBlocker: $addBlocker,
        );

        // 5. Inspect deductions two-way across selected + counterpart records, and forecast surviving counterpart changes.
        $deductionPlan = DeductionInspector::inspectDeductions(
            selectedRecords: $selectedRecords,
            counterparts: $deps['counterparts'],
            selectedIdLookup: $selectedIdLookup,
            addBlocker: $addBlocker,
        );

        // 6. Inspect handovers & suspense amounts (shared handover, refunded/allocated receipts, ledger matching).
        $handoverPlan = HandoverInspector::inspectHandovers(
            handovers: $deps['handovers'],
            suspenseAmounts: $deps['suspense_amounts'],
            selectedIdLookup: $selectedIdLookup,
            selectedRecords: $selectedRecords,
            treasuryMap: $deps['treasury_transactions'],
            reversalsByOriginalTreasuryId: $deps['reversals_by_original_treasury_id'],
            validBranchesById: $deps['branch_company_map'],
            claimedOriginalTreasuryIds: $claimedOriginalTreasuryIds,
            companyImpacts: $companyImpacts,
            ensureCompanyImpact: $ensureCompanyImpact,
            addBlocker: $addBlocker,
        );

        // 7. Check treasury balance sufficiency per company (no cross-company netting).
        self::finalizeCompanyImpacts($companyImpacts, $addBlocker);

        // 8. Build summary rows for UI preview.
        $recordSummaries = self::buildRecordSummaries(
            $selectedRecords,
            $recordBlockers,
            $paymentsByRecordId,
            $receiptsByRecordId,
            $approvalItemsByRecordId,
            $deps['companies'],
        );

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
                'payments' => $deps['payments']->count(),
                'payments_to_reverse' => count($paymentsToReverse),
                'approval_items' => $deps['approval_items']->whereIn('payroll_record_id', $selectedIds)->count(),
                'receipts' => $deps['receipts']->count(),
                'receipts_to_reverse' => count($receiptsToReverse),
                'receipts_to_cancel' => count($receiptsToCancel),
                'handovers' => $deps['handovers']->count(),
                'handovers_to_reverse' => count($handoverPlan['to_reverse']),
                'handovers_to_cancel' => count($handoverPlan['to_cancel']),
                'deductions_to_cancel' => count($deductionPlan['to_cancel']),
                'deductions_to_reverse' => count($deductionPlan['to_reverse']),
                'suspense_amounts' => $deps['suspense_amounts']->count(),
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
     * @param  list<array<string, mixed>>  $blockers
     * @param  array<int, list<string>>  $recordBlockers
     */
    private static function makeBlockerRecorder(array &$blockers, array &$recordBlockers): callable
    {
        return static function (string $code, string $message, ?PayrollRecord $record = null) use (&$blockers, &$recordBlockers): void {
            $blockers[] = [
                'code' => $code,
                'message' => $message,
                'record_id' => $record ? (int) $record->id : null,
                'record_number' => $record ? (string) ($record->record_number ?? '#'.$record->id) : null,
            ];

            if ($record !== null) {
                $recordBlockers[(int) $record->id][] = $message;
            }
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @param  Collection<int, Company>  $companies
     * @param  array<int, int>  $currentBalancesHalalas
     */
    private static function makeCompanyImpactInitializer(
        array &$companyImpacts,
        Collection $companies,
        array $currentBalancesHalalas,
    ): callable {
        return static function (int $companyId) use (&$companyImpacts, $companies, $currentBalancesHalalas): void {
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
    }

    /**
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, InstallmentPayment>  $installmentPayments
     */
    private static function checkLinkedInstallments(
        Collection $selectedRecords,
        Collection $installmentPayments,
        callable $addBlocker,
    ): void {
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
    }

    /**
     * @param  Collection<int, PayrollRecord>  $allRecords
     * @param  array<int, true>  $selectedIdLookup
     * @param  Collection<int, FinancialApprovalRequest>  $approvalRequests
     * @param  Collection<int, FinancialApprovalRequestItem>  $approvalItems
     * @param  Collection<int, PayrollPayment>  $payments
     * @param  array<int, list<FinancialApprovalRequestItem>>  $externalApprovalItemsByPaymentId
     */
    private static function checkPendingApprovalRequests(
        Collection $allRecords,
        array $selectedIdLookup,
        Collection $approvalRequests,
        Collection $approvalItems,
        Collection $payments,
        array $externalApprovalItemsByPaymentId,
        callable $addBlocker,
    ): void {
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
            if (! isset($recordsWithPendingRequests[(int) $record->id])) {
                continue;
            }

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

    /**
     * @param  Collection<int, PayrollRecord>  $allRecords
     */
    private static function checkLegacyDeductionLinks(Collection $allRecords, callable $addBlocker): void
    {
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
    }

    /**
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, Collection<int, PayrollPayment>>  $paymentsByRecordId
     * @param  Collection<int, Collection<int, FinancialReceipt>>  $receiptsByRecordId
     * @param  Collection<int, Collection<int, FinancialApprovalRequestItem>>  $approvalItemsByRecordId
     * @param  array<string, mixed>  $deps
     * @param  array<int, string>  $claimedOriginalTreasuryIds
     * @param  array<int, array<string, mixed>>  $companyImpacts
     * @return array{0: list<int>, 1: list<int>, 2: list<int>}
     */
    private static function inspectSelectedRecords(
        Collection $selectedRecords,
        Collection $paymentsByRecordId,
        Collection $receiptsByRecordId,
        Collection $approvalItemsByRecordId,
        array $deps,
        array &$claimedOriginalTreasuryIds,
        array &$companyImpacts,
        callable $ensureCompanyImpact,
        callable $addBlocker,
    ): array {
        $paymentsToReverse = [];
        $receiptsToCancel = [];
        $receiptsToReverse = [];

        foreach ($selectedRecords as $record) {
            $recordId = (int) $record->id;
            $companyId = (int) $record->company_id;
            $recPayments = $paymentsByRecordId->get($recordId, collect())->sortBy('id')->values();
            $recReceipts = $receiptsByRecordId->get($recordId, collect())->sortBy('id')->values();
            $recItems = $approvalItemsByRecordId->get($recordId, collect())->sortBy('id')->values();

            if ($companyId <= 0 || ! $deps['companies']->has($companyId)) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            if (! $record->isManaged()) {
                if (self::hasLegacyUnmanagedImpact($record, $recPayments, $recReceipts, $recItems)) {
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

            PayrollTransferInspector::inspectPayrollTransfers($record, $recPayments, $addBlocker);

            PaymentLedgerInspector::inspectRecordPaymentsAndApprovals(
                record: $record,
                recPayments: $recPayments,
                recItems: $recItems,
                approvalRequests: $deps['approval_requests'],
                externalApprovalItemsByPaymentId: $deps['external_approval_items_by_payment_id'],
                treasuryMap: $deps['treasury_transactions'],
                reversalsByOriginalTreasuryId: $deps['reversals_by_original_treasury_id'],
                validBranchesById: $deps['branch_company_map'],
                claimedOriginalTreasuryIds: $claimedOriginalTreasuryIds,
                companyImpacts: $companyImpacts,
                ensureCompanyImpact: $ensureCompanyImpact,
                paymentsToReverse: $paymentsToReverse,
                addBlocker: $addBlocker,
            );

            if ($record->isPayroll() && $recReceipts->isNotEmpty()) {
                $addBlocker(
                    'invalid_branch_or_company_integrity',
                    __('finance.payroll_records.permanent_deletion.blockers.invalid_branch_or_company_integrity', [
                        'number' => $record->record_number,
                    ]),
                    $record,
                );
            }

            ReceiptInspector::inspectRecordReceipts(
                record: $record,
                recReceipts: $recReceipts,
                treasuryMap: $deps['treasury_transactions'],
                reversalsByOriginalTreasuryId: $deps['reversals_by_original_treasury_id'],
                validBranchesById: $deps['branch_company_map'],
                claimedOriginalTreasuryIds: $claimedOriginalTreasuryIds,
                companyImpacts: $companyImpacts,
                ensureCompanyImpact: $ensureCompanyImpact,
                receiptsToCancel: $receiptsToCancel,
                receiptsToReverse: $receiptsToReverse,
                addBlocker: $addBlocker,
            );

            ReceiptInspector::inspectPaidAmountConsistency($record, $recPayments, $recReceipts, $addBlocker);
        }

        return [$paymentsToReverse, $receiptsToCancel, $receiptsToReverse];
    }

    private static function hasLegacyUnmanagedImpact(
        PayrollRecord $record,
        Collection $recPayments,
        Collection $recReceipts,
        Collection $recItems,
    ): bool {
        $meta = is_array($record->metadata) ? $record->metadata : [];

        return self::toHalalas($record->paid_amount) > 0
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
    }

    /**
     * @param  array<int, array<string, mixed>>  $companyImpacts
     */
    private static function finalizeCompanyImpacts(array &$companyImpacts, callable $addBlocker): void
    {
        ksort($companyImpacts);

        foreach ($companyImpacts as &$impact) {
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
    }

    /**
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  array<int, list<string>>  $recordBlockers
     * @param  Collection<int, Collection<int, PayrollPayment>>  $paymentsByRecordId
     * @param  Collection<int, Collection<int, FinancialReceipt>>  $receiptsByRecordId
     * @param  Collection<int, Collection<int, FinancialApprovalRequestItem>>  $approvalItemsByRecordId
     * @param  Collection<int, Company>  $companies
     * @return list<array<string, mixed>>
     */
    private static function buildRecordSummaries(
        Collection $selectedRecords,
        array $recordBlockers,
        Collection $paymentsByRecordId,
        Collection $receiptsByRecordId,
        Collection $approvalItemsByRecordId,
        Collection $companies,
    ): array {
        return $selectedRecords->sortBy('id')->map(function (PayrollRecord $record) use ($recordBlockers, $paymentsByRecordId, $receiptsByRecordId, $approvalItemsByRecordId, $companies): array {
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
    }

    public static function buildFingerprint(Collection $selectedRecords, array $deps, array $companyImpacts): string
    {
        return DeletionFingerprintBuilder::buildFingerprint($selectedRecords, $deps, $companyImpacts);
    }

    public static function extractCounterpartIds(Collection $selectedRecords, array $selectedIds): array
    {
        return DeletionDependencyLoader::extractCounterpartIds($selectedRecords, $selectedIds);
    }

    public static function collectReferencedTreasuryIds(Collection $payments, Collection $receipts, Collection $handovers): array
    {
        return DeletionDependencyLoader::collectReferencedTreasuryIds($payments, $receipts, $handovers);
    }

    public static function loadReversalMovements(array $originalTreasuryIds, Collection &$treasuryMap, bool $lock = false): array
    {
        return DeletionDependencyLoader::loadReversalMovements($originalTreasuryIds, $treasuryMap, $lock);
    }

    public static function loadBranchCompanyMap(Collection $receipts, Collection $approvalItems, Collection $handovers): array
    {
        return DeletionDependencyLoader::loadBranchCompanyMap($receipts, $approvalItems, $handovers);
    }

    public static function toHalalas(mixed $amount): int
    {
        return DeletionAmounts::toHalalas($amount);
    }

    public static function fromHalalas(int $halalas): float
    {
        return DeletionAmounts::fromHalalas($halalas);
    }
}
