<?php

namespace App\Services\Financial\Handover;

use App\Enums\FinancialCashDirection;
use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\FinancialReceipt;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\FinancialTreasuryService;
use App\Services\Operations\OperationsNotificationService;
use App\Services\Operations\OperationsSettlementService;
use App\Services\Payroll\PayrollCollectionHandoverService;
use App\Services\ServiceTransactions\ServiceFinancialWorkflowService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashHandoverConfirmationService
{
    /**
     * Confirm the received cash, distribute it per handover item and create
     * exactly one incoming treasury movement.
     *
     * @param  array<string, mixed>  $data
     */
    public static function confirm(CashHandover $handover, array $data = [], ?User $user = null): CashHandover
    {
        $user = ServiceFinancialWorkflowService::authorizeRecord($handover, 'confirm_cash_handover', $user);

        $confirmationKey = trim((string) ($data['confirmation_key'] ?? ''));
        if ($confirmationKey === '') {
            throw ValidationException::withMessages([
                'confirmation_key' => __('financial.errors.confirmation_key_required'),
            ]);
        }

        $transitioned = false;

        $handover = DB::transaction(function () use ($handover, $data, $user, $confirmationKey, &$transitioned): CashHandover {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $locked = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();

            ServiceFinancialWorkflowService::authorizeRecord($locked, 'confirm_cash_handover', $user);

            [$normalizedItems, $extra, $fingerprint] = static::buildConfirmationFingerprint($locked, $data);

            if ($locked->status === FinancialHandoverStatus::CONFIRMED) {
                return static::verifyConfirmationReplay($locked, $confirmationKey, $normalizedItems, $extra, $fingerprint);
            }

            static::assertSubmittedAndSignatureValid($locked, $data);

            $items = $locked->items()->orderBy('id')->lockForUpdate()->with('receipt')->get();
            $receipts = FinancialReceipt::whereIn('id', $items->pluck('financial_receipt_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if (PayrollCollectionHandoverService::validateStoredContext($locked, $receipts, $items->count())) {
                ServiceFinancialWorkflowService::authorizeRecord($locked, 'confirm_cash_handover', $user);
            }

            [$preparedItemAmounts, $confirmedItemsTotal, $treasuryAmount] = static::validateConfirmationAmounts(
                locked: $locked,
                items: $items,
                receipts: $receipts,
                data: $data,
                extra: $extra,
            );

            static::persistConfirmation($locked, $items, $receipts, [
                'prepared_item_amounts' => $preparedItemAmounts,
                'confirmed_items_total' => $confirmedItemsTotal,
                'extra' => $extra,
                'treasury_amount' => $treasuryAmount,
                'confirmation_key' => $confirmationKey,
                'fingerprint' => $fingerprint,
                'normalized_items' => $normalizedItems,
                'extra_note' => $data['extra_note'] ?? null,
            ], $user);

            CashHandoverAuditService::syncAffectedTransactions($locked);
            CashHandoverAuditService::audit($locked, 'financial_cash_handover_confirmed', $user->id);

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

    /**
     * Link an already existing treasury movement to a confirmed handover
     * without creating a new movement.
     */
    public static function linkExisting(CashHandover $handover, TreasuryTransaction $treasury, ?User $user = null): CashHandover
    {
        $user = ServiceFinancialWorkflowService::authorizeRecord($handover, 'confirm_cash_handover', $user);

        return DB::transaction(function () use ($handover, $treasury, $user): CashHandover {
            DB::table('companies')->where('id', $handover->company_id)->lockForUpdate()->first();
            $lockedHandover = CashHandover::whereKey($handover->id)->lockForUpdate()->firstOrFail();
            $lockedTreasury = TreasuryTransaction::whereKey($treasury->id)->lockForUpdate()->firstOrFail();

            ServiceFinancialWorkflowService::authorizeRecord($lockedHandover, 'confirm_cash_handover', $user);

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

    public static function newConfirmationKey(): string
    {
        return 'hnd-confirm:'.Str::uuid()->toString();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, float>, 1: float, 2: string}
     */
    private static function buildConfirmationFingerprint(CashHandover $locked, array $data): array
    {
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

        return [$normalizedItems, $extra, $fingerprint];
    }

    /**
     * @param  array<string, float>  $normalizedItems
     */
    private static function verifyConfirmationReplay(
        CashHandover $locked,
        string $confirmationKey,
        array $normalizedItems,
        float $extra,
        string $fingerprint,
    ): CashHandover {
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

    /**
     * @param  array<string, mixed>  $data
     */
    private static function assertSubmittedAndSignatureValid(CashHandover $locked, array $data): void
    {
        if ($locked->status !== FinancialHandoverStatus::SUBMITTED) {
            throw ValidationException::withMessages([
                'status' => __('financial.errors.handover_not_submitted'),
            ]);
        }

        if (! CashHandoverQrService::verifySignature($locked, (string) ($data['signature_code'] ?? ''))) {
            throw ValidationException::withMessages([
                'signature_code' => __('financial.errors.invalid_handover_signature'),
            ]);
        }
    }

    /**
     * @param  Collection<int, CashHandoverItem>  $items
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  array<string, mixed>  $data
     * @return array{0: array<int, float>, 1: float, 2: float}
     */
    private static function validateConfirmationAmounts(
        CashHandover $locked,
        Collection $items,
        Collection $receipts,
        array $data,
        float $extra,
    ): array {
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

        return [$preparedItemAmounts, $confirmedItemsTotal, $treasuryAmount];
    }

    /**
     * @param  Collection<int, CashHandoverItem>  $items
     * @param  Collection<int, FinancialReceipt>  $receipts
     * @param  array{prepared_item_amounts: array<int, float>, confirmed_items_total: float, extra: float, treasury_amount: float, confirmation_key: string, fingerprint: string, normalized_items: array<string, float>, extra_note: mixed}  $plan
     */
    private static function persistConfirmation(
        CashHandover $locked,
        Collection $items,
        Collection $receipts,
        array $plan,
        User $user,
    ): void {
        $confirmedAt = now();
        foreach ($items as $item) {
            $item->confirmed_amount = $plan['prepared_item_amounts'][$item->id];
            $item->confirmed_at = $confirmedAt;
            $item->save();
        }

        $counterpartyName = PayrollCollectionHandoverService::isPayrollCollectionHandover($locked)
            ? PayrollCollectionHandoverService::resolveHistoricalCollectorName((int) $locked->collector_employee_id, $locked->collector)
            : $locked->collector?->user?->name;

        $treasury = FinancialTreasuryService::post(
            companyId: (int) $locked->company_id,
            direction: FinancialCashDirection::INCOMING,
            amount: $plan['treasury_amount'],
            description: __('financial.descriptions.handover_confirmed', ['number' => $locked->handover_number]),
            metadata: [
                'source' => 'cash_handover',
                'cash_handover_id' => $locked->id,
                'handover_number' => $locked->handover_number,
            ],
            executedByEmployeeId: $locked->delivered_by_employee_id,
            counterparty: $counterpartyName,
            category: CashHandoverAuditService::resolveCategory($locked, $receipts->first()?->source_type),
        );

        $meta = $locked->metadata ?? [];
        $meta['confirmed_item_amounts'] = $items->mapWithKeys(
            fn (CashHandoverItem $item) => [$item->financial_receipt_id => (float) $item->confirmed_amount]
        )->all();
        $meta['extra_amount'] = $plan['extra'];
        $meta['extra_note'] = $plan['extra_note'];
        $meta['confirmation_fingerprint'] = $plan['fingerprint'];
        $meta['confirmation_items'] = $plan['normalized_items'];
        $meta['received_by'] = $user->id;
        $meta['treasury_amount'] = $plan['treasury_amount'];

        $locked->update([
            'status' => FinancialHandoverStatus::CONFIRMED->value,
            'confirmation_key' => $plan['confirmation_key'],
            'total_confirmed_amount' => $plan['confirmed_items_total'],
            'difference_amount' => round($plan['treasury_amount'] - (float) $locked->total_requested_amount, 2),
            'treasury_transaction_id' => $treasury->id,
            'received_by' => $user->id,
            'confirmed_at' => now(),
            'metadata' => $meta,
        ]);

        static::recordSurplusSuspense($locked, $plan['extra'], $plan['extra_note'], $counterpartyName, $meta);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function recordSurplusSuspense(
        CashHandover $locked,
        float $extra,
        mixed $extraNote,
        ?string $counterpartyName,
        array $meta,
    ): void {
        if ($extra <= 0) {
            return;
        }

        $suspense = OperationsSettlementService::recordSuspenseAmount([
            'company_id' => (int) $locked->company_id,
            'amount' => $extra,
            'reference_number' => $locked->handover_number,
            'depositor_name' => $counterpartyName,
            'notes' => $extraNote ?? __('financial.descriptions.extra_cash_note', [
                'number' => $locked->handover_number,
            ]),
        ]);

        if ($suspense) {
            $meta['suspense_amount_id'] = $suspense->id;
            $locked->update(['metadata' => $meta]);
        }
    }
}
