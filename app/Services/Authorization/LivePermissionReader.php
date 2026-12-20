<?php

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Guard;

/**
 * Isolated reader for Spatie direct and role-inherited permissions.
 * Respects configured Guard and Spatie Teams, never invokes Gate,
 * and never flushes Spatie's global permission cache on live checks.
 */
class LivePermissionReader
{
    public function __construct(
        protected AuthorizationRequestCache $cache,
    ) {}

    public function hasExplicitPermission(User $resolvedUser, string $permission, bool $fresh = false): bool
    {
        $userId = (int) $resolvedUser->getKey();

        $granted = $fresh
            ? $this->hasFreshExplicitPermissionInDatabase($resolvedUser, $permission)
            : $resolvedUser->checkPermissionTo($permission);

        if ($userId > 0) {
            if ($fresh) {
                unset($this->cache->explicitPermissions[$userId]);
            }
            $this->cache->explicitPermissions[$userId][$permission] = $granted;
        }

        return $granted;
    }

    /**
     * Direct database check for Spatie direct and role-inherited permissions.
     * Avoids flushing the global Spatie permission cache on live authorization reads.
     */
    public function hasFreshExplicitPermissionInDatabase(User $user, string $permission): bool
    {
        $userId = $user->getKey();
        if (! $userId) {
            return false;
        }

        $tables = config('permission.table_names', []);
        $columns = config('permission.column_names', []);

        $permissionsTable = $tables['permissions'] ?? 'permissions';
        $rolesTable = $tables['roles'] ?? 'roles';
        $modelHasPermissionsTable = $tables['model_has_permissions'] ?? 'model_has_permissions';
        $modelHasRolesTable = $tables['model_has_roles'] ?? 'model_has_roles';
        $roleHasPermissionsTable = $tables['role_has_permissions'] ?? 'role_has_permissions';

        $permissionPivotKey = $columns['permission_pivot_key'] ?: 'permission_id';
        $rolePivotKey = $columns['role_pivot_key'] ?: 'role_id';
        $modelMorphKey = $columns['model_morph_key'] ?: 'model_id';
        $teamsEnabled = (bool) config('permission.teams', false);
        $teamsKey = $columns['team_foreign_key'] ?: 'team_id';
        $teamId = $teamsEnabled ? getPermissionsTeamId() : null;

        $guard = Guard::getDefaultName($user);
        $morphType = $user->getMorphClass();

        $permissionId = DB::table($permissionsTable)
            ->where('name', $permission)
            ->where('guard_name', $guard)
            ->value('id');

        if (! $permissionId) {
            return false;
        }

        $directQuery = DB::table($modelHasPermissionsTable)
            ->where($permissionPivotKey, $permissionId)
            ->where('model_type', $morphType)
            ->where($modelMorphKey, $userId);

        if ($teamsEnabled) {
            $directQuery->where($teamsKey, $teamId);
        }

        if ($directQuery->exists()) {
            return true;
        }

        $roleQuery = DB::table($modelHasRolesTable.' as mhr')
            ->join($rolesTable.' as r', 'r.id', '=', "mhr.{$rolePivotKey}")
            ->join($roleHasPermissionsTable.' as rhp', "rhp.{$rolePivotKey}", '=', 'r.id')
            ->where("mhr.{$modelMorphKey}", $userId)
            ->where('mhr.model_type', $morphType)
            ->where('r.guard_name', $guard)
            ->where("rhp.{$permissionPivotKey}", $permissionId);

        if ($teamsEnabled) {
            $roleQuery->where("mhr.{$teamsKey}", $teamId)
                ->where(function ($q) use ($teamsKey, $teamId): void {
                    $q->whereNull("r.{$teamsKey}")->orWhere("r.{$teamsKey}", $teamId);
                });
        }

        return $roleQuery->exists();
    }
}
