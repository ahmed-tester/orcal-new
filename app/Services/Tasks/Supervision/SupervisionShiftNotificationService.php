<?php

namespace App\Services\Tasks\Supervision;

use App\Models\Employee;
use App\Models\SupervisionShift;
use App\Models\User;
use App\Notifications\SupervisionShiftScheduleNotification;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;

class SupervisionShiftNotificationService
{
    public const ROUTING_MODE = 'supervision_shift_targeted';

    private const INACTIVE_STATUSES = ['cancelled', 'completed', 'suspended'];

    public static function alreadyDelivered(int $userId, string $dedupKey): bool
    {
        if ($userId <= 0 || $dedupKey === '') {
            return false;
        }

        return DatabaseNotification::query()
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $userId)
            ->where('dedup_key_hash', hash('sha256', $dedupKey))
            ->exists();
    }

    /**
     * Compute a recipient-scoped digest so queued delivery validates whether THIS
     * recipient's actual assignment still matches the live record, without dropping
     * valid notifications when an unrelated team member's shift is edited.
     */
    public static function recipientDigest(SupervisionShift $shift, int $employeeId, string $role): string
    {
        $assignmentsByEmployee = self::groupAssignmentsByEmployee((array) ($shift->schedule_assignments ?? []));
        $ownPeriods = $assignmentsByEmployee[$employeeId] ?? [];

        $payload = match ($role) {
            'member' => [
                'role' => 'member',
                'title' => (string) $shift->title,
                'tasks' => (string) ($shift->tasks ?? ''),
                'start_time' => SupervisionShiftConflictService::normalizeTime($shift->start_time),
                'end_time' => SupervisionShiftConflictService::normalizeTime($shift->end_time),
                'status' => (string) $shift->status,
                'periods' => $ownPeriods,
            ],
            'supervisor' => [
                'role' => 'supervisor',
                'supervisor_id' => (int) $shift->supervisor_id,
                'title' => (string) $shift->title,
                'tasks' => (string) ($shift->tasks ?? ''),
                'start_date' => $shift->start_date?->toDateString(),
                'end_date' => $shift->end_date?->toDateString(),
                'start_time' => SupervisionShiftConflictService::normalizeTime($shift->start_time),
                'end_time' => SupervisionShiftConflictService::normalizeTime($shift->end_time),
                'status' => (string) $shift->status,
                'team' => array_values(array_map('intval', (array) ($shift->assigned_employees ?? []))),
                'coverage' => self::coverageCounts((array) ($shift->schedule_assignments ?? [])),
                'periods' => $ownPeriods,
            ],
            'removed_member' => [
                'role' => 'removed_member',
                'still_removed' => $ownPeriods === [],
            ],
            'removed_supervisor' => [
                'role' => 'removed_supervisor',
                'still_removed' => (int) $shift->supervisor_id !== $employeeId,
            ],
            'status' => [
                'role' => 'status',
                'title' => (string) $shift->title,
                'start_date' => $shift->start_date?->toDateString(),
                'end_date' => $shift->end_date?->toDateString(),
                'status' => (string) $shift->status,
            ],
            default => ['version' => $shift->scheduleVersionToken()],
        };

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    public static function notifyCreated(SupervisionShift $shift, User $actor): void
    {
        if (! $shift->isValidRotationSchedule()) {
            return;
        }

        $version = $shift->scheduleVersionToken();
        $assignmentsByEmployee = self::groupAssignmentsByEmployee((array) ($shift->schedule_assignments ?? []));
        $supervisorEmployeeId = $shift->supervisor_id ? (int) $shift->supervisor_id : null;
        $usersByEmployeeId = self::resolveActiveUsersByEmployeeId(array_merge(
            $supervisorEmployeeId ? [$supervisorEmployeeId] : [],
            array_keys($assignmentsByEmployee)
        ));

        $sentUserIds = [];

        if ($supervisorEmployeeId !== null && isset($usersByEmployeeId[$supervisorEmployeeId])) {
            $supervisorUser = $usersByEmployeeId[$supervisorEmployeeId];
            $ownPeriods = $assignmentsByEmployee[$supervisorEmployeeId] ?? [];
            [$covered, $total] = self::coverageCounts((array) ($shift->schedule_assignments ?? []));

            self::sendTargeted(
                user: $supervisorUser,
                employeeId: $supervisorEmployeeId,
                recipientRole: 'supervisor',
                recipientDigest: self::recipientDigest($shift, $supervisorEmployeeId, 'supervisor'),
                shiftId: (int) $shift->getKey(),
                eventKey: 'SupervisionShiftScheduleCreated',
                scheduleEvent: 'created',
                expectedVersion: $version,
                dedupKey: self::buildDedupKey('created', (int) $shift->getKey(), $version, (int) $supervisorUser->getKey()),
                title: __('tasks.supervision_shifts.notifications.created_supervisor_title', ['title' => $shift->title]),
                body: __($ownPeriods !== []
                    ? 'tasks.supervision_shifts.notifications.created_supervisor_and_member_body'
                    : 'tasks.supervision_shifts.notifications.created_supervisor_body', [
                        'title' => $shift->title,
                        'start_date' => $shift->start_date?->format('Y/m/d') ?? '-',
                        'end_date' => $shift->end_date?->format('Y/m/d') ?? '-',
                        'hours' => self::formatHours($shift->start_time, $shift->end_time),
                        'team_count' => count((array) ($shift->assigned_employees ?? [])),
                        'covered' => $covered,
                        'total' => $total,
                        'periods' => self::formatPeriodsSummary($ownPeriods),
                    ]),
                icon: 'heroicon-o-calendar-days',
                color: 'info',
            );
            $sentUserIds[(int) $supervisorUser->getKey()] = true;
        }

        foreach ($assignmentsByEmployee as $employeeId => $periods) {
            self::notifyMemberAssignment(
                $shift,
                $version,
                'created',
                $employeeId,
                $usersByEmployeeId[$employeeId] ?? null,
                $periods,
                $sentUserIds
            );
        }
    }

    /**
     * @param  array<string, mixed>  $beforeSnapshot
     */
    public static function notifyUpdated(array $beforeSnapshot, SupervisionShift $afterShift, User $actor): void
    {
        if (! $afterShift->isValidRotationSchedule()) {
            return;
        }

        $afterSnapshot = SupervisionShiftPersistenceService::snapshot($afterShift);
        if (self::snapshotsAreIdentical($beforeSnapshot, $afterSnapshot)) {
            return;
        }

        $version = $afterShift->scheduleVersionToken();
        $previousAssignmentsByEmployee = self::groupAssignmentsByEmployee((array) ($beforeSnapshot['schedule_assignments'] ?? []));
        $currentAssignmentsByEmployee = self::groupAssignmentsByEmployee((array) ($afterSnapshot['schedule_assignments'] ?? []));
        $previousSupervisorId = ! empty($beforeSnapshot['supervisor_id']) ? (int) $beforeSnapshot['supervisor_id'] : null;
        $currentSupervisorId = $afterShift->supervisor_id ? (int) $afterShift->supervisor_id : null;

        $usersByEmployeeId = self::resolveActiveUsersByEmployeeId(array_merge(
            $previousSupervisorId ? [$previousSupervisorId] : [],
            $currentSupervisorId ? [$currentSupervisorId] : [],
            array_keys($previousAssignmentsByEmployee),
            array_keys($currentAssignmentsByEmployee)
        ));

        $statusBecameInactive = ($beforeSnapshot['status'] ?? null) !== $afterShift->status
            && in_array($afterShift->status, self::INACTIVE_STATUSES, true);

        if ($statusBecameInactive) {
            self::notifyStatusChange($afterShift, $version, $usersByEmployeeId);

            return;
        }

        $sentUserIds = [];
        $metadataChanged = self::metadataChanged($beforeSnapshot, $afterSnapshot);

        self::notifySupervisorChanges(
            $afterShift,
            $version,
            $previousSupervisorId,
            $currentSupervisorId,
            $currentAssignmentsByEmployee,
            $usersByEmployeeId,
            $sentUserIds
        );
        self::notifyMemberChanges(
            $afterShift,
            $version,
            $previousAssignmentsByEmployee,
            $currentAssignmentsByEmployee,
            $metadataChanged,
            $usersByEmployeeId,
            $sentUserIds
        );
    }

    /**
     * @param  array<string, mixed>  $beforeSnapshot
     */
    public static function notifyDeleted(array $beforeSnapshot, User $actor): void
    {
        $shiftId = (int) ($beforeSnapshot['id'] ?? 0);
        if ($shiftId <= 0) {
            return;
        }

        $version = (string) ($beforeSnapshot['version'] ?? '');
        $previousAssignmentsByEmployee = self::groupAssignmentsByEmployee((array) ($beforeSnapshot['schedule_assignments'] ?? []));
        $supervisorEmployeeId = ! empty($beforeSnapshot['supervisor_id']) ? (int) $beforeSnapshot['supervisor_id'] : null;

        $usersByEmployeeId = self::resolveActiveUsersByEmployeeId(array_merge(
            $supervisorEmployeeId ? [$supervisorEmployeeId] : [],
            array_keys($previousAssignmentsByEmployee)
        ));

        $sentUserIds = [];
        foreach ($usersByEmployeeId as $employeeId => $user) {
            if (isset($sentUserIds[(int) $user->getKey()])) {
                continue;
            }

            self::sendTargeted(
                user: $user,
                employeeId: $employeeId,
                recipientRole: 'deleted',
                recipientDigest: '',
                shiftId: $shiftId,
                eventKey: 'SupervisionShiftScheduleDeleted',
                scheduleEvent: 'deleted',
                expectedVersion: $version,
                dedupKey: self::buildDedupKey('deleted', $shiftId, $version, (int) $user->getKey()),
                title: __('tasks.supervision_shifts.notifications.deleted_title', ['title' => (string) ($beforeSnapshot['title'] ?? '')]),
                body: __('tasks.supervision_shifts.notifications.deleted_body', [
                    'title' => (string) ($beforeSnapshot['title'] ?? ''),
                    'start_date' => (string) ($beforeSnapshot['start_date'] ?? '-'),
                    'end_date' => (string) ($beforeSnapshot['end_date'] ?? '-'),
                ]),
                icon: 'heroicon-o-trash',
                color: 'danger',
            );
            $sentUserIds[(int) $user->getKey()] = true;
        }
    }

    /**
     * @param  array<int, User>  $usersByEmployeeId
     */
    private static function notifyStatusChange(SupervisionShift $shift, string $version, array $usersByEmployeeId): void
    {
        $statusLabel = __('tasks.supervision_shifts.statuses.'.$shift->status);
        $sentUserIds = [];

        foreach ($usersByEmployeeId as $employeeId => $user) {
            if (isset($sentUserIds[(int) $user->getKey()])) {
                continue;
            }

            self::sendTargeted(
                user: $user,
                employeeId: $employeeId,
                recipientRole: 'status',
                recipientDigest: self::recipientDigest($shift, $employeeId, 'status'),
                shiftId: (int) $shift->getKey(),
                eventKey: 'SupervisionShiftScheduleStatusChanged',
                scheduleEvent: (string) $shift->status,
                expectedVersion: $version,
                dedupKey: self::buildDedupKey('status_'.$shift->status, (int) $shift->getKey(), $version, (int) $user->getKey()),
                title: __('tasks.supervision_shifts.notifications.status_changed_title', [
                    'title' => $shift->title,
                    'status' => $statusLabel,
                ]),
                body: __('tasks.supervision_shifts.notifications.status_changed_body', [
                    'title' => $shift->title,
                    'status' => $statusLabel,
                    'start_date' => $shift->start_date?->format('Y/m/d') ?? '-',
                    'end_date' => $shift->end_date?->format('Y/m/d') ?? '-',
                ]),
                icon: 'heroicon-o-exclamation-circle',
                color: $shift->status === 'cancelled' ? 'danger' : 'warning',
            );
            $sentUserIds[(int) $user->getKey()] = true;
        }
    }

    /**
     * @param  array<int, list<array{start_date: string, end_date: string}>>  $currentAssignmentsByEmployee
     * @param  array<int, User>  $usersByEmployeeId
     * @param  array<int, true>  $sentUserIds
     */
    private static function notifySupervisorChanges(
        SupervisionShift $shift,
        string $version,
        ?int $previousSupervisorId,
        ?int $currentSupervisorId,
        array $currentAssignmentsByEmployee,
        array $usersByEmployeeId,
        array &$sentUserIds,
    ): void {
        if ($previousSupervisorId !== null && $previousSupervisorId !== $currentSupervisorId && isset($usersByEmployeeId[$previousSupervisorId])) {
            $previousSupervisorUser = $usersByEmployeeId[$previousSupervisorId];
            self::sendTargeted(
                user: $previousSupervisorUser,
                employeeId: $previousSupervisorId,
                recipientRole: 'removed_supervisor',
                recipientDigest: self::recipientDigest($shift, $previousSupervisorId, 'removed_supervisor'),
                shiftId: (int) $shift->getKey(),
                eventKey: 'SupervisionShiftScheduleRemoved',
                scheduleEvent: 'removed',
                expectedVersion: $version,
                dedupKey: self::buildDedupKey('removed_sup', (int) $shift->getKey(), $version, (int) $previousSupervisorUser->getKey()),
                title: __('tasks.supervision_shifts.notifications.removed_title', ['title' => $shift->title]),
                body: __('tasks.supervision_shifts.notifications.removed_supervisor_body', ['title' => $shift->title]),
                icon: 'heroicon-o-x-circle',
                color: 'warning',
            );
            $sentUserIds[(int) $previousSupervisorUser->getKey()] = true;
        }

        if ($currentSupervisorId === null || ! isset($usersByEmployeeId[$currentSupervisorId])) {
            return;
        }

        $supervisorUser = $usersByEmployeeId[$currentSupervisorId];
        if (isset($sentUserIds[(int) $supervisorUser->getKey()])) {
            return;
        }

        [$covered, $total] = self::coverageCounts((array) ($shift->schedule_assignments ?? []));
        $ownPeriods = $currentAssignmentsByEmployee[$currentSupervisorId] ?? [];

        self::sendTargeted(
            user: $supervisorUser,
            employeeId: $currentSupervisorId,
            recipientRole: 'supervisor',
            recipientDigest: self::recipientDigest($shift, $currentSupervisorId, 'supervisor'),
            shiftId: (int) $shift->getKey(),
            eventKey: 'SupervisionShiftScheduleUpdated',
            scheduleEvent: 'updated',
            expectedVersion: $version,
            dedupKey: self::buildDedupKey('updated_sup', (int) $shift->getKey(), $version, (int) $supervisorUser->getKey()),
            title: __('tasks.supervision_shifts.notifications.updated_supervisor_title', ['title' => $shift->title]),
            body: __($ownPeriods !== []
                ? 'tasks.supervision_shifts.notifications.updated_supervisor_and_member_body'
                : 'tasks.supervision_shifts.notifications.updated_supervisor_body', [
                    'title' => $shift->title,
                    'start_date' => $shift->start_date?->format('Y/m/d') ?? '-',
                    'end_date' => $shift->end_date?->format('Y/m/d') ?? '-',
                    'hours' => self::formatHours($shift->start_time, $shift->end_time),
                    'covered' => $covered,
                    'total' => $total,
                    'periods' => self::formatPeriodsSummary($ownPeriods),
                ]),
            icon: 'heroicon-o-arrow-path',
            color: 'info',
        );
        $sentUserIds[(int) $supervisorUser->getKey()] = true;
    }

    /**
     * @param  array<int, list<array{start_date: string, end_date: string}>>  $previousAssignmentsByEmployee
     * @param  array<int, list<array{start_date: string, end_date: string}>>  $currentAssignmentsByEmployee
     * @param  array<int, User>  $usersByEmployeeId
     * @param  array<int, true>  $sentUserIds
     */
    private static function notifyMemberChanges(
        SupervisionShift $shift,
        string $version,
        array $previousAssignmentsByEmployee,
        array $currentAssignmentsByEmployee,
        bool $metadataChanged,
        array $usersByEmployeeId,
        array &$sentUserIds,
    ): void {
        $memberEmployeeIds = array_values(array_unique(array_merge(
            array_keys($previousAssignmentsByEmployee),
            array_keys($currentAssignmentsByEmployee)
        )));

        foreach ($memberEmployeeIds as $employeeId) {
            $user = $usersByEmployeeId[$employeeId] ?? null;
            if (! $user instanceof User || isset($sentUserIds[(int) $user->getKey()])) {
                continue;
            }

            $beforePeriods = $previousAssignmentsByEmployee[$employeeId] ?? [];
            $afterPeriods = $currentAssignmentsByEmployee[$employeeId] ?? [];

            if ($beforePeriods !== [] && $afterPeriods === []) {
                self::sendTargeted(
                    user: $user,
                    employeeId: $employeeId,
                    recipientRole: 'removed_member',
                    recipientDigest: self::recipientDigest($shift, $employeeId, 'removed_member'),
                    shiftId: (int) $shift->getKey(),
                    eventKey: 'SupervisionShiftScheduleRemoved',
                    scheduleEvent: 'removed',
                    expectedVersion: $version,
                    dedupKey: self::buildDedupKey('removed_member', (int) $shift->getKey(), $version, (int) $user->getKey()),
                    title: __('tasks.supervision_shifts.notifications.removed_title', ['title' => $shift->title]),
                    body: __('tasks.supervision_shifts.notifications.removed_member_body', ['title' => $shift->title]),
                    icon: 'heroicon-o-x-circle',
                    color: 'warning',
                );
                $sentUserIds[(int) $user->getKey()] = true;

                continue;
            }

            if ($afterPeriods !== [] && ($beforePeriods !== $afterPeriods || $metadataChanged)) {
                self::notifyMemberAssignment($shift, $version, 'updated', $employeeId, $user, $afterPeriods, $sentUserIds);
            }
        }
    }

    /**
     * @param  list<array{start_date: string, end_date: string}>  $periods
     * @param  array<int, true>  $sentUserIds
     */
    private static function notifyMemberAssignment(
        SupervisionShift $shift,
        string $version,
        string $mode,
        int $employeeId,
        ?User $user,
        array $periods,
        array &$sentUserIds,
    ): void {
        if (! $user instanceof User || isset($sentUserIds[(int) $user->getKey()])) {
            return;
        }

        $isCreate = $mode === 'created';
        self::sendTargeted(
            user: $user,
            employeeId: $employeeId,
            recipientRole: 'member',
            recipientDigest: self::recipientDigest($shift, $employeeId, 'member'),
            shiftId: (int) $shift->getKey(),
            eventKey: $isCreate ? 'SupervisionShiftScheduleCreated' : 'SupervisionShiftScheduleUpdated',
            scheduleEvent: $mode,
            expectedVersion: $version,
            dedupKey: self::buildDedupKey($isCreate ? 'created' : 'updated_member', (int) $shift->getKey(), $version, (int) $user->getKey()),
            title: __($isCreate
                ? 'tasks.supervision_shifts.notifications.created_member_title'
                : 'tasks.supervision_shifts.notifications.updated_member_title', ['title' => $shift->title]),
            body: __($isCreate
                ? 'tasks.supervision_shifts.notifications.created_member_body'
                : 'tasks.supervision_shifts.notifications.updated_member_body', [
                    'title' => $shift->title,
                    'hours' => self::formatHours($shift->start_time, $shift->end_time),
                    'count' => count($periods),
                    'periods' => self::formatPeriodsSummary($periods),
                    'tasks' => self::formatTasksSnippet($shift->tasks),
                ]),
            icon: 'heroicon-o-clock',
            color: 'primary',
        );
        $sentUserIds[(int) $user->getKey()] = true;
    }

    private static function sendTargeted(
        User $user,
        int $employeeId,
        string $recipientRole,
        string $recipientDigest,
        int $shiftId,
        string $eventKey,
        string $scheduleEvent,
        string $expectedVersion,
        string $dedupKey,
        string $title,
        string $body,
        string $icon,
        string $color,
    ): void {
        Notification::send($user, new SupervisionShiftScheduleNotification(
            eventKey: $eventKey,
            customMessage: $body,
            customTitle: $title,
            actionUrl: null,
            recordType: SupervisionShift::class,
            recordId: $shiftId,
            icon: $icon,
            color: $color,
            context: [
                'routing_mode' => self::ROUTING_MODE,
                'schedule_event' => $scheduleEvent,
                'expected_user_id' => (int) $user->getKey(),
                'expected_employee_id' => $employeeId,
                'recipient_role' => $recipientRole,
                'expected_recipient_digest' => $recipientDigest,
                'expected_version' => $expectedVersion,
                'dedup_key' => $dedupKey,
            ],
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $assignments
     * @return array{0: int, 1: int}
     */
    private static function coverageCounts(array $assignments): array
    {
        $total = count($assignments);
        $covered = count(array_filter($assignments, fn (array $row): bool => ! empty($row['employee_id'])));

        return [$covered, $total];
    }

    /**
     * @param  list<array<string, mixed>>  $assignments
     * @return array<int, list<array{start_date: string, end_date: string}>>
     */
    private static function groupAssignmentsByEmployee(array $assignments): array
    {
        $grouped = [];
        foreach ($assignments as $row) {
            $employeeId = (int) ($row['employee_id'] ?? 0);
            if ($employeeId <= 0) {
                continue;
            }

            $grouped[$employeeId][] = [
                'start_date' => (string) ($row['start_date'] ?? ''),
                'end_date' => (string) ($row['end_date'] ?? ''),
            ];
        }

        return $grouped;
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, User>
     */
    private static function resolveActiveUsersByEmployeeId(array $employeeIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if ($uniqueIds === []) {
            return [];
        }

        $result = [];
        foreach (Employee::query()->whereIn('id', $uniqueIds)->with('user')->get() as $employee) {
            if ($employee->user instanceof User && $employee->user->status === 'active') {
                $result[(int) $employee->getKey()] = $employee->user;
            }
        }

        return $result;
    }

    /**
     * Compact consecutive dates into readable ranges while including ALL assigned
     * periods (no silent truncation) so employees without screen permissions always
     * see every single day/period they are scheduled for.
     *
     * @param  list<array{start_date: string, end_date: string}>  $periods
     */
    public static function formatPeriodsSummary(array $periods): string
    {
        if ($periods === []) {
            return '-';
        }

        usort($periods, fn (array $a, array $b): int => strcmp($a['start_date'], $b['start_date']));

        $merged = [];
        foreach ($periods as $period) {
            if ($merged === []) {
                $merged[] = $period;

                continue;
            }

            $lastIndex = count($merged) - 1;
            $previousEnd = CarbonImmutable::parse($merged[$lastIndex]['end_date']);
            $currentStart = CarbonImmutable::parse($period['start_date']);

            if ($currentStart->lte($previousEnd->addDay())) {
                if ($period['end_date'] > $merged[$lastIndex]['end_date']) {
                    $merged[$lastIndex]['end_date'] = $period['end_date'];
                }
            } else {
                $merged[] = $period;
            }
        }

        $formatted = array_map(
            fn (array $range): string => $range['start_date'] === $range['end_date']
                ? $range['start_date']
                : "{$range['start_date']} - {$range['end_date']}",
            $merged
        );

        return implode(', ', $formatted);
    }

    private static function formatHours(?string $startTime, ?string $endTime): string
    {
        $start = SupervisionShiftConflictService::normalizeTime($startTime) ?? '-';
        $end = SupervisionShiftConflictService::normalizeTime($endTime) ?? '-';

        return "{$start} - {$end}";
    }

    private static function formatTasksSnippet(?string $tasks): string
    {
        $clean = trim((string) ($tasks ?? ''));
        if ($clean === '') {
            return '-';
        }

        return mb_strlen($clean) > 120 ? mb_substr($clean, 0, 117).'...' : $clean;
    }

    private static function buildDedupKey(string $action, int $shiftId, string $version, int $userId): string
    {
        return "supervision_shift:{$action}:{$shiftId}:{$version}:{$userId}";
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function metadataChanged(array $before, array $after): bool
    {
        foreach (['title', 'tasks', 'start_date', 'end_date', 'start_time', 'end_time', 'status'] as $key) {
            if (($before[$key] ?? '') !== ($after[$key] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private static function snapshotsAreIdentical(array $before, array $after): bool
    {
        foreach (['title', 'tasks', 'schedule_type', 'supervisor_id', 'assigned_employees', 'schedule_assignments', 'start_date', 'end_date', 'start_time', 'end_time', 'status'] as $key) {
            if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }
}
