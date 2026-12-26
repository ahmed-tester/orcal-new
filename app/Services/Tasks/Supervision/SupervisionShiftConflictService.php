<?php

namespace App\Services\Tasks\Supervision;

use App\Models\SupervisionShift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class SupervisionShiftConflictService
{
    public static function timezone(): string
    {
        $timezone = config('app.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'Asia/Riyadh';
    }

    public static function normalizeTime(?string $time): ?string
    {
        if ($time === null) {
            return null;
        }

        $trimmed = trim($time);
        if ($trimmed === '') {
            return null;
        }

        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $trimmed, $matches)) {
            return null;
        }

        return $matches[1].':'.$matches[2];
    }

    public static function isOvernightShift(string $startTime, string $endTime): bool
    {
        return $endTime < $startTime;
    }

    /**
     * Build half-open [start, end) intervals for each calendar day in [startDate, endDate].
     *
     * @return list<array{date: string, start: CarbonImmutable, end: CarbonImmutable}>
     */
    public static function expandDailyIntervals(
        CarbonInterface $startDate,
        CarbonInterface $endDate,
        string $startTime,
        string $endTime,
    ): array {
        $timezone = self::timezone();
        $overnight = self::isOvernightShift($startTime, $endTime);
        $cursor = CarbonImmutable::parse($startDate->toDateString(), $timezone)->startOfDay();
        $last = CarbonImmutable::parse($endDate->toDateString(), $timezone)->startOfDay();

        $intervals = [];
        while ($cursor->lte($last)) {
            $start = CarbonImmutable::parse($cursor->toDateString().' '.$startTime, $timezone);
            $endDay = $overnight ? $cursor->addDay() : $cursor;
            $end = CarbonImmutable::parse($endDay->toDateString().' '.$endTime, $timezone);

            $intervals[] = [
                'date' => $cursor->toDateString(),
                'start' => $start,
                'end' => $end,
            ];

            $cursor = $cursor->addDay();
        }

        return $intervals;
    }

    /**
     * Half-open interval overlap check: [aStart, aEnd) intersects [bStart, bEnd).
     * Touching boundaries (e.g. 16:00 and 16:00) do NOT overlap.
     */
    public static function intervalsOverlap(
        CarbonImmutable $aStart,
        CarbonImmutable $aEnd,
        CarbonImmutable $bStart,
        CarbonImmutable $bEnd,
    ): bool {
        return $aStart->lt($bEnd) && $bStart->lt($aEnd);
    }

    /**
     * Load all active busy intervals and unverifiable legacy blockers for the given
     * employees across [rangeStart, rangeEnd] in a single batched query (cross-company).
     *
     * @param  list<int>  $employeeIds
     * @return array{
     *     busy: array<int, list<array{
     *         start: CarbonImmutable,
     *         end: CarbonImmutable,
     *         shift: SupervisionShift,
     *         start_time: ?string,
     *         end_time: ?string,
     *         conservative_full_day: bool
     *     }>>,
     *     unverifiable: array<int, list<array{
     *         shift_id: ?int,
     *         title: ?string,
     *         can_view: bool,
     *         reason: string
     *     }>>
     * }
     */
    public static function loadBusySchedule(
        array $employeeIds,
        CarbonInterface $rangeStart,
        CarbonInterface $rangeEnd,
        ?int $ignoreShiftId = null,
        ?User $viewer = null,
        bool $forUpdate = false,
    ): array {
        $employeeMap = array_fill_keys(
            array_values(array_unique(array_filter(array_map('intval', $employeeIds), fn (int $id): bool => $id > 0))),
            true
        );

        if ($employeeMap === []) {
            return ['busy' => [], 'unverifiable' => []];
        }

        $timezone = self::timezone();
        // Pad by 1 day on both edges to catch overnight shifts crossing midnight into/out of the window.
        $paddedStart = CarbonImmutable::parse($rangeStart->toDateString(), $timezone)->subDay()->toDateString();
        $paddedEnd = CarbonImmutable::parse($rangeEnd->toDateString(), $timezone)->addDay()->toDateString();

        $query = SupervisionShift::query()
            ->where('status', 'active')
            ->when($ignoreShiftId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreShiftId))
            ->where(function (Builder $outer) use ($paddedStart, $paddedEnd): void {
                // 1. Valid new rotation schedules overlapping the padded date window.
                $outer->orWhere(function (Builder $rotation) use ($paddedStart, $paddedEnd): void {
                    $rotation
                        ->whereIn('schedule_type', SupervisionShift::SCHEDULE_TYPES)
                        ->where('type', 'shift')
                        ->whereNull('company_id')
                        ->whereNull('task_id')
                        ->whereNotNull('start_date')
                        ->whereNotNull('end_date')
                        ->whereDate('start_date', '<=', $paddedEnd)
                        ->whereDate('end_date', '>=', $paddedStart);
                });

                // 2. Legacy active actual shifts (type = 'shift', schedule_type IS NULL):
                //    either overlapping the padded window, or missing start/end dates (unverifiable).
                $outer->orWhere(function (Builder $legacy) use ($paddedStart, $paddedEnd): void {
                    $legacy
                        ->whereNull('schedule_type')
                        ->where('type', 'shift')
                        ->where(function (Builder $dates) use ($paddedStart, $paddedEnd): void {
                            $dates
                                ->where(function (Builder $validDates) use ($paddedStart, $paddedEnd): void {
                                    $validDates
                                        ->whereNotNull('start_date')
                                        ->whereNotNull('end_date')
                                        ->whereDate('start_date', '<=', $paddedEnd)
                                        ->whereDate('end_date', '>=', $paddedStart);
                                })
                                ->orWhereNull('start_date')
                                ->orWhereNull('end_date');
                        });
                });
            });

        // Note: Do NOT take row locks (FOR UPDATE / LOCK IN SHARE MODE) on unrelated
        // supervision_shifts rows here, which would risk AB-BA deadlocks when two teams edit
        // distinct shifts concurrently. All write paths acquire sorted Employee::lockForUpdate()
        // rows BEFORE the first non-locking SELECT, so InnoDB REPEATABLE-READ opens its consistent
        // snapshot strictly after any concurrent writer for the same employee has committed.
        $candidates = $query->get();

        $busy = [];
        $unverifiable = [];

        foreach ($candidates as $shift) {
            if ($shift->isValidRotationSchedule()) {
                self::collectRotationBusy($shift, $employeeMap, $paddedStart, $paddedEnd, $busy);
            } elseif ($shift->isLegacyRecord() && $shift->type === 'shift') {
                self::collectLegacyShiftBusy($shift, $employeeMap, $paddedStart, $paddedEnd, $viewer, $busy, $unverifiable);
            }
        }

        return [
            'busy' => $busy,
            'unverifiable' => $unverifiable,
        ];
    }

    /**
     * Find the first conflict (if any) for an employee against a candidate period's daily intervals.
     *
     * @param  list<array{date: string, start: CarbonImmutable, end: CarbonImmutable}>  $candidateIntervals
     * @param  array<int, list<array<string, mixed>>>  $busyMap
     * @return array{
     *     conflict: bool,
     *     can_view: bool,
     *     shift_id: ?int,
     *     title: ?string,
     *     start_time: ?string,
     *     end_time: ?string,
     *     conservative_full_day: bool,
     *     date: ?string
     * }|null
     */
    public static function findFirstConflictForEmployee(
        int $employeeId,
        array $candidateIntervals,
        array $busyMap,
        ?User $viewer = null,
    ): ?array {
        $employeeBusy = $busyMap[$employeeId] ?? [];
        if ($employeeBusy === []) {
            return null;
        }

        foreach ($candidateIntervals as $candidate) {
            foreach ($employeeBusy as $entry) {
                if (self::intervalsOverlap($candidate['start'], $candidate['end'], $entry['start'], $entry['end'])) {
                    /** @var SupervisionShift $conflictShift */
                    $conflictShift = $entry['shift'];
                    $canView = $viewer !== null && SupervisionShiftAccessService::canViewRecord($viewer, $conflictShift);

                    return [
                        'conflict' => true,
                        'can_view' => $canView,
                        'shift_id' => $canView ? (int) $conflictShift->getKey() : null,
                        'title' => $canView ? ($conflictShift->title ?: ('#'.$conflictShift->getKey())) : null,
                        'start_time' => $canView ? $entry['start_time'] : null,
                        'end_time' => $canView ? $entry['end_time'] : null,
                        'conservative_full_day' => (bool) $entry['conservative_full_day'],
                        'date' => $candidate['date'],
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, true>  $employeeMap
     * @param  array<int, list<array<string, mixed>>>  $busy
     */
    private static function collectRotationBusy(
        SupervisionShift $shift,
        array $employeeMap,
        string $paddedStart,
        string $paddedEnd,
        array &$busy,
    ): void {
        $startTime = self::normalizeTime($shift->start_time);
        $endTime = self::normalizeTime($shift->end_time);
        if ($startTime === null || $endTime === null || $startTime === $endTime) {
            return;
        }

        $timezone = self::timezone();

        foreach ((array) ($shift->schedule_assignments ?? []) as $row) {
            $employeeId = isset($row['employee_id']) ? (int) $row['employee_id'] : 0;
            if ($employeeId <= 0 || ! isset($employeeMap[$employeeId])) {
                continue;
            }

            $rowStart = (string) ($row['start_date'] ?? '');
            $rowEnd = (string) ($row['end_date'] ?? '');
            if ($rowStart === '' || $rowEnd === '' || $rowStart > $paddedEnd || $rowEnd < $paddedStart) {
                continue;
            }

            $clampedStart = max($rowStart, $paddedStart);
            $clampedEnd = min($rowEnd, $paddedEnd);
            if ($clampedStart > $clampedEnd) {
                continue;
            }

            $intervals = self::expandDailyIntervals(
                CarbonImmutable::parse($clampedStart, $timezone),
                CarbonImmutable::parse($clampedEnd, $timezone),
                $startTime,
                $endTime
            );

            foreach ($intervals as $interval) {
                $busy[$employeeId][] = [
                    'start' => $interval['start'],
                    'end' => $interval['end'],
                    'shift' => $shift,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                    'conservative_full_day' => false,
                ];
            }
        }
    }

    /**
     * @param  array<int, true>  $employeeMap
     * @param  array<int, list<array<string, mixed>>>  $busy
     * @param  array<int, list<array<string, mixed>>>  $unverifiable
     */
    private static function collectLegacyShiftBusy(
        SupervisionShift $shift,
        array $employeeMap,
        string $paddedStart,
        string $paddedEnd,
        ?User $viewer,
        array &$busy,
        array &$unverifiable,
    ): void {
        $involved = [];
        if ($shift->supervisor_id && isset($employeeMap[(int) $shift->supervisor_id])) {
            $involved[(int) $shift->supervisor_id] = (int) $shift->supervisor_id;
        }

        foreach ((array) ($shift->assigned_employees ?? []) as $employeeId) {
            $parsedId = (int) $employeeId;
            if ($parsedId > 0 && isset($employeeMap[$parsedId])) {
                $involved[$parsedId] = $parsedId;
            }
        }

        if ($involved === []) {
            return;
        }

        // Legacy active shift missing start_date or end_date: cannot invent dates; flag as unverifiable.
        if (! $shift->start_date || ! $shift->end_date || $shift->start_date->gt($shift->end_date)) {
            $canView = $viewer !== null && SupervisionShiftAccessService::canViewRecord($viewer, $shift);
            foreach ($involved as $employeeId) {
                $unverifiable[$employeeId][] = [
                    'shift_id' => $canView ? (int) $shift->getKey() : null,
                    'title' => $canView ? ($shift->title ?: ('#'.$shift->getKey())) : null,
                    'can_view' => $canView,
                    'reason' => 'legacy_missing_dates',
                ];
            }

            return;
        }

        $timezone = self::timezone();
        $clampedStart = max($shift->start_date->toDateString(), $paddedStart);
        $clampedEnd = min($shift->end_date->toDateString(), $paddedEnd);
        if ($clampedStart > $clampedEnd) {
            return;
        }

        $startTime = self::normalizeTime($shift->start_time);
        $endTime = self::normalizeTime($shift->end_time);
        $hasValidTimes = $startTime !== null && $endTime !== null && $startTime !== $endTime;

        if ($hasValidTimes) {
            $intervals = self::expandDailyIntervals(
                CarbonImmutable::parse($clampedStart, $timezone),
                CarbonImmutable::parse($clampedEnd, $timezone),
                $startTime,
                $endTime
            );

            foreach ($involved as $employeeId) {
                foreach ($intervals as $interval) {
                    $busy[$employeeId][] = [
                        'start' => $interval['start'],
                        'end' => $interval['end'],
                        'shift' => $shift,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                        'conservative_full_day' => false,
                    ];
                }
            }

            return;
        }

        // Legacy shift has valid dates but missing/invalid times: conservatively treat each date as full-day busy.
        $cursor = CarbonImmutable::parse($clampedStart, $timezone)->startOfDay();
        $last = CarbonImmutable::parse($clampedEnd, $timezone)->startOfDay();

        while ($cursor->lte($last)) {
            $dayStart = $cursor;
            $dayEnd = $cursor->addDay();

            foreach ($involved as $employeeId) {
                $busy[$employeeId][] = [
                    'start' => $dayStart,
                    'end' => $dayEnd,
                    'shift' => $shift,
                    'start_time' => null,
                    'end_time' => null,
                    'conservative_full_day' => true,
                ];
            }

            $cursor = $cursor->addDay();
        }
    }
}
