<?php

namespace App\Services\Payroll\Deletion;

use App\Models\CashHandover;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use Illuminate\Support\Collection;

final class DeletionRecordHelper
{
    /**
     * Build deleted-side context to preserve on a surviving counterpart deduction entry.
     *
     * @param  array<int, true>  $selectedLookup
     * @param  array<string, mixed>  $preSnapshots
     * @return array<string, mixed>|null
     */
    public static function resolveDeletedCounterpartContext(
        int $colId,
        int $payId,
        array $selectedLookup,
        array $preSnapshots,
    ): ?array {
        $colDeleted = isset($selectedLookup[$colId]);
        $payDeleted = isset($selectedLookup[$payId]);

        if ($colDeleted && ! $payDeleted) {
            return $preSnapshots['records'][$colId]['deleted_source'] ?? null;
        }

        if ($payDeleted && ! $colDeleted) {
            return $preSnapshots['records'][$payId]['deleted_source'] ?? null;
        }

        return null;
    }

    /**
     * @param  array<int, true>  $selectedLookup
     * @return list<int>
     */
    public static function handoverAffectedRecordIds(CashHandover $handover, array $selectedLookup): array
    {
        $ids = [];
        foreach ($handover->items as $item) {
            if ($item->receipt?->source_type !== FinancialReceipt::SOURCE_PAYROLL_COLLECTION) {
                continue;
            }
            $srcId = (int) $item->receipt->source_id;
            if ($srcId > 0 && isset($selectedLookup[$srcId])) {
                $ids[$srcId] = true;
            }
        }

        $result = array_map('intval', array_keys($ids));
        sort($result);

        return $result;
    }

    /**
     * @param  Collection<int, PayrollRecord>  $records
     */
    public static function refreshRecordsMap(Collection $records): void
    {
        if ($records->isEmpty()) {
            return;
        }
        $fresh = PayrollRecord::query()
            ->with(['company:id,trade_name', 'employee.user:id,name'])
            ->whereKey($records->keys()->all())->orderBy('id')->lockForUpdate()->get();
        if ($fresh->count() !== $records->count()) {
            DeletionGuards::throwPreviewChanged();
        }
        foreach ($fresh as $record) {
            $records->put((int) $record->id, $record);
        }
    }
}
