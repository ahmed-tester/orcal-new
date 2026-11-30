<?php

namespace App\Services\Employees;

use App\Enums\GeneralStatus;
use App\Filament\Resources\Roles\Schemas\RoleForm;
use App\Models\Department;
use App\Models\User;
use App\Services\Departments\DepartmentHierarchyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class SaudiEmployeeRoleAccessService
{
    public static function canManageRolesAndPermissions(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->can('update_admin')
            || $user->can('view_any_role')
            || $user->can('update_role');
    }

    /**
     * @return array<string, array{label: string, permissions: array<string, string>}>
     */
    public static function getPermissionGroups(): array
    {
        return RoleForm::getPermissionGroups();
    }

    public static function getTotalPermissionsCount(): int
    {
        $all = [];
        foreach (static::getPermissionGroups() as $group) {
            foreach (array_keys($group['permissions']) as $perm) {
                $all[$perm] = true;
            }
        }

        return count($all);
    }

    /**
     * @param  array<int, string>  $roleNames
     * @return array<int, string>
     */
    public static function getPermissionsForRoles(array $roleNames): array
    {
        $names = array_values(array_filter($roleNames, fn ($v) => is_string($v) && $v !== ''));
        if ($names === []) {
            return [];
        }

        return Role::query()
            ->whereIn('name', $names)
            ->with('permissions:id,name')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Collect all selected permissions from perm_group_* form state keys.
     *
     * @param  array<string, mixed>  $rawState
     * @return array<int, string>
     */
    public static function collectSelectedPermissionsFromState(array $rawState): array
    {
        $selected = [];
        foreach (array_keys(static::getPermissionGroups()) as $groupKey) {
            $groupValues = $rawState["perm_group_{$groupKey}"] ?? [];
            if (is_array($groupValues)) {
                foreach ($groupValues as $perm) {
                    if (is_string($perm) && $perm !== '') {
                        $selected[$perm] = true;
                    }
                }
            }
        }

        return array_keys($selected);
    }

    /**
     * Sync user's roles and direct extra permissions safely.
     *
     * @param  array<int, string>  $roles
     * @param  array<int, string>  $selectedPermissions
     */
    public static function syncUserRolesAndPermissions(User $user, array $roles, array $selectedPermissions): void
    {
        $cleanRoles = array_values(array_filter($roles, fn ($v) => is_string($v) && $v !== ''));
        $user->syncRoles($cleanRoles);

        $rolePermissions = static::getPermissionsForRoles($cleanRoles);
        $directCandidates = array_values(array_diff($selectedPermissions, $rolePermissions));

        if ($directCandidates === []) {
            $user->syncPermissions([]);

            return;
        }

        $validDirect = Permission::query()
            ->whereIn('name', $directCandidates)
            ->pluck('name')
            ->all();

        $user->syncPermissions($validDirect);
    }

    /**
     * Base query for active general group departments without assigned companies (Layer 1 & Layer 2).
     *
     * @return Builder<Department>
     */
    public static function activeGeneralDepartmentsQuery(): Builder
    {
        return Department::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->where('is_global', true)
            ->whereNull('company_id')
            ->whereDoesntHave('companies')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * Active Layer 1 administrations & Layer 2 general main departments.
     *
     * @return array<int, string>
     */
    public static function getMainDepartmentOptions(): array
    {
        $layer1 = static::activeGeneralDepartmentsQuery()
            ->whereNull('parent_id')
            ->get(['id', 'parent_id', 'name']);

        if ($layer1->isEmpty()) {
            return [];
        }

        $layer2 = static::activeGeneralDepartmentsQuery()
            ->whereIn('parent_id', $layer1->pluck('id'))
            ->get(['id', 'parent_id', 'name']);

        return DepartmentHierarchyService::pathLabels($layer1->concat($layer2));
    }

    /**
     * Active sub-departments under the selected main department.
     *
     * @return array<int, string>
     */
    public static function getSubDepartmentOptions(?int $mainDepartmentId): array
    {
        if (! $mainDepartmentId) {
            return [];
        }

        $descendantIds = DepartmentHierarchyService::descendantIds($mainDepartmentId);
        $targetIds = $descendantIds !== [] ? $descendantIds : [$mainDepartmentId];

        $departments = Department::query()
            ->where('status', 'active')
            ->whereIn('id', $targetIds)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'name']);

        return DepartmentHierarchyService::pathLabels($departments);
    }

    /**
     * Resolve the main department (Layer 1/2) for a given employee department_id.
     */
    public static function resolveMainDepartmentId(?int $departmentId): ?int
    {
        if (! $departmentId) {
            return null;
        }

        $dept = Department::with('parent:id,parent_id')->find($departmentId);
        if (! $dept) {
            return null;
        }

        if ($dept->parent_id === null) {
            return $dept->id;
        }

        return $dept->parent_id;
    }

    /**
     * Get companies assigned to the given department for display.
     *
     * @return array{is_global: bool, names: array<int, string>}
     */
    public static function getDepartmentCompaniesInfo(?int $departmentId): array
    {
        if (! $departmentId) {
            return ['is_global' => false, 'names' => []];
        }

        $dept = Department::with(['companies:id,trade_name', 'company:id,trade_name', 'parent'])
            ->find($departmentId);

        if (! $dept) {
            return ['is_global' => false, 'names' => []];
        }

        /** @var Collection<int, string> $names */
        $names = $dept->companies->pluck('trade_name')->filter();
        if ($names->isEmpty() && $dept->company?->trade_name) {
            $names = collect([$dept->company->trade_name]);
        }

        if ($names->isNotEmpty()) {
            return [
                'is_global' => false,
                'names' => $names->unique()->values()->all(),
            ];
        }

        if ($dept->isGlobal()) {
            return ['is_global' => true, 'names' => []];
        }

        return [
            'is_global' => false,
            'names' => [],
        ];
    }
}
