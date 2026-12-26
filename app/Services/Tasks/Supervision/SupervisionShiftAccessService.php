<?php

namespace App\Services\Tasks\Supervision;

use App\Models\Employee;
use App\Models\SupervisionShift;
use App\Models\User;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyAuthorizationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SupervisionShiftAccessService
{
    public const PERMISSION_VIEW = 'view_any_supervision_shift';

    public const PERMISSION_CREATE = 'create_supervision_shift';

    public const PERMISSION_UPDATE = 'update_supervision_shift';

    public const PERMISSION_DELETE = 'delete_supervision_shift';

    /**
     * General rotation schedule access:
     * - Super Admin: always allowed.
     * - Active non-branch-restricted user with explicit permission: allowed.
     * - Owners receive NO automatic access by ownership alone; they must hold
     *   the explicit permission and have no single-branch restriction.
     */
    public static function canManageGeneralSchedules(?User $user, string $permission): bool
    {
        if (! $user || $user->status !== 'active') {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $isBranchRestricted = $user->branch_id !== null && ! $user->canAccessAllBranches();
        if ($isBranchRestricted) {
            return false;
        }

        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, $permission);
    }

    public static function canViewAny(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if (self::canManageGeneralSchedules($user, self::PERMISSION_VIEW)) {
            return true;
        }

        return app(CompanyAuthorizationService::class)
            ->canAccessAnyCompanyFor($user, self::PERMISSION_VIEW, delegatedByPolicy: true);
    }

    public static function canCreate(?User $user): bool
    {
        return self::canManageGeneralSchedules($user, self::PERMISSION_CREATE);
    }

    public static function canViewRecord(?User $user, SupervisionShift $record): bool
    {
        return self::canPerformRecordAction($user, $record, self::PERMISSION_VIEW);
    }

    public static function canUpdateRecord(?User $user, SupervisionShift $record): bool
    {
        return self::canPerformRecordAction($user, $record, self::PERMISSION_UPDATE);
    }

    public static function canDeleteRecord(?User $user, SupervisionShift $record): bool
    {
        return self::canPerformRecordAction($user, $record, self::PERMISSION_DELETE);
    }

    public static function canPerformRecordAction(?User $user, SupervisionShift $record, string $permission): bool
    {
        if (! $user || $user->status !== 'active') {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if ($record->isValidRotationSchedule()) {
            return self::canManageGeneralSchedules($user, $permission);
        }

        if ($record->isLegacyRecord()) {
            return app(CompanyAuthorizationService::class)
                ->can($user, $permission, $record, delegatedByPolicy: true);
        }

        // Malformed rotation rows (non-null schedule_type with invalid envelope) never enter the general exception.
        return false;
    }

    /**
     * Scope a SupervisionShift query to records visible to the user, cleanly separating
     * valid general rotation schedules from company-scoped legacy records.
     */
    public static function applyQueryScope(Builder $query, ?User $user = null): Builder
    {
        $user ??= auth()->user();

        if (! $user || $user->status !== 'active') {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $canViewGeneral = self::canManageGeneralSchedules($user, self::PERMISSION_VIEW);
        $canViewLegacy = app(CompanyAuthorizationService::class)
            ->canAccessAnyCompanyFor($user, self::PERMISSION_VIEW, delegatedByPolicy: true);

        if (! $canViewGeneral && ! $canViewLegacy) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $outer) use ($user, $canViewGeneral, $canViewLegacy): void {
            if ($canViewGeneral) {
                $outer->orWhere(function (Builder $rotation): void {
                    $rotation
                        ->whereIn('schedule_type', SupervisionShift::SCHEDULE_TYPES)
                        ->where('type', 'shift')
                        ->whereNull('company_id')
                        ->whereNull('task_id');
                });
            }

            if ($canViewLegacy) {
                $outer->orWhere(function (Builder $legacy) use ($user): void {
                    $legacy->whereNull('schedule_type');
                    CompanyAccessScopeService::applyManagedOrBranchScope(
                        $legacy,
                        $user,
                        self::PERMISSION_VIEW,
                        delegatedByPolicy: true
                    );
                });
            }
        });
    }

    /**
     * Batch-load employee records with common display relations to avoid N+1 queries
     * in tables, print views, and conflict diagnostics.
     *
     * @param  iterable<int|string>  $employeeIds
     * @return Collection<int, Employee>
     */
    public static function loadEmployeeLookup(iterable $employeeIds, bool $withDetails = false): Collection
    {
        $ids = [];
        foreach ($employeeIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $ids[$intId] = $intId;
            }
        }

        if ($ids === []) {
            return collect();
        }

        $relations = ['user', 'jobTitle', 'department'];
        if ($withDetails) {
            $relations[] = 'details';
        }

        return Employee::query()
            ->with($relations)
            ->whereIn('id', array_values($ids))
            ->get()
            ->keyBy('id');
    }

    /**
     * Extract all unique employee IDs referenced by a collection of SupervisionShift records.
     *
     * @param  iterable<SupervisionShift>  $shifts
     * @return list<int>
     */
    public static function collectReferencedEmployeeIds(iterable $shifts): array
    {
        $ids = [];

        foreach ($shifts as $shift) {
            if ($shift->supervisor_id) {
                $ids[(int) $shift->supervisor_id] = (int) $shift->supervisor_id;
            }

            foreach ((array) ($shift->assigned_employees ?? []) as $employeeId) {
                $parsedId = (int) $employeeId;
                if ($parsedId > 0) {
                    $ids[$parsedId] = $parsedId;
                }
            }

            foreach ((array) ($shift->schedule_assignments ?? []) as $row) {
                $parsedId = (int) ($row['employee_id'] ?? 0);
                if ($parsedId > 0) {
                    $ids[$parsedId] = $parsedId;
                }
            }
        }

        return array_values($ids);
    }
}
