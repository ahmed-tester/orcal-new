<?php

namespace App\Services\Financial;

use App\Enums\FinancialCashDirection;
use App\Enums\PaymentItemCategory;
use App\Enums\TreasuryTransactionType;
use App\Models\CashHandover;
use App\Models\FinancialDisbursement;
use App\Models\FinancialDisbursementPayment;
use App\Models\FinancialReceipt;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\Invoice;
use App\Models\PaymentCollectionItem;
use App\Models\Payroll\PayrollPayment;
use App\Models\TreasuryTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Single writer for treasury movements created by the unified financial
 * workflow. It serializes the running balance per company before writing.
 */
class FinancialTreasuryService
{
    public static function balance(int $companyId): float
    {
        $last = TreasuryTransaction::where('company_id', $companyId)->orderByDesc('id')->first();

        return $last ? (float) $last->balance_after : 0.0;
    }

    public static function assertSufficientBalance(int $companyId, float $amount): void
    {
        if (static::balance($companyId) + 0.009 < $amount) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.insufficient_treasury_balance'),
            ]);
        }
    }

    /**
     * Write one treasury movement with an explicit sequential balance.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function post(
        int $companyId,
        FinancialCashDirection $direction,
        float $amount,
        string $description,
        array $metadata = [],
        ?int $executedByEmployeeId = null,
        ?string $counterparty = null,
        ?PaymentItemCategory $category = null,
        ?string $transactionDate = null,
    ): TreasuryTransaction {
        $amount = round(abs($amount), 2);
        $category ??= PaymentItemCategory::SERVICES;
        $resolvedDate = $transactionDate ? Carbon::parse($transactionDate)->toDateString() : now()->toDateString();

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.invalid_amount'),
            ]);
        }

        return DB::transaction(function () use ($companyId, $direction, $amount, $description, $metadata, $executedByEmployeeId, $counterparty, $category, $resolvedDate) {
            // Serialize treasury writes for the same company (shared lock scope).
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->first();

            $last = TreasuryTransaction::where('company_id', $companyId)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            $previousBalance = $last ? (float) $last->balance_after : 0.0;
            $signed = $direction === FinancialCashDirection::INCOMING ? $amount : -$amount;

            $subItem = $category === PaymentItemCategory::SERVICES
                ? __('financial.payment_item_name')
                : $category->getLabel();

            $item = PaymentCollectionItem::firstOrCreate(
                [
                    'company_id' => $companyId,
                    'main_item' => $category,
                    'sub_item' => $subItem,
                ],
                ['service_price' => 0],
            );

            if ($direction === FinancialCashDirection::OUTGOING && $previousBalance + $signed < -0.009) {
                throw ValidationException::withMessages([
                    'amount' => __('financial.errors.insufficient_treasury_balance'),
                ]);
            }

            return TreasuryTransaction::create([
                'company_id' => $companyId,
                'transaction_date' => $resolvedDate,
                'transaction_type' => $direction === FinancialCashDirection::INCOMING
                    ? TreasuryTransactionType::INCOMING
                    : TreasuryTransactionType::OUTGOING,
                'payment_collection_item_id' => $item->id,
                'recipient_or_payer' => $counterparty ?: __('financial.counterparty_default'),
                'amount' => $amount,
                'description' => $description,
                'executed_by' => $executedByEmployeeId,
                'metadata' => $metadata,
            ]);
        });
    }

    public static function directionOf(TreasuryTransaction $transaction): ?FinancialCashDirection
    {
        $type = $transaction->transaction_type instanceof TreasuryTransactionType
            ? $transaction->transaction_type
            : TreasuryTransactionType::tryFrom((string) $transaction->transaction_type);

        return match ($type) {
            TreasuryTransactionType::INCOMING => FinancialCashDirection::INCOMING,
            TreasuryTransactionType::OUTGOING => FinancialCashDirection::OUTGOING,
            default => null,
        };
    }

    /**
     * Batch-resolve which of the given TreasuryTransaction models are already linked
     * or reserved, using O(1) queries instead of per-row checks.
     *
     * @param  iterable<int, TreasuryTransaction>  $transactions
     * @return array<int, true> Keyed by treasury_transaction_id
     */
    public static function linkedTransactionIds(
        iterable $transactions,
        int $companyId,
        ?int $excludeRenewalRequestId = null,
    ): array {
        $ids = [];
        $linked = [];

        foreach ($transactions as $tx) {
            $id = (int) $tx->id;
            if ($id <= 0) {
                continue;
            }
            $ids[] = $id;

            $meta = is_array($tx->metadata) ? $tx->metadata : [];
            $reservedByRenewalId = (int) ($meta['reserved_by_renewal_request_id'] ?? 0);
            if ($reservedByRenewalId > 0 && $reservedByRenewalId !== ($excludeRenewalRequestId ?? 0)) {
                $linked[$id] = true;

                continue;
            }

            if ((int) ($meta['linked_renewal_request_id'] ?? 0) > 0
                || ($meta['source'] ?? null) === FinancialSurplusRefundService::TREASURY_SOURCE) {
                $linked[$id] = true;
            }
        }

        $remainingIds = array_values(array_diff($ids, array_keys($linked)));
        if ($remainingIds === []) {
            return $linked;
        }

        $directSources = [
            CashHandover::query()->whereIn('treasury_transaction_id', $remainingIds)->pluck('treasury_transaction_id'),
            FinancialDisbursement::query()->whereIn('treasury_transaction_id', $remainingIds)->pluck('treasury_transaction_id'),
            FinancialDisbursementPayment::query()->whereIn('treasury_transaction_id', $remainingIds)->pluck('treasury_transaction_id'),
            PayrollPayment::query()->whereIn('treasury_transaction_id', $remainingIds)->pluck('treasury_transaction_id'),
            Installment::query()->whereIn('treasury_transaction_id', $remainingIds)->pluck('treasury_transaction_id'),
            InstallmentPayment::query()->whereIn('treasury_transaction_id', $remainingIds)->pluck('treasury_transaction_id'),
        ];

        foreach ($directSources as $matchedIds) {
            foreach ($matchedIds as $txId) {
                $linked[(int) $txId] = true;
            }
        }

        $remainingIds = array_values(array_diff($ids, array_keys($linked)));
        if ($remainingIds === []) {
            return $linked;
        }

        $remainingIdsForJson = array_values(array_unique(array_merge(
            $remainingIds,
            array_map('strval', $remainingIds),
        )));

        $receipts = FinancialReceipt::query()
            ->where('company_id', $companyId)
            ->whereIn('metadata->treasury_transaction_id', $remainingIdsForJson)
            ->get(['metadata']);
        foreach ($receipts as $receipt) {
            $txId = (int) ($receipt->metadata['treasury_transaction_id'] ?? 0);
            if ($txId > 0) {
                $linked[$txId] = true;
            }
        }

        $invoices = Invoice::query()
            ->where('company_id', $companyId)
            ->whereIn('metadata->treasury_transaction_id', $remainingIdsForJson)
            ->get(['metadata']);
        foreach ($invoices as $invoice) {
            $txId = (int) ($invoice->metadata['treasury_transaction_id'] ?? 0);
            if ($txId > 0) {
                $linked[$txId] = true;
            }
        }

        return $linked;
    }

    public static function isAlreadyLinked(
        TreasuryTransaction $transaction,
        ?int $excludeRenewalRequestId = null,
        bool $currentRead = false,
    ): bool {
        $reservedByRenewalId = (int) ($transaction->metadata['reserved_by_renewal_request_id'] ?? 0);
        if ($reservedByRenewalId > 0 && $reservedByRenewalId !== ($excludeRenewalRequestId ?? 0)) {
            return true;
        }

        $linkedRenewalId = (int) ($transaction->metadata['linked_renewal_request_id'] ?? 0);
        if ($linkedRenewalId > 0) {
            return true;
        }

        if (($transaction->metadata['source'] ?? null) === FinancialSurplusRefundService::TREASURY_SOURCE) {
            return true;
        }

        $lock = static fn ($query) => $currentRead ? $query->sharedLock() : $query;

        return $lock(CashHandover::query()->where('treasury_transaction_id', $transaction->id))->exists()
            || $lock(FinancialDisbursement::query()->where('treasury_transaction_id', $transaction->id))->exists()
            || $lock(FinancialDisbursementPayment::query()->where('treasury_transaction_id', $transaction->id))->exists()
            || $lock(PayrollPayment::query()->where('treasury_transaction_id', $transaction->id))->exists()
            || $lock(Installment::query()->where('treasury_transaction_id', $transaction->id))->exists()
            || $lock(InstallmentPayment::query()->where('treasury_transaction_id', $transaction->id))->exists()
            || $lock(FinancialReceipt::query()->where('metadata->treasury_transaction_id', $transaction->id))->exists()
            || $lock(Invoice::query()->where('metadata->treasury_transaction_id', $transaction->id))->exists();
    }

    /**
     * Validate that a treasury movement really belongs to the expected
     * company, direction and amount before linking it (no new movement).
     */
    public static function assertLinkable(
        TreasuryTransaction $transaction,
        int $companyId,
        FinancialCashDirection $direction,
        float $amount,
        ?int $excludeRenewalRequestId = null,
    ): void {
        if ((int) $transaction->company_id !== $companyId
            || static::directionOf($transaction) !== $direction
            || abs((float) $transaction->amount - round(abs($amount), 2)) > 0.009) {
            throw ValidationException::withMessages([
                'treasury_transaction_id' => __('financial.errors.posting_mismatch'),
            ]);
        }

        if (static::isAlreadyLinked($transaction, $excludeRenewalRequestId, currentRead: true)) {
            throw ValidationException::withMessages([
                'treasury_transaction_id' => __('financial.errors.posting_already_linked'),
            ]);
        }
    }
}
