<?php

namespace App\Services\Financial\Handover;

use App\Enums\PaymentItemCategory;
use App\Models\CashHandover;
use App\Models\CashHandoverItem;
use App\Models\FinancialReceipt;
use App\Models\Invoice;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Services\Financial\FinancialReceiptConnectorRegistry;
use App\Services\Operations\OperationsAuditService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;

class CashHandoverAuditService
{
    public static function resolveCategory(CashHandover $handover, ?string $sourceType = null): PaymentItemCategory
    {
        $sourceType ??= $handover->metadata['source_type'] ?? null;

        if ($sourceType && FinancialReceiptConnectorRegistry::has((string) $sourceType)) {
            return FinancialReceiptConnectorRegistry::for((string) $sourceType)->handoverCategory();
        }

        return PaymentItemCategory::SERVICES;
    }

    public static function audit(CashHandover $handover, string $actionType, ?int $actorId = null): void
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

    public static function syncAffectedTransactions(CashHandover $handover): void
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
