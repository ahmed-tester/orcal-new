<?php

namespace App\Services\Payroll\Deletion;

use App\Models\Payroll\PayrollRecord;
use App\Services\Payroll\PayrollRecordFinancialService;
use Illuminate\Support\Collection;

class DeductionInspector
{
    /**
     * Validate two-way salary_deduction_allocations <-> linked_collection_deductions links,
     * deduplicate pairs when both sides are selected, and forecast surviving counterpart changes.
     *
     * @param  Collection<int, PayrollRecord>  $selectedRecords
     * @param  Collection<int, PayrollRecord>  $counterparts
     * @param  array<int, true>  $selectedIdLookup
     * @return array{to_cancel: list<array<string, mixed>>, to_reverse: list<array<string, mixed>>, surviving_impacts: list<array<string, mixed>>}
     */
    public static function inspectDeductions(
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

                    $amountHalalas = DeletionAmounts::toHalalas($alloc['amount'] ?? 0);
                    $actionEntry = [
                        'collection_record_id' => (int) $record->id,
                        'payroll_record_id' => (int) $payroll->id,
                        'request_key' => $keyStr,
                        'allocation_id' => (string) $alloc['id'],
                        'amount' => DeletionAmounts::fromHalalas($amountHalalas),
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

                    $amountHalalas = DeletionAmounts::toHalalas($alloc['amount'] ?? 0);
                    $actionEntry = [
                        'collection_record_id' => (int) $collection->id,
                        'payroll_record_id' => (int) $record->id,
                        'request_key' => $keyStr,
                        'allocation_id' => (string) $alloc['id'],
                        'amount' => DeletionAmounts::fromHalalas($amountHalalas),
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
                $beforeRemaining = DeletionAmounts::toHalalas($summary['remaining']);
                $beforeEffectiveNet = DeletionAmounts::toHalalas($summary['effective_net']);
                $afterDeductions = DeletionAmounts::toHalalas($summary['deduction_confirmed']) - $confirmedDeltaHalalas;
                $afterEffectiveNet = max(0, DeletionAmounts::toHalalas($summary['gross_net']) - $afterDeductions);
                $afterRemaining = max(0, $afterEffectiveNet - DeletionAmounts::toHalalas($summary['paid']));
            } else {
                $summary = PayrollRecordFinancialService::collectionSummary($cp);
                $beforeRemaining = DeletionAmounts::toHalalas($summary['remaining']);
                $beforeEffectiveNet = DeletionAmounts::toHalalas($summary['due']);
                $afterEffectiveNet = $beforeEffectiveNet;
                $afterSettled = DeletionAmounts::toHalalas($summary['receipt_received'])
                    + DeletionAmounts::toHalalas($summary['deduction_settled']) - $confirmedDeltaHalalas;
                $afterRemaining = max(0, $beforeEffectiveNet - $afterSettled);
            }

            $survivingImpacts[] = [
                'id' => (int) $cp->id,
                'record_number' => (string) ($cp->record_number ?? '#'.$cp->id),
                'operation_type' => (string) $cp->operation_type,
                'employee_name' => $cp->employee?->user?->name ?? ('#'.$cp->employee_id),
                'effective_net_before' => DeletionAmounts::fromHalalas($beforeEffectiveNet),
                'effective_net_after' => DeletionAmounts::fromHalalas($afterEffectiveNet),
                'remaining_before' => DeletionAmounts::fromHalalas($beforeRemaining),
                'remaining_after' => DeletionAmounts::fromHalalas($afterRemaining),
                'confirmed_reversed' => DeletionAmounts::fromHalalas($confirmedDeltaHalalas),
                'reserved_cancelled' => DeletionAmounts::fromHalalas($reservedDeltaHalalas),
            ];
        }

        return [
            'to_cancel' => $toCancel,
            'to_reverse' => $toReverse,
            'surviving_impacts' => $survivingImpacts,
        ];
    }

    public static function isValidDeductionPair(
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
        $allocHalalas = DeletionAmounts::toHalalas($alloc['amount'] ?? 0);
        $linkedHalalas = DeletionAmounts::toHalalas($linked['amount'] ?? 0);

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
}
