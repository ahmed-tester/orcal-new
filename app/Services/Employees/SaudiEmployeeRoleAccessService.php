<?php

namespace App\Services\Employees;

use App\Enums\GeneralStatus;
use App\Filament\Resources\Roles\Schemas\RoleForm;
use App\Models\Department;
use App\Models\User;
use App\Services\Departments\DepartmentHierarchyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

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

    public static function canUpdateSystemRole(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin() || $user->can('update_role');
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
     * Collect all selected permissions from form state keys with the given prefix.
     *
     * @param  array<string, mixed>  $rawState
     * @return array<int, string>
     */
    public static function collectSelectedPermissionsFromState(array $rawState, string $prefix = 'perm_group_'): array
    {
        $selected = [];
        foreach (array_keys(static::getPermissionGroups()) as $groupKey) {
            $groupValues = $rawState["{$prefix}{$groupKey}"] ?? [];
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
     * @return array<string, string>
     */
    public static function getEditableRoleOptions(): array
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->where('name', '!=', 'Super Admin')
            ->orderBy('name')
            ->pluck('name', 'name')
            ->all();
    }

    /**
     * Update an existing system role's name and permissions from quick-edit modal.
     *
     * @param  array<int, string>  $selectedPermissions
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function updateRoleFromQuickEdit(string $targetRoleName, string $newName, array $selectedPermissions): Role
    {
        if (auth()->check() && ! static::canUpdateSystemRole(auth()->user())) {
            throw new AuthorizationException(__('employees.role_access.lock_notice'));
        }

        $role = Role::query()
            ->where('guard_name', 'web')
            ->where('name', '!=', 'Super Admin')
            ->where('name', $targetRoleName)
            ->firstOrFail();

        $trimmedName = trim($newName);
        if (strcasecmp($trimmedName, 'Super Admin') === 0) {
            throw ValidationException::withMessages([
                'name' => __('employees.role_access.quick_edit_role_reserved'),
            ]);
        }

        $duplicateExists = Role::query()
            ->where('guard_name', 'web')
            ->where('name', $trimmedName)
            ->whereKeyNot($role->getKey())
            ->exists();

        if ($duplicateExists) {
            throw ValidationException::withMessages([
                'name' => __('employees.role_access.quick_edit_role_duplicate'),
            ]);
        }

        $role->name = $trimmedName;
        $role->save();

        $validPermissions = $selectedPermissions === []
            ? []
            : Permission::query()
                ->where('guard_name', 'web')
                ->whereIn('name', $selectedPermissions)
                ->pluck('name')
                ->all();

        $role->syncPermissions($validPermissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $role;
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
     * Active Layer 1 administrations (general group umbrella roots without companies).
     *
     * @return array<int, string>
     */
    public static function getAdministrationOptions(): array
    {
        $layer1 = static::activeGeneralDepartmentsQuery()
            ->whereNull('parent_id')
            ->get(['id', 'parent_id', 'name']);

        return DepartmentHierarchyService::pathLabels($layer1);
    }

    /**
     * Active Layer 2 general main departments, optionally filtered by Layer 1 administration.
     *
     * @return array<int, string>
     */
    public static function getLayer2MainDepartmentOptions(?int $administrationId = null): array
    {
        $layer1Query = static::activeGeneralDepartmentsQuery()->whereNull('parent_id');
        if ($administrationId) {
            $layer1Query->whereKey($administrationId);
        }

        $layer1 = $layer1Query->get(['id', 'parent_id', 'name']);
        if ($layer1->isEmpty()) {
            return [];
        }

        $layer2 = static::activeGeneralDepartmentsQuery()
            ->whereIn('parent_id', $layer1->pluck('id'))
            ->get(['id', 'parent_id', 'name']);

        if ($administrationId) {
            return DepartmentHierarchyService::pathLabels($layer2);
        }

        $layer1ById = $layer1->keyBy('id');

        return $layer2
            ->mapWithKeys(function (Department $dept) use ($layer1ById): array {
                $parentName = $layer1ById->get($dept->parent_id)?->name;
                $label = $parentName ? "{$parentName} / {$dept->name}" : $dept->name;

                return [$dept->id => $label];
            })
            ->all();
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
     * Active Layer 3 sub-departments filtered by selected Layer 2 main department or Layer 1 administration.
     *
     * @return array<int, string>
     */
    public static function getSubDepartmentOptions(?int $mainDepartmentId = null, ?int $administrationId = null): array
    {
        $query = Department::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->whereHas('parent', fn (Builder $parent) => $parent
                ->where('status', GeneralStatus::ACTIVE->value)
                ->whereNotNull('parent_id')
                ->whereHas('parent', fn (Builder $grandParent) => $grandParent
                    ->where('status', GeneralStatus::ACTIVE->value)
                    ->whereNull('parent_id')))
            ->with('parent.parent:id,name')
            ->orderBy('sort_order')
            ->orderBy('id');

        if ($mainDepartmentId) {
            $selected = Department::query()->find($mainDepartmentId, ['id', 'parent_id']);
            if (! $selected) {
                return [];
            }

            if ($selected->parent_id === null) {
                if ($administrationId && (int) $selected->id !== $administrationId) {
                    return [];
                }

                return static::formatLayer3OptionsByMain($query, (int) $selected->id);
            }

            if ($administrationId && (int) $selected->parent_id !== $administrationId) {
                return [];
            }

            return $query
                ->where('parent_id', $selected->id)
                ->get(['id', 'parent_id', 'name'])
                ->mapWithKeys(fn (Department $dept): array => [$dept->id => $dept->name])
                ->all();
        }

        if ($administrationId) {
            return static::formatLayer3OptionsByMain($query, $administrationId);
        }

        return $query
            ->get(['id', 'parent_id', 'name'])
            ->mapWithKeys(function (Department $dept): array {
                $parts = array_filter([
                    $dept->parent?->parent?->name,
                    $dept->parent?->name,
                    $dept->name,
                ]);

                return [$dept->id => implode(' / ', $parts)];
            })
            ->all();
    }

    /**
     * @param  Builder<Department>  $query
     * @return array<int, string>
     */
    private static function formatLayer3OptionsByMain(Builder $query, int $administrationId): array
    {
        return $query
            ->whereHas('parent', fn (Builder $parent) => $parent->where('parent_id', $administrationId))
            ->get(['id', 'parent_id', 'name'])
            ->mapWithKeys(fn (Department $dept): array => [
                $dept->id => $dept->parent?->name ? "{$dept->parent->name} / {$dept->name}" : $dept->name,
            ])
            ->all();
    }

    /**
     * Resolve Layer 1 administration_id and Layer 2 main_department_id for a given employee department_id.
     *
     * @return array{administration_id: ?int, main_department_id: ?int}
     */
    public static function resolveHierarchySelection(?int $departmentId): array
    {
        if (! $departmentId) {
            return ['administration_id' => null, 'main_department_id' => null];
        }

        $dept = Department::with('parent.parent')->find($departmentId);
        if (! $dept) {
            return ['administration_id' => null, 'main_department_id' => null];
        }

        if ($dept->parent_id === null) {
            return ['administration_id' => $dept->id, 'main_department_id' => null];
        }

        if ($dept->parent?->parent_id === null) {
            return ['administration_id' => $dept->parent_id, 'main_department_id' => $dept->id];
        }

        return [
            'administration_id' => $dept->parent->parent_id,
            'main_department_id' => $dept->parent_id,
        ];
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
