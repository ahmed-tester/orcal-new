<?php

namespace App\Services\Financial\Handover;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialReceiptStatus;
use App\Models\CashHandoverItem;
use App\Models\FinancialReceipt;
use Illuminate\Support\Collection;

class CashHandoverCalculator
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
}
