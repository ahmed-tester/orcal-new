<?php

namespace App\Services\Financial\Handover;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\FinancialReceipt;
use App\Models\ServiceTransaction;
use App\Models\User;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Notifications\OperationsNotificationDiagnostics;
use App\Services\Operations\OperationsNotificationService;
use App\Services\Payroll\PayrollCollectionHandoverService;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashHandoverRequestService
{
    /**
     * Request a cash handover for confirmed cash receipts of the same collector.
     *
     * @param  array<int|string, float>  $receiptAmounts  receipt_id => requested amount
     * @param  array<string, mixed>  $options
     */
    public static function request(array $receiptAmounts, array $options = [], ?User $user = null): CashHandover
    {
        $user = $user ?? auth()->user();

        if (! $user) {
            throw new AuthorizationException(__('financial.errors.unauthenticated'));
        }

        $requestKey = trim((string) ($options['request_key'] ?? ''));
        if ($requestKey === '') {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.request_key_required'),
            ]);
        }

        $receiptIds = array_values(array_unique(array_map('intval', array_keys($receiptAmounts))));
        if ($receiptIds === []) {
            throw ValidationException::withMessages([
                'items' => __('financial.errors.handover_items_required'),
            ]);
        }

        $fingerprint = hash('sha256', json_encode([
            'receipts' => array_map(fn ($id) => [$id, round((float) $receiptAmounts[$id], 2)], $receiptIds),
        ], JSON_THROW_ON_ERROR));

        $handover = DB::transaction(function () use ($receiptIds, $receiptAmounts, $options, $requestKey, $fingerprint, $user): CashHandover {
            $existing = CashHandover::where('request_key', $requestKey)->lockForUpdate()->first();
            if ($existing) {
                return static::resolveReplay($existing, $receiptIds, $receiptAmounts, $options, $fingerprint, $user);
            }

            $context = static::loadAndAuthorizeReceipts($receiptIds, $user);
            $totalRequested = static::calculateValidatedTotal(
                receipts: $context['receipts'],
                receiptAmounts: $receiptAmounts,
                companyId: $context['company_id'],
                collectorId: $context['collector_id'],
                sourceType: $context['source_type'],
            );

            return static::persistHandover(
                context: $context,
                receiptIds: $receiptIds,
                receiptAmounts: $receiptAmounts,
                totalRequested: $totalRequested,
                options: $options,
                requestKey: $requestKey,
                fingerprint: $fingerprint,
                user: $user,
            );
        });

        if ($handover->wasRecentlyCreated) {
            $actorId = $user->id;
            DB::afterCommit(function () use ($handover, $actorId): void {
                OperationsNotificationDiagnostics::write('handover_notification_scheduled', CashHandover::class, $handover->id);
                OperationsNotificationService::notifyCashHandoverRequested($handover, $actorId);
            });
        }

        return $handover;
    }

    public static function requestForTransaction(ServiceTransaction $transaction, array $items, array $options = [], ?User $user = null): CashHandover
    {
        ServiceFinancialWorkflowService::assertManaged($transaction);
        ServiceFinancialWorkflowService::authorize($transaction, 'request_cash_handover', $user);

        return static::request($items, $options, $user);
    }

    public static function newRequestKey(): string
    {
        return 'hnd:'.Str::uuid()->toString();
    }

    /**
     * @param  array<int, int>  $receiptIds
     * @param  array<int|string, float>  $receiptAmounts
     * @param  array<string, mixed>  $options
     */
    private static function resolveReplay(
        CashHandover $existing,
        array $receiptIds,
        array $receiptAmounts,
        array $options,
        string $fingerprint,
        User $user,
    ): CashHandover {
        if (PayrollCollectionHandoverService::containsPayrollCollection($existing)) {
            return PayrollCollectionHandoverService::verifyReplay(
                existing: $existing,
                receiptIds: $receiptIds,
                receiptAmounts: $receiptAmounts,
                options: $options,
                legacyFingerprint: $fingerprint,
                user: $user,
            );
        }

        ServiceFinancialWorkflowService::authorizeRecord($existing, 'request_cash_handover', $user);

        if (($existing->metadata['request_fingerprint'] ?? null) !== $fingerprint) {
            throw ValidationException::withMessages([
                'request_key' => __('financial.errors.request_key_reused'),
            ]);
        }

        return $existing;
    }

    /**
     * @param  array<int, int>  $receiptIds
     * @return array{receipts: Collection<int, FinancialReceipt>, company_id: int, collector_id: int, branch_id: ?int, source_type: string, is_payroll_collection: bool}
     */
    private static function loadAndAuthorizeReceipts(array $receiptIds, User $user): array
    {
        $receipts = FinancialReceipt::whereIn('id', $receiptIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($receipts->count() !== count($receiptIds)) {
            throw ValidationException::withMessages([
                'items' => __('financial.errors.receipt_not_found'),
            ]);
        }

        $companyId = (int) $receipts->first()->company_id;
        $collectorId = (int) $receipts->first()->collector_employee_id;
        $branchId = $receipts->first()->branch_id;
        $sourceType = (string) $receipts->first()->source_type;
        $isPayrollCollection = $receipts->contains(
            fn (FinancialReceipt $receipt): bool => (string) $receipt->source_type === FinancialReceipt::SOURCE_PAYROLL_COLLECTION
        );

        if ($isPayrollCollection) {
            foreach ($receipts as $receipt) {
                if ((string) $receipt->source_type !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION) {
                    throw ValidationException::withMessages([
                        'items' => __('financial.errors.handover_mixed_sources'),
                    ]);
                }
            }

            $branchId = PayrollCollectionHandoverService::validateBranches($receipts, $companyId);
        }

        foreach ($receipts as $receipt) {
            ServiceFinancialWorkflowService::authorizeRecord($receipt, 'request_cash_handover', $user);
        }

        return [
            'receipts' => $receipts,
            'company_id' => $companyId,
            'collector_id' => $collectorId,
            'branch_id' => $branchId,
            'source_type' => $sourceType,
            'is_payroll_collection' => $isPayrollCollection,
        ];
    }

    /**
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  array<int|string, float>  $receiptAmounts
     */
    private static function calculateValidatedTotal(
        Collection $receipts,
        array $receiptAmounts,
        int $companyId,
        int $collectorId,
        string $sourceType,
    ): float {
        $availableByReceipt = CashHandoverCalculator::availableAmountsForLockedReceipts($receipts);
        $totalRequested = 0.0;

        foreach ($receipts as $receipt) {
            $amount = round((float) ($receiptAmounts[$receipt->id] ?? 0), 2);

            if ((string) $receipt->source_type !== $sourceType) {
                throw ValidationException::withMessages([
                    'items' => __('financial.errors.handover_mixed_sources'),
                ]);
            }

            if ((int) $receipt->company_id !== $companyId
                || (int) $receipt->collector_employee_id !== $collectorId
                || ! $receipt->isCash()
                || $receipt->status !== FinancialReceiptStatus::CONFIRMED) {
                throw ValidationException::withMessages([
                    'items' => __('financial.errors.handover_receipt_mismatch'),
                ]);
            }

            if (! FinancialReceiptService::isConnectorHandoverAllowed($receipt)) {
                throw ValidationException::withMessages([
                    'items' => __('financial.errors.handover_requires_executed_approval'),
                ]);
            }

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'items' => __('financial.errors.invalid_amount'),
                ]);
            }

            $available = $availableByReceipt[(int) $receipt->id] ?? 0.0;
            if ($amount > $available + 0.009) {
                throw ValidationException::withMessages([
                    'items' => __('financial.errors.handover_exceeds_custody', [
                        'amount' => number_format($available, 2),
                    ]),
                ]);
            }

            $totalRequested += $amount;
        }

        return round($totalRequested, 2);
    }

    /**
     * @param  array{receipts: Collection<int, FinancialReceipt>, company_id: int, collector_id: int, branch_id: ?int, source_type: string, is_payroll_collection: bool}  $context
     * @param  array<int, int>  $receiptIds
     * @param  array<int|string, float>  $receiptAmounts
     * @param  array<string, mixed>  $options
     */
    private static function persistHandover(
        array $context,
        array $receiptIds,
        array $receiptAmounts,
        float $totalRequested,
        array $options,
        string $requestKey,
        string $fingerprint,
        User $user,
    ): CashHandover {
        $deliveredByEmployeeId = $options['delivered_by_employee_id'] ?? $context['collector_id'];
        $metadata = [
            'request_fingerprint' => $fingerprint,
            'source_type' => $context['source_type'],
            'submitted_by' => $user->id,
            'submitted_at' => now()->toDateTimeString(),
        ];

        if ($context['is_payroll_collection']) {
            $deliveredByEmployeeId = PayrollCollectionHandoverService::validateActorAndDeliverer(
                user: $user,
                companyId: $context['company_id'],
                collectorId: $context['collector_id'],
                options: $options,
            );
            $metadata['payroll_request_fingerprint'] = PayrollCollectionHandoverService::requestFingerprint(
                actorUserId: (int) $user->id,
                collectorId: $context['collector_id'],
                deliveredByEmployeeId: $deliveredByEmployeeId,
                receiptIds: $receiptIds,
                receiptAmounts: $receiptAmounts,
            );
        }

        $handover = CashHandover::create([
            'company_id' => $context['company_id'],
            'branch_id' => $context['branch_id'],
            'request_key' => $requestKey,
            'collector_employee_id' => $context['collector_id'],
            'delivered_by_employee_id' => $deliveredByEmployeeId,
            'requested_by' => $user->id,
            'total_requested_amount' => $totalRequested,
            'status' => FinancialHandoverStatus::SUBMITTED->value,
            'notes' => $options['notes'] ?? null,
            'metadata' => $metadata,
        ]);

        foreach ($context['receipts'] as $receipt) {
            CashHandoverItem::create([
                'cash_handover_id' => $handover->id,
                'financial_receipt_id' => $receipt->id,
                'company_id' => $context['company_id'],
                'requested_amount' => round((float) $receiptAmounts[$receipt->id], 2),
                'confirmed_amount' => 0,
            ]);
        }

        return $handover->load('items');
    }
}
