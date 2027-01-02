<?php

namespace App\Services\Financial;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentItemCategory;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\FinancialReceipt;
use App\Models\Invoice;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\TreasuryTransaction;
use App\Models\UnifiedSuspenseAmount;
use App\Models\User;
use App\Services\Notifications\OperationsNotificationDiagnostics;
use App\Services\Operations\OperationsAuditService;
use App\Services\Operations\OperationsNotificationService;
use App\Services\Operations\OperationsSettlementService;
use App\Services\Payroll\PayrollCollectionHandoverService;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashHandoverService
{
    /**
     * Compute available-for-handover balances for already-locked receipts in a single grouped query.
     *
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @return array<int, float>
     */
    public static function availableAmountsForLockedReceipts(Collection $receipts): array
    {
        $ids = $receipts->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        $rows = CashHandoverItem::query()
            ->join('cash_handovers', 'cash_handovers.id', '=', 'cash_handover_items.cash_handover_id')
            ->whereIn('cash_handover_items.financial_receipt_id', $ids)
            ->whereIn('cash_handovers.status', [
                FinancialHandoverStatus::SUBMITTED->value,
                FinancialHandoverStatus::CONFIRMED->value,
            ])
            ->groupBy('cash_handover_items.financial_receipt_id')
            ->selectRaw(
                'cash_handover_items.financial_receipt_id as receipt_id, '
                .'SUM(CASE WHEN cash_handovers.status = ? THEN cash_handover_items.requested_amount ELSE 0 END) as reserved_sum, '
                .'SUM(CASE WHEN cash_handovers.status = ? THEN cash_handover_items.confirmed_amount ELSE 0 END) as confirmed_sum',
                [FinancialHandoverStatus::SUBMITTED->value, FinancialHandoverStatus::CONFIRMED->value],
            )
            ->get()
            ->keyBy('receipt_id');

        $available = [];
        foreach ($receipts as $receipt) {
            if ($receipt->status !== FinancialReceiptStatus::CONFIRMED
                || ! $receipt->isCash()
                || $receipt->isAllocatedTreasuryCash()) {
                $available[(int) $receipt->id] = 0.0;

                continue;
            }

            $row = $rows->get($receipt->id);
            $reserved = (float) ($row->reserved_sum ?? 0.0);
            $delivered = (float) ($row->confirmed_sum ?? 0.0);
            $available[(int) $receipt->id] = max(0.0, (float) $receipt->amount - $reserved - $delivered);
        }

        return $available;
    }

    public static function authorizeHandover(CashHandover $handover, string $permission, ?User $user = null): User
    {
        return ServiceFinancialWorkflowService::authorizeRecord($handover, $permission, $user);
    }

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

        $handover = DB::transaction(function () use ($receiptIds, $receiptAmounts, $options, $requestKey, $fingerprint, $user) {
            $existing = CashHandover::where('request_key', $requestKey)->lockForUpdate()->first();

            if ($existing) {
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

                static::authorizeHandover($existing, 'request_cash_handover', $user);

                if (($existing->metadata['request_fingerprint'] ?? null) !== $fingerprint) {
                    throw ValidationException::withMessages([
                        'request_key' => __('financial.errors.request_key_reused'),
                    ]);
                }

                return $existing;
            }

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
                if (! $user) {
                    throw new AuthorizationException(__('financial.errors.unauthenticated'));
                }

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

            $availableByReceipt = static::availableAmountsForLockedReceipts($receipts);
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

            $deliveredByEmployeeId = $options['delivered_by_employee_id'] ?? $collectorId;
            $metadata = [
                'request_fingerprint' => $fingerprint,
                'source_type' => $sourceType,
                'submitted_by' => $user?->id,
                'submitted_at' => now()->toDateTimeString(),
            ];

            if ($isPayrollCollection) {
                $deliveredByEmployeeId = PayrollCollectionHandoverService::validateActorAndDeliverer(
                    user: $user,
                    companyId: $companyId,
                    collectorId: $collectorId,
                    options: $options,
                );
                $metadata['payroll_request_fingerprint'] = PayrollCollectionHandoverService::requestFingerprint(
                    actorUserId: (int) $user->id,
                    collectorId: $collectorId,
                    deliveredByEmployeeId: $deliveredByEmployeeId,
                    receiptIds: $receiptIds,
                    receiptAmounts: $receiptAmounts,
                );
            }

            $handover = CashHandover::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'request_key' => $requestKey,
                'collector_employee_id' => $collectorId,
                'delivered_by_employee_id' => $deliveredByEmployeeId,
                'requested_by' => $user?->id,
                'total_requested_amount' => round($totalRequested, 2),
                'status' => FinancialHandoverStatus::SUBMITTED->value,
                'notes' => $options['notes'] ?? null,
                'metadata' => $metadata,
            ]);

            foreach ($receipts as $receipt) {
                CashHandoverItem::create([
                    'cash_handover_id' => $handover->id,
                    'financial_receipt_id' => $receipt->id,
                    'company_id' => $companyId,
                    'requested_amount' => round((float) $receiptAmounts[$receipt->id], 2),
                    'confirmed_amount' => 0,
                ]);
            }

            return $handover->load('items');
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

    /**
     * Confirm the received cash, distribute it per handover item and create
     * exactly one incoming treasury movement.
     *
     * @param  array<string, mixed>  $data
     */
    public static function confirm(CashHandover $handover, array $data = [], ?User $user = null): CashHandover
    {
        $user = static::authorizeHandover($handover, 'confirm_cash_handover', $user);

        $confirmationKey = trim((string) ($data['confirmation_key'] ?? ''));
        if ($confirmationKey === '') {
            throw ValidationException::withMessages([
                'confirmation_key' => __('financial.errors.confirmation_key_required'),
            ]);
        }

        $transitioned = false;

        $handover = DB::transaction(function () use ($handover, $data, $user, $confirmationKey, &$transitioned) {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $locked = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();

            static::authorizeHandover($locked, 'confirm_cash_handover', $user);

            $normalizedItems = collect($data['confirmed_amounts'] ?? [])
                ->mapWithKeys(fn ($amount, $itemId) => [(string) $itemId => round((float) $amount, 2)])
                ->sortKeys()
                ->all();

            $extra = round((float) ($data['extra_amount'] ?? 0), 2);

            $fingerprint = hash('sha256', json_encode([
                'handover' => $locked->id,
                'items' => $normalizedItems,
                'extra' => $extra,
            ], JSON_THROW_ON_ERROR));

            if ($locked->status === FinancialHandoverStatus::CONFIRMED) {
                $storedFingerprint = $locked->metadata['confirmation_fingerprint'] ?? null;
                $storedItems = $locked->metadata['confirmation_items'] ?? null;
                $storedExtra = round((float) ($locked->metadata['extra_amount'] ?? 0), 2);
                $matchesPayload = is_string($storedFingerprint) && $storedFingerprint !== ''
                    ? hash_equals($storedFingerprint, $fingerprint)
                    : ($storedItems == $normalizedItems && abs($storedExtra - $extra) < 0.009);

                if ($locked->confirmation_key === $confirmationKey && $matchesPayload) {
                    return $locked;
                }

                throw ValidationException::withMessages([
                    'confirmation_key' => __('financial.errors.handover_already_confirmed'),
                ]);
            }

            if ($locked->status !== FinancialHandoverStatus::SUBMITTED) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.handover_not_submitted'),
                ]);
            }

            $signature = strtr(trim((string) ($data['signature_code'] ?? '')), [
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            ]);

            if (! hash_equals(static::signatureCode($locked), $signature)) {
                throw ValidationException::withMessages([
                    'signature_code' => __('financial.errors.invalid_handover_signature'),
                ]);
            }

            $items = $locked->items()->orderBy('id')->lockForUpdate()->with('receipt')->get();

            $receipts = FinancialReceipt::whereIn('id', $items->pluck('financial_receipt_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if (PayrollCollectionHandoverService::validateStoredContext($locked, $receipts, $items->count())) {
                static::authorizeHandover($locked, 'confirm_cash_handover', $user);
            }

            $confirmedAmounts = (array) ($data['confirmed_amounts'] ?? []);
            $preparedItemAmounts = [];
            $confirmedItemsTotal = 0.0;

            foreach ($items as $item) {
                $confirmed = $confirmedAmounts[$item->id] ?? $confirmedAmounts[$item->financial_receipt_id] ?? $item->requested_amount;
                $confirmed = round((float) $confirmed, 2);

                if ($confirmed < 0 || $confirmed > (float) $item->requested_amount + 0.009) {
                    throw ValidationException::withMessages([
                        'confirmed_amounts' => __('financial.errors.handover_item_exceeds_requested'),
                    ]);
                }

                $receipt = $receipts->get($item->financial_receipt_id);

                if (! $receipt || $receipt->status !== FinancialReceiptStatus::CONFIRMED) {
                    throw ValidationException::withMessages([
                        'items' => __('financial.errors.handover_receipt_mismatch'),
                    ]);
                }

                if (! FinancialReceiptService::isConnectorHandoverAllowed($receipt)) {
                    throw ValidationException::withMessages([
                        'items' => __('financial.errors.handover_requires_executed_approval'),
                    ]);
                }

                $preparedItemAmounts[$item->id] = $confirmed;
                $confirmedItemsTotal += $confirmed;
            }

            $confirmedItemsTotal = round($confirmedItemsTotal, 2);

            if ($extra < 0) {
                throw ValidationException::withMessages([
                    'extra_amount' => __('financial.errors.invalid_amount'),
                ]);
            }

            if ($extra > 0 && $confirmedItemsTotal + 0.009 < (float) $locked->total_requested_amount) {
                throw ValidationException::withMessages([
                    'extra_amount' => __('financial.errors.extra_requires_full_attribution'),
                ]);
            }

            if ($extra > 0 && empty($data['extra_note'])) {
                throw ValidationException::withMessages([
                    'extra_note' => __('financial.errors.extra_note_required'),
                ]);
            }

            $treasuryAmount = round($confirmedItemsTotal + $extra, 2);

            if ($treasuryAmount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => __('financial.errors.invalid_amount'),
                ]);
            }

            $confirmedAt = now();
            foreach ($items as $item) {
                $item->confirmed_amount = $preparedItemAmounts[$item->id];
                $item->confirmed_at = $confirmedAt;
                $item->save();
            }

            $counterpartyName = PayrollCollectionHandoverService::isPayrollCollectionHandover($locked)
                ? PayrollCollectionHandoverService::resolveHistoricalCollectorName((int) $locked->collector_employee_id, $locked->collector)
                : $locked->collector?->user?->name;

            $treasury = FinancialTreasuryService::post(
                companyId: (int) $locked->company_id,
                direction: FinancialCashDirection::INCOMING,
                amount: $treasuryAmount,
                description: __('financial.descriptions.handover_confirmed', ['number' => $locked->handover_number]),
                metadata: [
                    'source' => 'cash_handover',
                    'cash_handover_id' => $locked->id,
                    'handover_number' => $locked->handover_number,
                ],
                executedByEmployeeId: $locked->delivered_by_employee_id,
                counterparty: $counterpartyName,
                category: static::resolveCategory($locked, $receipts->first()?->source_type),
            );

            $meta = $locked->metadata ?? [];
            $meta['confirmed_item_amounts'] = $items->mapWithKeys(
                fn (CashHandoverItem $item) => [$item->financial_receipt_id => (float) $item->confirmed_amount]
            )->all();
            $meta['extra_amount'] = $extra;
            $meta['extra_note'] = $data['extra_note'] ?? null;
            $meta['confirmation_fingerprint'] = $fingerprint;
            $meta['confirmation_items'] = $normalizedItems;
            $meta['received_by'] = $user?->id ?? auth()->id();
            $meta['treasury_amount'] = $treasuryAmount;

            $locked->update([
                'status' => FinancialHandoverStatus::CONFIRMED->value,
                'confirmation_key' => $confirmationKey,
                'total_confirmed_amount' => $confirmedItemsTotal,
                'difference_amount' => round($treasuryAmount - (float) $locked->total_requested_amount, 2),
                'treasury_transaction_id' => $treasury->id,
                'received_by' => $user?->id ?? auth()->id(),
                'confirmed_at' => now(),
                'metadata' => $meta,
            ]);

            if ($extra > 0) {
                $suspense = OperationsSettlementService::recordSuspenseAmount([
                    'company_id' => (int) $locked->company_id,
                    'amount' => $extra,
                    'reference_number' => $locked->handover_number,
                    'depositor_name' => $counterpartyName,
                    'notes' => $data['extra_note'] ?? __('financial.descriptions.extra_cash_note', [
                        'number' => $locked->handover_number,
                    ]),
                ]);

                if ($suspense) {
                    $meta['suspense_amount_id'] = $suspense->id;
                    $locked->update(['metadata' => $meta]);
                }
            }

            static::syncAffectedTransactions($locked);
            static::audit($locked, 'financial_cash_handover_confirmed', $user->id);

            $transitioned = true;

            return $locked;
        });

        if ($transitioned) {
            $actorId = $user->id;
            DB::afterCommit(function () use ($handover, $actorId): void {
                OperationsNotificationService::notifyCashHandoverConfirmed($handover, $actorId);
            });
        }

        return $handover->refresh();
    }

    public static function reject(CashHandover $handover, string $reason, ?User $user = null): CashHandover
    {
        $user = static::authorizeHandover($handover, 'confirm_cash_handover', $user);

        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'rejection_reason' => __('financial.errors.rejection_reason_required'),
            ]);
        }

        $transitioned = false;

        $handover = DB::transaction(function () use ($handover, $reason, $user, &$transitioned) {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $locked = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();

            static::authorizeHandover($locked, 'confirm_cash_handover', $user);

            if ($locked->status === FinancialHandoverStatus::REJECTED) {
                return $locked;
            }

            if ($locked->status !== FinancialHandoverStatus::SUBMITTED) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.handover_not_submitted'),
                ]);
            }

            $meta = $locked->metadata ?? [];
            $meta['rejected_by'] = $user->id;
            $meta['rejected_at'] = now()->toDateTimeString();

            $locked->update([
                'status' => FinancialHandoverStatus::REJECTED->value,
                'rejection_reason' => $reason,
                'metadata' => $meta,
            ]);

            static::audit($locked, 'financial_cash_handover_rejected', $user->id);

            $transitioned = true;

            return $locked;
        });

        if ($transitioned) {
            $actorId = $user->id;
            DB::afterCommit(function () use ($handover, $reason, $actorId): void {
                OperationsNotificationService::notifyCashHandoverRejected($handover, $reason, $actorId);
            });
        }

        return $handover->refresh();
    }

    public static function cancel(CashHandover $handover, ?User $user = null, ?string $reason = null): CashHandover
    {
        $user = static::authorizeHandover($handover, 'request_cash_handover', $user);

        if (! $user->isSuperAdmin() && (int) $handover->requested_by !== (int) $user->id) {
            throw new AuthorizationException(__('financial.errors.only_requester_can_cancel'));
        }

        $handover = DB::transaction(function () use ($handover, $user, $reason) {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $locked = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();

            static::authorizeHandover($locked, 'request_cash_handover', $user);

            if (! $user->isSuperAdmin() && (int) $locked->requested_by !== (int) $user->id) {
                throw new AuthorizationException(__('financial.errors.only_requester_can_cancel'));
            }

            if ($locked->status === FinancialHandoverStatus::CANCELLED) {
                return $locked;
            }

            if ($locked->status !== FinancialHandoverStatus::SUBMITTED) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.handover_not_submitted'),
                ]);
            }

            $meta = $locked->metadata ?? [];
            $meta['cancelled_by'] = $user?->id ?? auth()->id();
            $meta['cancelled_at'] = now()->toDateTimeString();
            $meta['cancel_reason'] = $reason;

            $locked->update([
                'status' => FinancialHandoverStatus::CANCELLED->value,
                'metadata' => $meta,
            ]);

            return $locked;
        });

        return $handover->refresh();
    }

    /**
     * Approved reversal of a confirmed handover: opposite treasury movement,
     * custody returns to the collector.
     */
    public static function reverse(
        CashHandover $handover,
        string $reason,
        ?User $user = null,
        bool $suppressSideEffects = false,
    ): CashHandover {
        $user = static::authorizeHandover($handover, 'confirm_cash_handover', $user);

        if (trim($reason) === '') {
            throw ValidationException::withMessages([
                'reason' => __('financial.errors.reversal_reason_required'),
            ]);
        }

        $transitioned = false;

        $handover = DB::transaction(function () use ($handover, $reason, $user, $suppressSideEffects, &$transitioned) {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $locked = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();

            static::authorizeHandover($locked, 'confirm_cash_handover', $user);

            if (! empty($locked->metadata['reversed_at'])) {
                return $locked;
            }

            if ($locked->status !== FinancialHandoverStatus::CONFIRMED) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.only_confirmed_handover_can_be_reversed'),
                ]);
            }

            if (PayrollCollectionHandoverService::containsPayrollCollection($locked)) {
                $allItems = $locked->items()->orderBy('id')->lockForUpdate()->get();
                $allReceipts = FinancialReceipt::whereIn('id', $allItems->pluck('financial_receipt_id'))
                    ->orderBy('id')->lockForUpdate()->get();
                PayrollCollectionHandoverService::validateStoredContext($locked, $allReceipts, $allItems->count());
                static::authorizeHandover($locked, 'confirm_cash_handover', $user);
                $receipts = $allReceipts->whereIn('id', $allItems->where('confirmed_amount', '>', 0)->pluck('financial_receipt_id'))->values();
            } else {
                $receiptIds = $locked->items()->where('confirmed_amount', '>', 0)->pluck('financial_receipt_id');
                $receipts = FinancialReceipt::whereIn('id', $receiptIds)->orderBy('id')->lockForUpdate()->get();
            }

            if ($receipts->contains(fn (FinancialReceipt $receipt) => $receipt->refundedAmount() > 0)) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.cannot_reverse_refunded_handover'),
                ]);
            }

            // Check if extra cash surplus was recorded and verify its status
            $suspenseId = $locked->metadata['suspense_amount_id'] ?? null;
            if ($suspenseId) {
                $suspense = UnifiedSuspenseAmount::whereKey($suspenseId)->lockForUpdate()->first();
                if ($suspense) {
                    if ($suspense->status === 'allocated') {
                        throw ValidationException::withMessages([
                            'status' => __('financial.errors.cannot_reverse_allocated_surplus'),
                        ]);
                    }

                    $suspense->update([
                        'status' => 'cancelled',
                        'notes' => trim(($suspense->notes ? $suspense->notes.' | ' : '').'Cancelled by handover reversal '.$locked->handover_number),
                    ]);
                }
            }

            $amount = round((float) $locked->total_confirmed_amount + (float) ($locked->metadata['extra_amount'] ?? 0), 2);

            $reversal = FinancialTreasuryService::post(
                companyId: (int) $locked->company_id,
                direction: FinancialCashDirection::OUTGOING,
                amount: $amount,
                description: __('financial.descriptions.handover_reversed', ['number' => $locked->handover_number]),
                metadata: [
                    'source' => 'cash_handover_reversal',
                    'cash_handover_id' => $locked->id,
                    'reversal_of_treasury_transaction_id' => $locked->treasury_transaction_id,
                ],
                executedByEmployeeId: $locked->delivered_by_employee_id,
                category: static::resolveCategory($locked, $receipts->first()?->source_type),
            );

            $meta = $locked->metadata ?? [];
            $meta['reversed_at'] = now()->toDateTimeString();
            $meta['reversed_by'] = $user?->id ?? auth()->id();
            $meta['reversal_reason'] = $reason;
            $meta['reversal_treasury_transaction_id'] = $reversal->id;

            $locked->update([
                'status' => FinancialHandoverStatus::REVERSED->value,
                'metadata' => $meta,
            ]);

            if (! $suppressSideEffects) {
                static::syncAffectedTransactions($locked);
                static::audit($locked, 'financial_cash_handover_reversed', $user->id);
            }

            $transitioned = true;

            return $locked;
        });

        if ($transitioned && ! $suppressSideEffects) {
            $actorId = $user->id;
            DB::afterCommit(function () use ($handover, $reason, $actorId): void {
                OperationsNotificationService::notifyCashHandoverReversed($handover, $reason, $actorId);
            });
        }

        return $handover->refresh();
    }

    /**
     * Link an already existing treasury movement to a confirmed handover
     * without creating a new movement.
     */
    public static function linkExisting(CashHandover $handover, TreasuryTransaction $treasury, ?User $user = null): CashHandover
    {
        $user = static::authorizeHandover($handover, 'confirm_cash_handover', $user);

        return DB::transaction(function () use ($handover, $treasury, $user): CashHandover {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $lockedHandover = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();
            $lockedTreasury = TreasuryTransaction::whereKey($treasury->id)->lockForUpdate()->firstOrFail();

            static::authorizeHandover($lockedHandover, 'confirm_cash_handover', $user);

            if ($lockedHandover->status !== FinancialHandoverStatus::CONFIRMED) {
                throw ValidationException::withMessages([
                    'status' => __('financial.errors.link_requires_confirmed_document'),
                ]);
            }

            if (! empty($lockedHandover->treasury_transaction_id)) {
                throw ValidationException::withMessages([
                    'treasury_transaction_id' => __('financial.errors.posting_already_linked'),
                ]);
            }

            $amount = round((float) $lockedHandover->total_confirmed_amount + (float) ($lockedHandover->metadata['extra_amount'] ?? 0), 2);

            FinancialTreasuryService::assertLinkable(
                $lockedTreasury,
                (int) $lockedHandover->company_id,
                FinancialCashDirection::INCOMING,
                $amount,
            );

            $lockedHandover->update(['treasury_transaction_id' => $lockedTreasury->id]);

            return $lockedHandover->refresh();
        });
    }

    public static function newRequestKey(): string
    {
        return 'hnd:'.Str::uuid()->toString();
    }

    /**
     * Split the counted cash into receipt amounts and unattributed surplus.
     *
     * @return array{0: array<int, float>, 1: float}
     */
    public static function splitCountedAmounts(array $countedAmounts, array $requestedAmounts): array
    {
        $confirmedAmounts = [];
        $extra = 0.0;

        foreach (array_intersect_key($countedAmounts, $requestedAmounts) as $itemId => $amount) {
            $counted = round((float) $amount, 2);
            $requested = round((float) $requestedAmounts[$itemId], 2);

            $confirmedAmounts[$itemId] = min($counted, $requested);
            $extra += max(0, $counted - $requested);
        }

        return [$confirmedAmounts, round($extra, 2)];
    }

    /**
     * Parse a handover QR payload ("HANDOVER:<handover_number>") into the
     * handover number. The code identifies the handover only and carries no
     * amounts or other data. Arabic digits are normalized first.
     */
    public static function parseHandoverScanPayload(string $raw): ?string
    {
        $raw = strtr(trim($raw), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        if (preg_match('/^(?:HANDOVER\s*:\s*)?([A-Za-z0-9\-]+)$/i', $raw, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Find a submitted handover within the user's scope from a scanned code.
     * The confirming user's permission and company/branch scope are re-checked
     * on save by CashHandoverService::confirm().
     */
    public static function findSubmittedByScan(string $raw, ?User $user = null): ?CashHandover
    {
        $number = static::parseHandoverScanPayload($raw);

        if ($number === null) {
            return null;
        }

        return CashHandover::accessibleBy($user)
            ->submitted()
            ->where('handover_number', $number)
            ->first();
    }

    public static function signatureCodeForDelivery(CashHandover $handover, ?User $user = null): ?string
    {
        $user ??= auth()->user();

        if (! $user || ! $handover->isSubmitted()) {
            return null;
        }

        $requesterId = $handover->requested_by ?? $handover->metadata['submitted_by'] ?? null;
        $isRequester = $requesterId && (int) $requesterId === (int) $user->id;
        $isDeliverer = $user->employee?->id
            && (int) $handover->delivered_by_employee_id === (int) $user->employee->id;

        return $isRequester || $isDeliverer ? static::signatureCode($handover) : null;
    }

    private static function signatureCode(CashHandover $handover): string
    {
        $digest = hash_hmac(
            'sha256',
            'cash-handover-signature:'.$handover->id.':'.$handover->request_key,
            app('encrypter')->getKey(),
        );

        return (string) (1000 + (hexdec(substr($digest, 0, 7)) % 9000));
    }

    public static function newConfirmationKey(): string
    {
        return 'hnd-confirm:'.Str::uuid()->toString();
    }

    private static function resolveCategory(CashHandover $handover, ?string $sourceType = null): PaymentItemCategory
    {
        $sourceType ??= $handover->metadata['source_type'] ?? null;

        if ($sourceType && FinancialReceiptConnectorRegistry::has((string) $sourceType)) {
            return FinancialReceiptConnectorRegistry::for((string) $sourceType)->handoverCategory();
        }

        return PaymentItemCategory::SERVICES;
    }

    private static function audit(CashHandover $handover, string $actionType, ?int $actorId = null): void
    {
        $sources = CashHandoverItem::where('cash_handover_id', $handover->id)
            ->with('receipt')
            ->get()
            ->map(fn (CashHandoverItem $item) => $item->receipt)
            ->filter(fn (?FinancialReceipt $receipt) => $receipt && $receipt->source_type && $receipt->source_id)
            ->unique(fn (FinancialReceipt $receipt) => $receipt->source_type.':'.$receipt->source_id);

        $payload = [
            'handover_number' => $handover->handover_number,
            'requested_amount' => (float) $handover->total_requested_amount,
            'confirmed_amount' => (float) $handover->total_confirmed_amount,
            'difference_amount' => (float) $handover->difference_amount,
        ];

        foreach ($sources as $receipt) {
            if ($receipt->source_type === FinancialReceipt::SOURCE_SERVICE_TRANSACTION) {
                $txExists = ServiceTransaction::whereKey((int) $receipt->source_id)->exists();
                OperationsAuditService::record(
                    companyId: (int) $handover->company_id,
                    transactionId: $txExists ? (int) $receipt->source_id : null,
                    actionType: $actionType,
                    payload: $payload,
                    userId: $actorId,
                );

                continue;
            }

            if (FinancialReceiptConnectorRegistry::has((string) $receipt->source_type)) {
                $source = static::resolveSourceForSideEffect($receipt);
                if (! $source) {
                    continue;
                }

                OperationsAuditService::recordFor(
                    model: $source,
                    actionType: $actionType,
                    payload: $payload,
                    userId: $actorId,
                    companyId: (int) $handover->company_id,
                );
            }
        }
    }

    private static function syncAffectedTransactions(CashHandover $handover): void
    {
        $sources = FinancialReceipt::whereIn('id', $handover->items()->pluck('financial_receipt_id'))
            ->get()
            ->filter(fn (FinancialReceipt $receipt) => $receipt->source_type && $receipt->source_id)
            ->unique(fn (FinancialReceipt $receipt) => $receipt->source_type.':'.$receipt->source_id);

        foreach ($sources as $receipt) {
            if (! FinancialReceiptConnectorRegistry::has((string) $receipt->source_type)) {
                continue;
            }

            $source = static::resolveSourceForSideEffect($receipt);
            if (! $source) {
                continue;
            }

            FinancialReceiptConnectorRegistry::for((string) $receipt->source_type)->onHandoverChanged($source);
        }
    }

    /**
     * Resolve a receipt's source model for atomic audit/sync, skipping only
     * historical deleted sources while letting real validation/sync errors propagate.
     */
    private static function resolveSourceForSideEffect(FinancialReceipt $receipt): ?Model
    {
        $connector = FinancialReceiptConnectorRegistry::for((string) $receipt->source_type);

        try {
            return $connector->find((int) $receipt->source_id);
        } catch (ModelNotFoundException $exception) {
            if (static::isActuallyDeletedSource($receipt)) {
                return null;
            }

            throw $exception;
        } catch (ValidationException $exception) {
            if (array_key_exists('source_id', $exception->errors()) && static::isActuallyDeletedSource($receipt)) {
                return null;
            }

            throw $exception;
        }
    }

    private static function isActuallyDeletedSource(FinancialReceipt $receipt): bool
    {
        $sourceId = (int) $receipt->source_id;

        return match ((string) $receipt->source_type) {
            FinancialReceipt::SOURCE_SERVICE_TRANSACTION => ! ServiceTransaction::whereKey($sourceId)->exists(),
            FinancialReceipt::SOURCE_PAYROLL_COLLECTION => ! PayrollRecord::whereKey($sourceId)->exists(),
            FinancialReceipt::SOURCE_INVOICE => ! Invoice::whereKey($sourceId)->exists(),
            FinancialReceipt::SOURCE_INSTALLMENT_APPROVAL => ! FinancialApprovalRequest::whereKey($sourceId)->exists(),
            default => false,
        };
    }
}
