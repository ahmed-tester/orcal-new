<?php

namespace App\Services\Tasks\Supervision;

use App\Models\SupervisionShift;
use App\Models\User;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class SupervisionShiftScheduleService
{
    public const MAX_RANGE_DAYS = 366;

    /**
     * Build chronological closed [start_date, end_date] periods covering every day
     * in [startDate, endDate] exactly once.
     *
     * @return list<array{start_date: string, end_date: string, days: int}>
     */
    public static function buildPeriods(
        string $scheduleType,
        CarbonInterface $startDate,
        CarbonInterface $endDate,
    ): array {
        if (! in_array($scheduleType, SupervisionShift::SCHEDULE_TYPES, true)) {
            throw ValidationException::withMessages([
                'schedule_type' => __('tasks.supervision_shifts.validation.invalid_schedule_type'),
            ]);
        }

        $timezone = SupervisionShiftConflictService::timezone();
        $start = CarbonImmutable::parse($startDate->toDateString(), $timezone)->startOfDay();
        $end = CarbonImmutable::parse($endDate->toDateString(), $timezone)->startOfDay();

        if ($start->gt($end)) {
            throw ValidationException::withMessages([
                'end_date' => __('tasks.supervision_shifts.validation.end_before_start'),
            ]);
        }

        if (((int) $start->diffInDays($end) + 1) > self::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages([
                'end_date' => __('tasks.supervision_shifts.validation.max_range_exceeded', ['max' => self::MAX_RANGE_DAYS]),
            ]);
        }

        $periods = [];
        $cursor = $start;

        while ($cursor->lte($end)) {
            $periodEnd = match ($scheduleType) {
                SupervisionShift::SCHEDULE_DAILY => $cursor,
                SupervisionShift::SCHEDULE_WEEKLY => $cursor->addDays(6)->min($end),
                SupervisionShift::SCHEDULE_MONTHLY => $cursor->endOfMonth()->startOfDay()->min($end),
            };

            $periods[] = [
                'start_date' => $cursor->toDateString(),
                'end_date' => $periodEnd->toDateString(),
                'days' => (int) $cursor->diffInDays($periodEnd) + 1,
            ];

            $cursor = $periodEnd->addDay();
        }

        return $periods;
    }

    /**
     * Compute a deterministic fingerprint of schedule-defining inputs so the UI and server
     * can detect when a preview is stale.
     *
     * @param  array<string, mixed>  $input
     */
    public static function inputFingerprint(array $input): string
    {
        $teamIds = self::normalizeEmployeeIds($input['assigned_employees'] ?? []);
        sort($teamIds);

        return hash('sha256', json_encode([
            'schedule_type' => (string) ($input['schedule_type'] ?? ''),
            'start_date' => self::normalizeDateString($input['start_date'] ?? null),
            'end_date' => self::normalizeDateString($input['end_date'] ?? null),
            'start_time' => SupervisionShiftConflictService::normalizeTime($input['start_time'] ?? null),
            'end_time' => SupervisionShiftConflictService::normalizeTime($input['end_time'] ?? null),
            'assigned_employees' => $teamIds,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    /**
     * Generate a balanced randomized preview without persisting anything or sending notifications.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function generatePreview(
        array $input,
        ?User $viewer = null,
        ?int $ignoreShiftId = null,
        ?int $randomSeed = null,
    ): array {
        [$scheduleType, $startDate, $endDate, $startTime, $endTime, $teamIds] = self::validateScheduleInputs($input);
        $periods = self::buildPeriods($scheduleType, $startDate, $endDate);

        $busyData = SupervisionShiftConflictService::loadBusySchedule(
            $teamIds,
            $startDate,
            $endDate,
            $ignoreShiftId,
            $viewer,
            forUpdate: false
        );

        [$periodCandidates, $exclusions] = self::evaluatePeriodAvailability(
            $periods,
            $teamIds,
            $startTime,
            $endTime,
            $busyData['busy'],
            $busyData['unverifiable'],
            $viewer
        );

        $chosen = self::assignBalancedPeriods($periods, $teamIds, $periodCandidates, $randomSeed);

        $assignments = [];
        $uncoveredCount = 0;
        $totalDays = 0;

        foreach ($periods as $index => $period) {
            $employeeId = $chosen[$index] ?? null;
            if ($employeeId === null) {
                $uncoveredCount++;
            }
            $totalDays += $period['days'];
            $assignments[] = [
                'start_date' => $period['start_date'],
                'end_date' => $period['end_date'],
                'employee_id' => $employeeId,
            ];
        }

        return [
            'assignments' => $assignments,
            'exclusions' => $exclusions,
            'summary' => self::summarizeAssignments($teamIds, $assignments),
            'uncovered_count' => $uncoveredCount,
            'total_periods' => count($periods),
            'total_days' => $totalDays,
            'is_overnight' => SupervisionShiftConflictService::isOvernightShift($startTime, $endTime),
            'unverifiable_conflicts' => $busyData['unverifiable'],
            'input_fingerprint' => self::inputFingerprint($input),
        ];
    }

    /**
     * Validate a manual or pre-generated assignments array against schedule structure,
     * team membership, eligibility, and active conflicts.
     *
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $assignments
     * @return array<string, mixed>
     */
    public static function validateAssignments(
        array $input,
        array $assignments,
        ?User $viewer = null,
        ?int $ignoreShiftId = null,
        bool $forUpdate = false,
        bool $checkConflicts = true,
    ): array {
        [$scheduleType, $startDate, $endDate, $startTime, $endTime, $teamIds] = self::validateScheduleInputs($input);
        $expectedPeriods = self::buildPeriods($scheduleType, $startDate, $endDate);
        [$normalized, $uncoveredCount] = self::normalizeAssignmentRows($expectedPeriods, $assignments, $teamIds);

        $conflicts = [];
        $unverifiable = [];

        if ($checkConflicts) {
            [$conflicts, $unverifiable] = self::detectAssignmentConflicts(
                $normalized,
                $startDate,
                $endDate,
                $startTime,
                $endTime,
                $viewer,
                $ignoreShiftId,
                $forUpdate
            );
        }

        return [
            'valid' => $conflicts === [] && $unverifiable === [],
            'normalized_assignments' => $normalized,
            'conflicts' => $conflicts,
            'unverifiable_conflicts' => $unverifiable,
            'uncovered_count' => $uncoveredCount,
            'summary' => self::summarizeAssignments($teamIds, $normalized),
        ];
    }

    /**
     * @param  list<int>  $teamIds
     * @param  list<array{start_date: string, end_date: string, employee_id: ?int}>  $assignments
     * @return array<int, array{employee_id: int, periods_count: int, days_count: int}>
     */
    public static function summarizeAssignments(array $teamIds, array $assignments): array
    {
        $summary = [];
        foreach ($teamIds as $id) {
            $summary[$id] = ['employee_id' => $id, 'periods_count' => 0, 'days_count' => 0];
        }

        $timezone = SupervisionShiftConflictService::timezone();
        foreach ($assignments as $row) {
            $employeeId = (int) ($row['employee_id'] ?? 0);
            if ($employeeId <= 0) {
                continue;
            }

            $summary[$employeeId] ??= ['employee_id' => $employeeId, 'periods_count' => 0, 'days_count' => 0];
            $days = 1;
            if (! empty($row['start_date']) && ! empty($row['end_date'])) {
                $periodStart = CarbonImmutable::parse($row['start_date'], $timezone)->startOfDay();
                $periodEnd = CarbonImmutable::parse($row['end_date'], $timezone)->startOfDay();
                $days = max(1, (int) $periodStart->diffInDays($periodEnd) + 1);
            }

            $summary[$employeeId]['periods_count']++;
            $summary[$employeeId]['days_count'] += $days;
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: CarbonImmutable, 2: CarbonImmutable, 3: string, 4: string, 5: list<int>}
     */
    public static function validateScheduleInputs(array $input): array
    {
        $scheduleType = (string) ($input['schedule_type'] ?? '');
        if (! in_array($scheduleType, SupervisionShift::SCHEDULE_TYPES, true)) {
            throw ValidationException::withMessages([
                'schedule_type' => __('tasks.supervision_shifts.validation.invalid_schedule_type'),
            ]);
        }

        $timezone = SupervisionShiftConflictService::timezone();
        $startDateString = self::normalizeDateString($input['start_date'] ?? null);
        $endDateString = self::normalizeDateString($input['end_date'] ?? null);
        if ($startDateString === null || $endDateString === null) {
            throw ValidationException::withMessages([
                'start_date' => __('tasks.supervision_shifts.validation.dates_required'),
            ]);
        }

        $startDate = CarbonImmutable::parse($startDateString, $timezone)->startOfDay();
        $endDate = CarbonImmutable::parse($endDateString, $timezone)->startOfDay();
        if ($startDate->gt($endDate)) {
            throw ValidationException::withMessages([
                'end_date' => __('tasks.supervision_shifts.validation.end_before_start'),
            ]);
        }

        $startTime = SupervisionShiftConflictService::normalizeTime($input['start_time'] ?? null);
        $endTime = SupervisionShiftConflictService::normalizeTime($input['end_time'] ?? null);
        if ($startTime === null || $endTime === null) {
            throw ValidationException::withMessages([
                'start_time' => __('tasks.supervision_shifts.validation.times_required'),
            ]);
        }
        if ($startTime === $endTime) {
            throw ValidationException::withMessages([
                'end_time' => __('tasks.supervision_shifts.validation.same_start_end_time'),
            ]);
        }

        $teamIds = self::normalizeEmployeeIds($input['assigned_employees'] ?? []);
        if ($teamIds === []) {
            throw ValidationException::withMessages([
                'assigned_employees' => __('tasks.supervision_shifts.validation.team_required'),
            ]);
        }

        $eligibleMap = EmployeePerformanceAccessService::filterEligibleSaudiTaskEmployeeIds($teamIds);
        foreach ($teamIds as $employeeId) {
            if (! isset($eligibleMap[$employeeId])) {
                throw ValidationException::withMessages([
                    'assigned_employees' => __('tasks.validation.saudi_only'),
                ]);
            }
        }

        return [$scheduleType, $startDate, $endDate, $startTime, $endTime, $teamIds];
    }

    public static function normalizeDateString(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value), SupervisionShiftConflictService::timezone())->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array{start_date: string, end_date: string, days: int}>  $periods
     * @param  list<int>  $teamIds
     * @param  array<int, list<array<string, mixed>>>  $busyMap
     * @param  array<int, list<array<string, mixed>>>  $unverifiable
     * @return array{0: array<int, list<int>>, 1: array<int, list<array<string, mixed>>>}
     */
    private static function evaluatePeriodAvailability(
        array $periods,
        array $teamIds,
        string $startTime,
        string $endTime,
        array $busyMap,
        array $unverifiable,
        ?User $viewer,
    ): array {
        $timezone = SupervisionShiftConflictService::timezone();
        $candidates = [];
        $exclusions = [];

        foreach ($periods as $index => $period) {
            $intervals = SupervisionShiftConflictService::expandDailyIntervals(
                CarbonImmutable::parse($period['start_date'], $timezone),
                CarbonImmutable::parse($period['end_date'], $timezone),
                $startTime,
                $endTime
            );

            $available = [];
            $periodExclusions = [];

            foreach ($teamIds as $employeeId) {
                $exclusion = self::evaluateEmployeeForPeriod($employeeId, $intervals, $busyMap, $unverifiable, $viewer);
                if ($exclusion !== null) {
                    $periodExclusions[] = $exclusion;
                } else {
                    $available[] = $employeeId;
                }
            }

            $candidates[$index] = $available;
            $exclusions[$index] = $periodExclusions;
        }

        return [$candidates, $exclusions];
    }

    /**
     * @param  list<array{date: string, start: CarbonImmutable, end: CarbonImmutable}>  $intervals
     * @param  array<int, list<array<string, mixed>>>  $busyMap
     * @param  array<int, list<array<string, mixed>>>  $unverifiable
     * @return array<string, mixed>|null
     */
    private static function evaluateEmployeeForPeriod(
        int $employeeId,
        array $intervals,
        array $busyMap,
        array $unverifiable,
        ?User $viewer,
    ): ?array {
        if (! empty($unverifiable[$employeeId])) {
            $first = $unverifiable[$employeeId][0];

            return [
                'employee_id' => $employeeId,
                'reason' => 'legacy_missing_dates',
                'can_view' => (bool) ($first['can_view'] ?? false),
                'shift_id' => $first['shift_id'] ?? null,
                'title' => $first['title'] ?? null,
                'start_time' => null,
                'end_time' => null,
                'conservative_full_day' => false,
            ];
        }

        $conflict = SupervisionShiftConflictService::findFirstConflictForEmployee($employeeId, $intervals, $busyMap, $viewer);
        if ($conflict === null) {
            return null;
        }

        return [
            'employee_id' => $employeeId,
            'reason' => $conflict['conservative_full_day'] ? 'legacy_missing_times' : 'time_overlap',
            'can_view' => $conflict['can_view'],
            'shift_id' => $conflict['shift_id'],
            'title' => $conflict['title'],
            'start_time' => $conflict['start_time'],
            'end_time' => $conflict['end_time'],
            'conservative_full_day' => $conflict['conservative_full_day'],
        ];
    }

    /**
     * Coverage-first (MRV) balanced assignment: constrained periods are filled first,
     * picking the least-loaded eligible employee with randomized tie-breaking.
     *
     * @param  list<array{start_date: string, end_date: string, days: int}>  $periods
     * @param  list<int>  $teamIds
     * @param  array<int, list<int>>  $periodCandidates
     * @return array<int, ?int>
     */
    private static function assignBalancedPeriods(
        array $periods,
        array $teamIds,
        array $periodCandidates,
        ?int $randomSeed,
    ): array {
        $order = array_keys($periods);
        usort($order, fn (int $a, int $b): int => (count($periodCandidates[$a]) <=> count($periodCandidates[$b])) ?: ($a <=> $b));

        $assignedDays = array_fill_keys($teamIds, 0);
        $assignedPeriods = array_fill_keys($teamIds, 0);
        $chosen = [];
        $randomIndexPicker = self::createRandomPicker($randomSeed);

        foreach ($order as $periodIndex) {
            $available = $periodCandidates[$periodIndex];
            if ($available === []) {
                $chosen[$periodIndex] = null;

                continue;
            }

            $minDays = min(array_map(fn (int $id): int => $assignedDays[$id], $available));
            $leastDays = array_values(array_filter($available, fn (int $id): bool => $assignedDays[$id] === $minDays));
            $minPeriods = min(array_map(fn (int $id): int => $assignedPeriods[$id], $leastDays));
            $best = array_values(array_filter($leastDays, fn (int $id): bool => $assignedPeriods[$id] === $minPeriods));

            $selectedId = $best[$randomIndexPicker(count($best))];
            $chosen[$periodIndex] = $selectedId;
            $assignedDays[$selectedId] += $periods[$periodIndex]['days'];
            $assignedPeriods[$selectedId]++;
        }

        return $chosen;
    }

    /**
     * @param  list<array{start_date: string, end_date: string, days: int}>  $expectedPeriods
     * @param  list<array<string, mixed>>  $assignments
     * @param  list<int>  $teamIds
     * @return array{0: list<array{start_date: string, end_date: string, employee_id: ?int}>, 1: int}
     */
    private static function normalizeAssignmentRows(array $expectedPeriods, array $assignments, array $teamIds): array
    {
        if (count($assignments) !== count($expectedPeriods)) {
            throw ValidationException::withMessages([
                'schedule_assignments' => __('tasks.supervision_shifts.validation.schedule_structure_mismatch'),
            ]);
        }

        $teamMap = array_fill_keys($teamIds, true);
        $normalized = [];
        $uncoveredCount = 0;

        foreach ($expectedPeriods as $index => $expected) {
            $row = $assignments[$index] ?? null;
            if (! is_array($row)
                || self::normalizeDateString($row['start_date'] ?? null) !== $expected['start_date']
                || self::normalizeDateString($row['end_date'] ?? null) !== $expected['end_date']) {
                throw ValidationException::withMessages([
                    'schedule_assignments' => __('tasks.supervision_shifts.validation.schedule_structure_mismatch'),
                ]);
            }

            $rawEmployeeId = $row['employee_id'] ?? null;
            $employeeId = ($rawEmployeeId === null || $rawEmployeeId === '') ? null : (int) $rawEmployeeId;

            if ($employeeId !== null && ! isset($teamMap[$employeeId])) {
                throw ValidationException::withMessages([
                    'schedule_assignments' => __('tasks.supervision_shifts.validation.assigned_not_in_team'),
                ]);
            }

            if ($employeeId === null) {
                $uncoveredCount++;
            }

            $normalized[] = [
                'start_date' => $expected['start_date'],
                'end_date' => $expected['end_date'],
                'employee_id' => $employeeId,
            ];
        }

        return [$normalized, $uncoveredCount];
    }

    /**
     * @param  list<array{start_date: string, end_date: string, employee_id: ?int}>  $normalized
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, list<array<string, mixed>>>}
     */
    private static function detectAssignmentConflicts(
        array $normalized,
        CarbonImmutable $startDate,
        CarbonImmutable $endDate,
        string $startTime,
        string $endTime,
        ?User $viewer,
        ?int $ignoreShiftId,
        bool $forUpdate,
    ): array {
        $assignedIds = self::normalizeEmployeeIds(array_column($normalized, 'employee_id'));
        if ($assignedIds === []) {
            return [[], []];
        }

        $busyData = SupervisionShiftConflictService::loadBusySchedule(
            $assignedIds,
            $startDate,
            $endDate,
            $ignoreShiftId,
            $viewer,
            forUpdate: $forUpdate
        );

        $timezone = SupervisionShiftConflictService::timezone();
        $conflicts = [];

        foreach ($normalized as $index => $row) {
            $employeeId = $row['employee_id'];
            if ($employeeId === null) {
                continue;
            }

            $intervals = SupervisionShiftConflictService::expandDailyIntervals(
                CarbonImmutable::parse($row['start_date'], $timezone),
                CarbonImmutable::parse($row['end_date'], $timezone),
                $startTime,
                $endTime
            );

            $exclusion = self::evaluateEmployeeForPeriod($employeeId, $intervals, $busyData['busy'], $busyData['unverifiable'], $viewer);
            if ($exclusion !== null) {
                $conflicts[$index] = array_merge($exclusion, [
                    'start_date' => $row['start_date'],
                    'end_date' => $row['end_date'],
                ]);
            }
        }

        return [$conflicts, $busyData['unverifiable']];
    }

    /**
     * @return list<int>
     */
    private static function normalizeEmployeeIds(mixed $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', (array) $ids),
            fn (int $id): bool => $id > 0
        )));
    }

    /**
     * @return \Closure(int): int
     */
    private static function createRandomPicker(?int $seed): \Closure
    {
        if ($seed !== null) {
            $state = $seed & 0x7FFFFFFF;

            return function (int $count) use (&$state): int {
                if ($count <= 1) {
                    return 0;
                }
                $state = (int) (($state * 1103515245 + 12345) & 0x7FFFFFFF);

                return $state % $count;
            };
        }

        return static fn (int $count): int => $count <= 1 ? 0 : random_int(0, $count - 1);
    }
}
