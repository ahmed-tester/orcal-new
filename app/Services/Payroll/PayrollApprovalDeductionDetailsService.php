<?php

namespace App\Services\Payroll;

use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class PayrollApprovalDeductionDetailsService
{
    /**
     * Capture historical display snapshots for multiple payroll records in batched queries (no N+1).
     *
     * @param  Collection<int, PayrollRecord>  $payrolls  Keyed by payroll record ID
     * @param  array<int, list<string>>  $reservedKeysByPayrollId
     * @return array<int, list<array{
     *     request_key: string,
     *     collection_record_id: int,
     *     collection_record_number: string,
     *     collection_month: string,
     *     collection_due_amount: float,
     *     deduction_amount: float,
     *     created_by_id: ?int,
     *     created_by_name: ?string,
     *     created_at: ?string,
     *     status_at_submission: string,
     * }>>
     */
    public static function captureForPayrolls(Collection $payrolls, array $reservedKeysByPayrollId): array
    {
        $collectionIds = [];
        foreach ($reservedKeysByPayrollId as $payrollId => $keys) {
            if ($keys === []) {
                continue;
            }
            /** @var PayrollRecord|null $payroll */
            $payroll = $payrolls->get((int) $payrollId);
            $linked = is_array($payroll?->metadata['linked_collection_deductions'] ?? null)
                ? $payroll->metadata['linked_collection_deductions']
                : [];
            foreach ($keys as $key) {
                $colId = (int) ($linked[(string) $key]['collection_record_id'] ?? 0);
                if ($colId > 0) {
                    $collectionIds[$colId] = $colId;
                }
            }
        }

        if ($collectionIds === []) {
            return [];
        }

        $collections = PayrollRecord::query()
            ->whereIn('id', array_values($collectionIds))
            ->get(['id', 'record_number', 'payroll_month', 'net_amount', 'metadata'])
            ->keyBy('id');

        $creatorIds = [];
        foreach ($reservedKeysByPayrollId as $payrollId => $keys) {
            /** @var PayrollRecord|null $payroll */
            $payroll = $payrolls->get((int) $payrollId);
            $linked = is_array($payroll?->metadata['linked_collection_deductions'] ?? null)
                ? $payroll->metadata['linked_collection_deductions']
                : [];
            foreach ($keys as $key) {
                $colId = (int) ($linked[(string) $key]['collection_record_id'] ?? 0);
                $col = $collections->get($colId);
                $alloc = is_array($col?->metadata['salary_deduction_allocations'][(string) $key] ?? null)
                    ? $col->metadata['salary_deduction_allocations'][(string) $key]
                    : [];
                $creatorId = isset($alloc['created_by']) && is_numeric($alloc['created_by'])
                    ? (int) $alloc['created_by']
                    : null;
                if ($creatorId !== null && $creatorId > 0) {
                    $creatorIds[$creatorId] = $creatorId;
                }
            }
        }

        $userNames = $creatorIds === []
            ? collect()
            : User::query()->whereIn('id', array_values($creatorIds))->pluck('name', 'id');

        $snapshotsByPayrollId = [];
        foreach ($reservedKeysByPayrollId as $payrollId => $keys) {
            if ($keys === []) {
                continue;
            }
            /** @var PayrollRecord|null $payroll */
            $payroll = $payrolls->get((int) $payrollId);
            $linked = is_array($payroll?->metadata['linked_collection_deductions'] ?? null)
                ? $payroll->metadata['linked_collection_deductions']
                : [];

            $entries = [];
            foreach ($keys as $key) {
                $keyStr = (string) $key;
                $linkedEntry = $linked[$keyStr] ?? null;
                if (! is_array($linkedEntry)) {
                    continue;
                }

                $colId = (int) ($linkedEntry['collection_record_id'] ?? 0);
                /** @var PayrollRecord|null $col */
                $col = $collections->get($colId);
                $alloc = is_array($col?->metadata['salary_deduction_allocations'][$keyStr] ?? null)
                    ? $col->metadata['salary_deduction_allocations'][$keyStr]
                    : [];

                $creatorId = isset($alloc['created_by']) && is_numeric($alloc['created_by'])
                    ? (int) $alloc['created_by']
                    : null;

                $entries[] = [
                    'request_key' => $keyStr,
                    'collection_record_id' => $colId,
                    'collection_record_number' => (string) ($col?->record_number ?? ('#'.$colId)),
                    'collection_month' => $col?->payroll_month ? Carbon::parse($col->payroll_month)->format('Y-m') : '-',
                    'collection_due_amount' => round((float) ($col?->metadata['net_amount_snapshot'] ?? $col?->net_amount ?? 0), 2),
                    'deduction_amount' => round((float) ($alloc['amount'] ?? $linkedEntry['amount'] ?? 0), 2),
                    'created_by_id' => $creatorId,
                    'created_by_name' => $creatorId ? (string) ($userNames->get($creatorId) ?? ('#'.$creatorId)) : null,
                    'created_at' => isset($alloc['created_at']) ? (string) $alloc['created_at'] : null,
                    'status_at_submission' => (string) ($alloc['status'] ?? $linkedEntry['status'] ?? 'reserved'),
                ];
            }

            if ($entries !== []) {
                $snapshotsByPayrollId[(int) $payrollId] = $entries;
            }
        }

        return $snapshotsByPayrollId;
    }

    /**
     * Capture a historical display snapshot for a single payroll record.
     *
     * @param  list<string>  $reservedKeys
     * @return list<array<string, mixed>>
     */
    public static function captureForPayroll(PayrollRecord $payroll, array $reservedKeys): array
    {
        if ($reservedKeys === []) {
            return [];
        }

        return self::captureForPayrolls(
            collect([(int) $payroll->id => $payroll]),
            [(int) $payroll->id => $reservedKeys],
        )[(int) $payroll->id] ?? [];
    }

    /**
     * Resolve deduction details for a page/collection of approval items in batched queries (no N+1).
     * Prefers the immutable historical snapshot when present, updating only the live status;
     * falls back to live/linked records for historical items without a snapshot, and marks
     * detached/missing historical records as unavailable rather than fabricating zero amounts.
     *
     * @param  Collection<int, FinancialApprovalRequestItem>  $items
     * @return array<int, array{
     *     total_deduction: float,
     *     count: int,
     *     has_unavailable: bool,
     *     entries: list<array{
     *         request_key: string,
     *         collection_record_id: int,
     *         collection_record_number: string,
     *         collection_month: string,
     *         collection_due_amount: ?float,
     *         deduction_amount: ?float,
     *         executor_name: string,
     *         created_at: string,
     *         status: string,
     *         unavailable: bool,
     *     }>,
     * }>
     */
    public static function forItems(Collection $items, FinancialApprovalRequest $request): array
    {
        if ($items->isEmpty() || ! $request->isPayroll()) {
            return [];
        }

        $payrollIds = $items->pluck('payroll_record_id')
            ->filter(fn ($id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $payrolls = $payrollIds === []
            ? collect()
            : PayrollRecord::query()
                ->whereIn('id', $payrollIds)
                ->get(['id', 'metadata'])
                ->keyBy('id');

        $collectionIds = [];
        foreach ($items as $item) {
            $snapshot = is_array($item->snapshot) ? $item->snapshot : [];
            $storedDetails = is_array($snapshot['deduction_details_snapshot'] ?? null)
                ? $snapshot['deduction_details_snapshot']
                : [];
            foreach ($storedDetails as $entry) {
                $colId = (int) ($entry['collection_record_id'] ?? 0);
                if ($colId > 0) {
                    $collectionIds[$colId] = $colId;
                }
            }

            $keys = is_array($snapshot['reserved_deduction_keys'] ?? null) ? $snapshot['reserved_deduction_keys'] : [];
            $payroll = $payrolls->get((int) $item->payroll_record_id);
            $linked = is_array($payroll?->metadata['linked_collection_deductions'] ?? null)
                ? $payroll->metadata['linked_collection_deductions']
                : [];
            foreach ($keys as $key) {
                $colId = (int) ($linked[(string) $key]['collection_record_id'] ?? 0);
                if ($colId > 0) {
                    $collectionIds[$colId] = $colId;
                }
            }
        }

        $collections = $collectionIds === []
            ? collect()
            : PayrollRecord::query()
                ->whereIn('id', array_values($collectionIds))
                ->get(['id', 'record_number', 'payroll_month', 'net_amount', 'metadata'])
                ->keyBy('id');

        $creatorIds = [];
        foreach ($collections as $col) {
            $allocations = is_array($col->metadata['salary_deduction_allocations'] ?? null)
                ? $col->metadata['salary_deduction_allocations']
                : [];
            foreach ($allocations as $alloc) {
                if (is_array($alloc) && isset($alloc['created_by']) && is_numeric($alloc['created_by']) && (int) $alloc['created_by'] > 0) {
                    $creatorIds[(int) $alloc['created_by']] = (int) $alloc['created_by'];
                }
            }
        }

        $userNames = $creatorIds === []
            ? collect()
            : User::query()->whereIn('id', array_values($creatorIds))->pluck('name', 'id');

        $result = [];
        foreach ($items as $item) {
            $snapshot = is_array($item->snapshot) ? $item->snapshot : [];
            $keys = is_array($snapshot['reserved_deduction_keys'] ?? null)
                ? array_values(array_map('strval', $snapshot['reserved_deduction_keys']))
                : [];
            $storedByKey = collect(is_array($snapshot['deduction_details_snapshot'] ?? null) ? $snapshot['deduction_details_snapshot'] : [])
                ->keyBy(fn (array $e): string => (string) ($e['request_key'] ?? ''));

            $payroll = $payrolls->get((int) $item->payroll_record_id);
            $linked = is_array($payroll?->metadata['linked_collection_deductions'] ?? null)
                ? $payroll->metadata['linked_collection_deductions']
                : [];

            $entries = [];
            $totalHalalas = 0;
            $hasUnavailable = false;

            foreach ($keys as $key) {
                $stored = is_array($storedByKey->get($key)) ? $storedByKey->get($key) : null;
                $linkedEntry = is_array($linked[$key] ?? null) ? $linked[$key] : null;
                $colId = (int) ($stored['collection_record_id'] ?? $linkedEntry['collection_record_id'] ?? 0);
                /** @var PayrollRecord|null $col */
                $col = $colId > 0 ? $collections->get($colId) : null;
                $alloc = is_array($col?->metadata['salary_deduction_allocations'][$key] ?? null)
                    ? $col->metadata['salary_deduction_allocations'][$key]
                    : null;

                // Historical item without snapshot AND detached/deleted payroll/collection link: never fabricate zero or reserved.
                if ($stored === null && $linkedEntry === null && $alloc === null) {
                    $hasUnavailable = true;
                    $entries[] = [
                        'request_key' => $key,
                        'collection_record_id' => 0,
                        'collection_record_number' => '-',
                        'collection_month' => '-',
                        'collection_due_amount' => null,
                        'deduction_amount' => null,
                        'executor_name' => '-',
                        'created_at' => '-',
                        'status' => 'unavailable',
                        'unavailable' => true,
                    ];

                    continue;
                }

                if ($stored !== null) {
                    // Immutable historical snapshot takes precedence; only status reflects live state.
                    $amount = round((float) ($stored['deduction_amount'] ?? 0), 2);
                    $totalHalalas += (int) round($amount * 100);
                    $liveStatus = (string) ($alloc['status'] ?? $linkedEntry['status'] ?? $stored['status_at_submission'] ?? 'reserved');

                    $entries[] = [
                        'request_key' => $key,
                        'collection_record_id' => $colId,
                        'collection_record_number' => (string) ($stored['collection_record_number'] ?? ($colId > 0 ? '#'.$colId : '-')),
                        'collection_month' => (string) ($stored['collection_month'] ?? '-'),
                        'collection_due_amount' => round((float) ($stored['collection_due_amount'] ?? 0), 2),
                        'deduction_amount' => $amount,
                        'executor_name' => (string) ($stored['created_by_name'] ?? '-'),
                        'created_at' => (string) ($stored['created_at'] ?? '-'),
                        'status' => $liveStatus,
                        'unavailable' => false,
                    ];

                    continue;
                }

                $amount = round((float) ($alloc['amount'] ?? $linkedEntry['amount'] ?? 0), 2);
                $totalHalalas += (int) round($amount * 100);

                $creatorId = isset($alloc['created_by']) && is_numeric($alloc['created_by'])
                    ? (int) $alloc['created_by']
                    : null;

                $executorName = ($creatorId && $userNames->has($creatorId))
                    ? (string) $userNames->get($creatorId)
                    : ($creatorId ? ('#'.$creatorId) : '-');

                $liveStatus = (string) ($alloc['status'] ?? $linkedEntry['status'] ?? 'reserved');

                $entries[] = [
                    'request_key' => $key,
                    'collection_record_id' => $colId,
                    'collection_record_number' => (string) ($col?->record_number ?? ($colId > 0 ? '#'.$colId : '-')),
                    'collection_month' => $col?->payroll_month ? Carbon::parse($col->payroll_month)->format('Y-m') : '-',
                    'collection_due_amount' => round((float) ($col?->metadata['net_amount_snapshot'] ?? $col?->net_amount ?? 0), 2),
                    'deduction_amount' => $amount,
                    'executor_name' => $executorName,
                    'created_at' => (string) ($alloc['created_at'] ?? '-'),
                    'status' => $liveStatus,
                    'unavailable' => false,
                ];
            }

            $result[(int) $item->id] = [
                'total_deduction' => round($totalHalalas / 100, 2),
                'count' => count($entries),
                'has_unavailable' => $hasUnavailable,
                'entries' => $entries,
            ];
        }

        return $result;
    }

    /**
     * Compute aggregate deduction total across a set of items (overall request or filtered query) in batched queries.
     *
     * @return array{entitlements: float, deductions: float, requested: float}
     */
    public static function summarizeTotals(FinancialApprovalRequest $request, ?Builder $itemsQuery = null): array
    {
        if (! $request->isPayroll()) {
            return [
                'entitlements' => 0.0,
                'deductions' => 0.0,
                'requested' => (float) $request->total_amount,
            ];
        }

        $query = $itemsQuery
            ? (clone $itemsQuery)
            : $request->items()->getQuery()->where('version', $request->version);

        $items = $query->get(['id', 'payroll_record_id', 'net_amount', 'requested_amount', 'snapshot']);

        $entitlementsHalalas = 0;
        $requestedHalalas = 0;
        $itemsWithDeductions = collect();

        foreach ($items as $item) {
            $entitlementsHalalas += (int) round(((float) $item->net_amount) * 100);
            $requestedHalalas += (int) round(((float) $item->requested_amount) * 100);
            $keys = is_array($item->snapshot['reserved_deduction_keys'] ?? null)
                ? $item->snapshot['reserved_deduction_keys']
                : [];
            if ($keys !== []) {
                $itemsWithDeductions->push($item);
            }
        }

        $deductionsHalalas = 0;
        if ($itemsWithDeductions->isNotEmpty()) {
            $resolved = self::forItems($itemsWithDeductions, $request);
            foreach ($resolved as $summary) {
                $deductionsHalalas += (int) round(((float) $summary['total_deduction']) * 100);
            }
        }

        return [
            'entitlements' => round($entitlementsHalalas / 100, 2),
            'deductions' => round($deductionsHalalas / 100, 2),
            'requested' => round($requestedHalalas / 100, 2),
        ];
    }
}
