<?php

namespace App\Services\Tasks\Supervision;

use App\Models\Employee;
use App\Models\SupervisionShift;
use App\Models\User;
use App\Services\CompanyFormService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SupervisionShiftPersistenceService
{
    /** @var list<string> */
    public const VALID_STATUSES = ['active', 'completed', 'suspended', 'cancelled'];

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function create(User $actor, array $payload): SupervisionShift
    {
        Gate::forUser($actor)->authorize('create', SupervisionShift::class);

        $normalized = self::prepareRotationPayload($payload);
        $lockIds = self::collectLockEmployeeIds(null, $normalized);

        return DB::transaction(function () use ($actor, $normalized, $lockIds): SupervisionShift {
            self::lockEmployees($lockIds);

            $validation = SupervisionShiftScheduleService::validateAssignments(
                $normalized,
                $normalized['schedule_assignments'],
                viewer: $actor,
                ignoreShiftId: null,
                forUpdate: true,
                checkConflicts: $normalized['status'] === 'active'
            );

            self::assertValidationPasses($validation, $normalized['confirm_uncovered']);

            $shift = SupervisionShift::create(array_merge(
                self::rotationAttributes($normalized, $validation['normalized_assignments']),
                ['created_by' => $actor->getKey()]
            ));

            $fresh = $shift->fresh() ?? $shift;
            DB::afterCommit(static fn () => SupervisionShiftNotificationService::notifyCreated($fresh, $actor));

            return $fresh;
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function update(User $actor, SupervisionShift $shift, array $payload): SupervisionShift
    {
        Gate::forUser($actor)->authorize('update', $shift);
        self::assertIsValidRotation($shift, 'schedule_type');

        $normalized = self::prepareRotationPayload($payload);
        $expectedVersion = is_string($payload['expected_version'] ?? null) ? trim($payload['expected_version']) : null;
        $lockIds = self::collectLockEmployeeIds($shift, $normalized);

        return DB::transaction(function () use ($actor, $shift, $normalized, $expectedVersion, $lockIds): SupervisionShift {
            self::lockEmployees($lockIds);

            /** @var SupervisionShift $locked */
            $locked = SupervisionShift::query()->whereKey($shift->getKey())->lockForUpdate()->firstOrFail();
            self::assertIsValidRotation($locked, 'schedule_type');
            self::assertVersionMatches($locked, $expectedVersion, 'schedule_assignments');

            $beforeSnapshot = self::snapshot($locked);

            $validation = SupervisionShiftScheduleService::validateAssignments(
                $normalized,
                $normalized['schedule_assignments'],
                viewer: $actor,
                ignoreShiftId: (int) $locked->getKey(),
                forUpdate: true,
                checkConflicts: $normalized['status'] === 'active'
            );

            self::assertValidationPasses($validation, $normalized['confirm_uncovered']);

            $locked->forceFill(self::rotationAttributes($normalized, $validation['normalized_assignments']))->save();

            $fresh = $locked->fresh() ?? $locked;
            DB::afterCommit(static fn () => SupervisionShiftNotificationService::notifyUpdated($beforeSnapshot, $fresh, $actor));

            return $fresh;
        });
    }

    /**
     * Update a legacy SupervisionShift record under the same employee-row locking protocol
     * without converting it to a rotation schedule.
     *
     * @param  array<string, mixed>  $data
     */
    public static function updateLegacy(User $actor, SupervisionShift $shift, array $data): SupervisionShift
    {
        Gate::forUser($actor)->authorize('update', $shift);

        if (! $shift->isLegacyRecord()) {
            throw ValidationException::withMessages([
                'schedule_type' => __('tasks.supervision_shifts.validation.mode_immutable'),
            ]);
        }

        if (empty($data['company_id']) && ! empty($data['supervisor_id'])) {
            $data['company_id'] = Employee::find($data['supervisor_id'])?->company_id;
        }

        $lockIds = self::collectLockEmployeeIds($shift, $data);

        return DB::transaction(function () use ($actor, $shift, $data, $lockIds): SupervisionShift {
            self::lockEmployees($lockIds);

            /** @var SupervisionShift $locked */
            $locked = SupervisionShift::query()->whereKey($shift->getKey())->lockForUpdate()->firstOrFail();
            unset($data['schedule_type'], $data['schedule_assignments']);

            self::validateLegacyShiftConflicts($actor, $locked, $data);

            $locked->update($data);

            return $locked->fresh() ?? $locked;
        });
    }

    /**
     * End legacy supervision responsibility for a supervisor under locks, strictly rejecting
     * new rotation schedules.
     *
     * @return array{revoked: bool, reason: string}
     */
    public static function endLegacySupervision(User $actor, SupervisionShift $record): array
    {
        if (! $record->isLegacyRecord()) {
            throw new AuthorizationException(__('tasks.supervision_shifts.validation.unauthorized_action'));
        }

        Gate::forUser($actor)->authorize('update', $record);

        if (! $actor->isSuperAdmin() && filled($record->company_id)) {
            $authorized = CompanyFormService::getAuthorizedCompanyIds($actor);
            if (! in_array((int) $record->company_id, $authorized, true)) {
                throw new AuthorizationException(__('tasks.supervision_shifts.validation.unauthorized_action'));
            }
        }

        $user = $record->supervisor?->user;
        if (! $user instanceof User) {
            return ['revoked' => false, 'reason' => 'no_user'];
        }

        $lockIds = self::collectLockEmployeeIds($record, null);

        return DB::transaction(function () use ($record, $user, $lockIds): array {
            self::lockEmployees($lockIds);

            SupervisionShift::query()
                ->legacyRecords()
                ->where('supervisor_id', $record->supervisor_id)
                ->when(
                    filled($record->company_id),
                    fn ($query) => $query->where('company_id', $record->company_id),
                    fn ($query) => $query->whereKey($record->getKey())
                )
                ->where('status', 'active')
                ->update(['status' => 'completed']);

            return EmployeePerformanceAccessService::revokeSupervisionPermission($user);
        });
    }

    public static function updateStatus(
        User $actor,
        SupervisionShift $shift,
        string $newStatus,
        ?string $expectedVersion = null,
    ): SupervisionShift {
        Gate::forUser($actor)->authorize('update', $shift);
        self::assertIsValidRotation($shift, 'status');

        if (! in_array($newStatus, self::VALID_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => __('tasks.supervision_shifts.validation.invalid_status'),
            ]);
        }

        $lockIds = self::collectLockEmployeeIds($shift, null);

        return DB::transaction(function () use ($actor, $shift, $newStatus, $expectedVersion, $lockIds): SupervisionShift {
            self::lockEmployees($lockIds);

            /** @var SupervisionShift $locked */
            $locked = SupervisionShift::query()->whereKey($shift->getKey())->lockForUpdate()->firstOrFail();
            self::assertVersionMatches($locked, $expectedVersion, 'status');

            if ($locked->status === $newStatus) {
                return $locked;
            }

            $beforeSnapshot = self::snapshot($locked);

            if ($newStatus === 'active') {
                $validation = SupervisionShiftScheduleService::validateAssignments(
                    [
                        'schedule_type' => $locked->schedule_type,
                        'start_date' => $locked->start_date?->toDateString(),
                        'end_date' => $locked->end_date?->toDateString(),
                        'start_time' => $locked->start_time,
                        'end_time' => $locked->end_time,
                        'assigned_employees' => $locked->assigned_employees ?? [],
                    ],
                    (array) ($locked->schedule_assignments ?? []),
                    viewer: $actor,
                    ignoreShiftId: (int) $locked->getKey(),
                    forUpdate: true,
                    checkConflicts: true
                );

                self::assertValidationPasses($validation, confirmUncovered: true);
            }

            $locked->status = $newStatus;
            $locked->save();

            $fresh = $locked->fresh() ?? $locked;
            DB::afterCommit(static fn () => SupervisionShiftNotificationService::notifyUpdated($beforeSnapshot, $fresh, $actor));

            return $fresh;
        });
    }

    public static function delete(User $actor, SupervisionShift $shift): void
    {
        Gate::forUser($actor)->authorize('delete', $shift);

        $lockIds = self::collectLockEmployeeIds($shift, null);

        DB::transaction(function () use ($actor, $shift, $lockIds): void {
            self::lockEmployees($lockIds);

            /** @var SupervisionShift|null $locked */
            $locked = SupervisionShift::query()->whereKey($shift->getKey())->lockForUpdate()->first();
            if (! $locked) {
                return;
            }

            $isRotation = $locked->isValidRotationSchedule();
            $isLegacy = $locked->isLegacyRecord();
            $beforeSnapshot = $isRotation ? self::snapshot($locked) : null;
            $legacySupervisorUser = $isLegacy ? $locked->supervisor?->user : null;

            $locked->delete();

            if ($isLegacy && $legacySupervisorUser instanceof User) {
                EmployeePerformanceAccessService::revokeSupervisionPermission($legacySupervisorUser);
            }

            if ($isRotation && $beforeSnapshot !== null) {
                DB::afterCommit(static fn () => SupervisionShiftNotificationService::notifyDeleted($beforeSnapshot, $actor));
            }
        });
    }

    /**
     * @param  Collection<int, SupervisionShift>  $shifts
     * @return array{deleted_count: int, legacy_deleted_count: int, rotation_deleted_count: int}
     */
    public static function deleteMany(User $actor, Collection $shifts): array
    {
        $counts = ['deleted_count' => 0, 'legacy_deleted_count' => 0, 'rotation_deleted_count' => 0];

        foreach ($shifts as $shift) {
            if (! Gate::forUser($actor)->allows('delete', $shift)) {
                throw new AuthorizationException(__('tasks.supervision_shifts.validation.unauthorized_action'));
            }

            $wasRotation = $shift->isValidRotationSchedule();
            self::delete($actor, $shift);
            $counts['deleted_count']++;
            $counts[$wasRotation ? 'rotation_deleted_count' : 'legacy_deleted_count']++;
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(SupervisionShift $shift): array
    {
        return [
            'id' => (int) $shift->getKey(),
            'title' => (string) ($shift->title ?? ''),
            'tasks' => (string) ($shift->tasks ?? ''),
            'schedule_type' => (string) ($shift->schedule_type ?? ''),
            'supervisor_id' => $shift->supervisor_id ? (int) $shift->supervisor_id : null,
            'assigned_employees' => array_values(array_map('intval', (array) ($shift->assigned_employees ?? []))),
            'schedule_assignments' => array_values((array) ($shift->schedule_assignments ?? [])),
            'start_date' => $shift->start_date?->toDateString(),
            'end_date' => $shift->end_date?->toDateString(),
            'start_time' => SupervisionShiftConflictService::normalizeTime($shift->start_time),
            'end_time' => SupervisionShiftConflictService::normalizeTime($shift->end_time),
            'status' => (string) $shift->status,
            'version' => $shift->scheduleVersionToken(),
        ];
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  list<array{start_date: string, end_date: string, employee_id: ?int}>  $assignments
     * @return array<string, mixed>
     */
    private static function rotationAttributes(array $normalized, array $assignments): array
    {
        return [
            'type' => 'shift',
            'schedule_type' => $normalized['schedule_type'],
            'company_id' => null,
            'task_id' => null,
            'supervisor_id' => $normalized['supervisor_id'],
            'title' => $normalized['title'],
            'tasks' => $normalized['tasks'],
            'assigned_employees' => $normalized['assigned_employees'],
            'schedule_assignments' => $assignments,
            'start_date' => $normalized['start_date'],
            'end_date' => $normalized['end_date'],
            'start_time' => $normalized['start_time'],
            'end_time' => $normalized['end_time'],
            'status' => $normalized['status'],
            'notes' => $normalized['notes'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function prepareRotationPayload(array $payload): array
    {
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            throw ValidationException::withMessages(['title' => __('tasks.supervision_shifts.validation.title_required')]);
        }

        $supervisorId = (int) ($payload['supervisor_id'] ?? 0);
        if ($supervisorId <= 0) {
            throw ValidationException::withMessages(['supervisor_id' => __('tasks.supervision_shifts.validation.supervisor_required')]);
        }

        if (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee(Employee::with('user')->find($supervisorId))) {
            throw ValidationException::withMessages(['supervisor_id' => __('tasks.supervision_shifts.validation.rotation_supervisor_ineligible')]);
        }

        $status = (string) ($payload['status'] ?? 'active');
        if (! in_array($status, self::VALID_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => __('tasks.supervision_shifts.validation.invalid_status')]);
        }

        [$scheduleType, $startDate, $endDate, $startTime, $endTime, $teamIds] = SupervisionShiftScheduleService::validateScheduleInputs($payload);

        $assignments = $payload['schedule_assignments'] ?? null;
        if (! is_array($assignments) || $assignments === []) {
            throw ValidationException::withMessages(['schedule_assignments' => __('tasks.supervision_shifts.validation.schedule_preview_required')]);
        }

        $previewFingerprint = is_string($payload['preview_fingerprint'] ?? null) ? $payload['preview_fingerprint'] : '';
        if ($previewFingerprint !== '') {
            $current = SupervisionShiftScheduleService::inputFingerprint([
                'schedule_type' => $scheduleType,
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'start_time' => $startTime,
                'end_time' => $endTime,
                'assigned_employees' => $teamIds,
            ]);

            if (! hash_equals($current, $previewFingerprint)) {
                throw ValidationException::withMessages(['schedule_assignments' => __('tasks.supervision_shifts.validation.preview_stale')]);
            }
        }

        return [
            'title' => $title,
            'tasks' => isset($payload['tasks']) ? trim((string) $payload['tasks']) : null,
            'notes' => isset($payload['notes']) ? trim((string) $payload['notes']) : null,
            'supervisor_id' => $supervisorId,
            'schedule_type' => $scheduleType,
            'start_date' => $startDate->toDateString(),
            'end_date' => $endDate->toDateString(),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'assigned_employees' => $teamIds,
            'schedule_assignments' => array_values($assignments),
            'status' => $status,
            'confirm_uncovered' => (bool) ($payload['confirm_uncovered'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return list<int>
     */
    private static function collectLockEmployeeIds(?SupervisionShift $existing, ?array $payload): array
    {
        $sources = array_filter([
            $existing !== null ? [
                'supervisor_id' => $existing->supervisor_id,
                'assigned_employees' => $existing->assigned_employees ?? [],
                'schedule_assignments' => $existing->schedule_assignments ?? [],
            ] : null,
            $payload,
        ]);

        $ids = [];
        foreach ($sources as $source) {
            if (! empty($source['supervisor_id'])) {
                $ids[(int) $source['supervisor_id']] = (int) $source['supervisor_id'];
            }
            foreach ((array) ($source['assigned_employees'] ?? []) as $id) {
                if ((int) $id > 0) {
                    $ids[(int) $id] = (int) $id;
                }
            }
            foreach ((array) ($source['schedule_assignments'] ?? []) as $row) {
                if (! empty($row['employee_id'])) {
                    $ids[(int) $row['employee_id']] = (int) $row['employee_id'];
                }
            }
        }

        $sorted = array_values($ids);
        sort($sorted);

        return $sorted;
    }

    /**
     * @param  list<int>  $employeeIds
     */
    private static function lockEmployees(array $employeeIds): void
    {
        if ($employeeIds === []) {
            return;
        }

        Employee::query()->whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private static function assertIsValidRotation(SupervisionShift $shift, string $field): void
    {
        if (! $shift->isValidRotationSchedule()) {
            throw ValidationException::withMessages([
                $field => __('tasks.supervision_shifts.validation.mode_immutable'),
            ]);
        }
    }

    private static function assertVersionMatches(SupervisionShift $shift, ?string $expectedVersion, string $field): void
    {
        if ($expectedVersion === null || $expectedVersion === '' || ! hash_equals($shift->scheduleVersionToken(), $expectedVersion)) {
            throw ValidationException::withMessages([
                $field => __('tasks.supervision_shifts.validation.stale_version'),
            ]);
        }
    }

    /**
     * Enforce conflict verification when updating an active legacy shift so a legacy edit
     * cannot introduce an overlap with active rotation schedules or other active shifts.
     *
     * @param  array<string, mixed>  $data
     */
    private static function validateLegacyShiftConflicts(User $actor, SupervisionShift $locked, array $data): void
    {
        $effectiveType = array_key_exists('type', $data) ? (string) ($data['type'] ?? '') : (string) $locked->type;
        $effectiveStatus = array_key_exists('status', $data) ? (string) ($data['status'] ?? '') : (string) $locked->status;

        if ($effectiveType !== 'shift' || $effectiveStatus !== 'active') {
            return;
        }

        $rawStartDate = array_key_exists('start_date', $data) ? $data['start_date'] : $locked->start_date;
        $rawEndDate = array_key_exists('end_date', $data) ? $data['end_date'] : $locked->end_date;
        $effectiveStartDate = SupervisionShiftScheduleService::normalizeDateString($rawStartDate);
        $effectiveEndDate = SupervisionShiftScheduleService::normalizeDateString($rawEndDate);
        if ($effectiveStartDate === null || $effectiveEndDate === null || $effectiveStartDate > $effectiveEndDate) {
            return;
        }

        $involvedIds = self::collectLockEmployeeIds(null, [
            'supervisor_id' => array_key_exists('supervisor_id', $data) ? $data['supervisor_id'] : $locked->supervisor_id,
            'assigned_employees' => array_key_exists('assigned_employees', $data)
                ? ($data['assigned_employees'] ?? [])
                : ($locked->assigned_employees ?? []),
        ]);

        if ($involvedIds === []) {
            return;
        }

        $timezone = SupervisionShiftConflictService::timezone();
        $startDate = CarbonImmutable::parse($effectiveStartDate, $timezone)->startOfDay();
        $endDate = CarbonImmutable::parse($effectiveEndDate, $timezone)->startOfDay();

        $busyData = SupervisionShiftConflictService::loadBusySchedule(
            $involvedIds,
            $startDate,
            $endDate,
            ignoreShiftId: (int) $locked->getKey(),
            viewer: $actor,
            forUpdate: true
        );

        if (! empty($busyData['unverifiable'])) {
            throw ValidationException::withMessages([
                'assigned_employees' => __('tasks.supervision_shifts.validation.unverifiable_legacy_conflict'),
            ]);
        }

        $rawStartTime = array_key_exists('start_time', $data) ? $data['start_time'] : $locked->start_time;
        $rawEndTime = array_key_exists('end_time', $data) ? $data['end_time'] : $locked->end_time;
        $startTime = SupervisionShiftConflictService::normalizeTime($rawStartTime);
        $endTime = SupervisionShiftConflictService::normalizeTime($rawEndTime);
        $hasValidTimes = $startTime !== null && $endTime !== null && $startTime !== $endTime;

        $candidateIntervals = [];
        if ($hasValidTimes) {
            $candidateIntervals = SupervisionShiftConflictService::expandDailyIntervals($startDate, $endDate, $startTime, $endTime);
        } else {
            $cursor = $startDate;
            while ($cursor->lte($endDate)) {
                $candidateIntervals[] = [
                    'date' => $cursor->toDateString(),
                    'start' => $cursor,
                    'end' => $cursor->addDay(),
                ];
                $cursor = $cursor->addDay();
            }
        }

        foreach ($involvedIds as $employeeId) {
            $conflict = SupervisionShiftConflictService::findFirstConflictForEmployee(
                $employeeId,
                $candidateIntervals,
                $busyData['busy'],
                $actor
            );

            if ($conflict !== null) {
                throw ValidationException::withMessages([
                    'assigned_employees' => __('tasks.supervision_shifts.validation.conflicts_detected'),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validation
     */
    private static function assertValidationPasses(array $validation, bool $confirmUncovered): void
    {
        if (! empty($validation['unverifiable_conflicts'])) {
            throw ValidationException::withMessages([
                'schedule_assignments' => __('tasks.supervision_shifts.validation.unverifiable_legacy_conflict'),
            ]);
        }

        if (! empty($validation['conflicts'])) {
            throw ValidationException::withMessages([
                'schedule_assignments' => __('tasks.supervision_shifts.validation.conflicts_detected'),
            ]);
        }

        if (($validation['uncovered_count'] ?? 0) > 0 && ! $confirmUncovered) {
            throw ValidationException::withMessages([
                'confirm_uncovered' => __('tasks.supervision_shifts.validation.uncovered_confirmation_required', [
                    'count' => (int) $validation['uncovered_count'],
                ]),
            ]);
        }
    }
}
