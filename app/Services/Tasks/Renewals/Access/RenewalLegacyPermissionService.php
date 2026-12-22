<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Enums\GeneralStatus;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\Operations\OperationsAuditService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

class RenewalLegacyPermissionService
{
    /**
     * Check whether the user holds the renewal permission explicitly
     * (direct or role-granted), ignoring Gate::before super_admin bypass.
     */
    public static function userHasExplicitRenewalPermission(User $user, string $permission): bool
    {
        if (! RenewalDocumentRegistry::isRenewalPermission($permission)) {
            return false;
        }

        if ($user->permissions()->where('name', $permission)->exists()) {
            return true;
        }

        return $user->roles()
            ->whereHas('permissions', fn ($q) => $q->where('name', $permission))
            ->exists();
    }

    /**
     * @return array<int, string>
     */
    public static function directRenewalPermissions(User $user): array
    {
        return $user->permissions()
            ->whereIn('name', RenewalDocumentRegistry::allPermissionKeys())
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function roleInheritedRenewalPermissions(User $user): array
    {
        return $user->roles()
            ->with(['permissions' => fn ($q) => $q->whereIn('name', RenewalDocumentRegistry::allPermissionKeys())])
            ->get()
            ->flatMap(fn ($role) => $role->permissions->pluck('name'))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Resolve all V1 document types the user is explicitly permitted to manage
     * via direct or role-inherited renewal permissions.
     *
     * @return array<int, string>
     */
    public static function allowedDocumentTypesForUser(User $user): array
    {
        $explicitRenewalPerms = array_flip(array_merge(
            self::directRenewalPermissions($user),
            self::roleInheritedRenewalPermissions($user),
        ));

        $allowedDocTypes = [];
        foreach (RenewalDocumentRegistry::allTypes() as $type) {
            if (isset($explicitRenewalPerms[RenewalDocumentRegistry::permissionFor($type)])) {
                $allowedDocTypes[] = $type;
            }
        }

        return $allowedDocTypes;
    }

    /**
     * Synchronize Layer 1 manager renewal permissions safely (whitelist-only, never syncPermissions()).
     * Also handles manager replacement per Section 6 & 17.5.
     *
     * @param  array<int, string>|null  $selectedPermissions
     * @return array{
     *     transferred: array<int, string>,
     *     granted: array<int, string>,
     *     revoked_from_old: array<int, string>,
     *     kept_for_old_other_admin: bool,
     *     old_role_inherited: array<int, string>,
     *     new_role_inherited: array<int, string>
     * }
     */
    public static function syncLayerOneManagerPermissions(
        Department $department,
        ?int $oldManagerId,
        ?int $newManagerId,
        ?array $selectedPermissions = null,
        ?int $actorUserId = null,
    ): array {
        $result = [
            'transferred' => [],
            'granted' => [],
            'revoked_from_old' => [],
            'kept_for_old_other_admin' => false,
            'old_role_inherited' => [],
            'new_role_inherited' => [],
        ];

        if ($department->parent_id !== null) {
            return $result;
        }

        $whitelist = RenewalDocumentRegistry::allPermissionKeys();
        RenewalDocumentRegistry::syncPermissionDefinitions();

        return DB::transaction(function () use ($department, $oldManagerId, $newManagerId, $selectedPermissions, $actorUserId, $whitelist, $result): array {
            $oldUser = $oldManagerId ? Employee::with('user')->find($oldManagerId)?->user : null;
            $newUser = $newManagerId ? Employee::with('user')->find($newManagerId)?->user : null;

            $managerChanged = $oldManagerId !== $newManagerId;

            if ($oldUser instanceof User) {
                $result['old_role_inherited'] = self::roleInheritedRenewalPermissions($oldUser);
            }
            if ($newUser instanceof User) {
                $result['new_role_inherited'] = self::roleInheritedRenewalPermissions($newUser);
            }

            if ($managerChanged && $oldUser instanceof User) {
                $result = self::transferManagerDirectPermissions($department, $oldManagerId, $oldUser, $newUser, $result);
            }

            if ($newUser instanceof User && $selectedPermissions !== null) {
                $result = self::applySelectedDirectPermissions($newUser, $selectedPermissions, $whitelist, $managerChanged, $result);
            }

            app()[PermissionRegistrar::class]->forgetCachedPermissions();
            self::recordPermissionSyncAudit($department, $oldManagerId, $newManagerId, $actorUserId, $result);

            return $result;
        });
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function transferManagerDirectPermissions(
        Department $department,
        ?int $oldManagerId,
        User $oldUser,
        ?User $newUser,
        array $result,
    ): array {
        $oldDirect = self::directRenewalPermissions($oldUser);

        if ($newUser instanceof User && $oldDirect !== []) {
            foreach ($oldDirect as $perm) {
                if (! $newUser->hasDirectPermission($perm)) {
                    $newUser->givePermissionTo($perm);
                }
            }
            $result['transferred'] = $oldDirect;
        }

        $stillManagesOtherActiveRoot = Department::query()
            ->whereNull('parent_id')
            ->where('status', GeneralStatus::ACTIVE->value)
            ->where('manager_id', $oldManagerId)
            ->where('id', '!=', $department->id)
            ->exists();

        if ($stillManagesOtherActiveRoot) {
            $result['kept_for_old_other_admin'] = true;
        } elseif ($oldDirect !== []) {
            foreach ($oldDirect as $perm) {
                $oldUser->revokePermissionTo($perm);
            }
            $result['revoked_from_old'] = $oldDirect;
        }

        return $result;
    }

    /**
     * @param  array<int, string>  $selectedPermissions
     * @param  array<int, string>  $whitelist
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function applySelectedDirectPermissions(
        User $newUser,
        array $selectedPermissions,
        array $whitelist,
        bool $managerChanged,
        array $result,
    ): array {
        $desired = array_values(array_intersect($whitelist, $selectedPermissions));
        if ($managerChanged && $result['transferred'] !== []) {
            $desired = array_values(array_unique(array_merge($desired, $result['transferred'])));
        }

        $currentDirect = self::directRenewalPermissions($newUser);
        $toGrant = array_values(array_diff($desired, $currentDirect));
        $toRevoke = array_values(array_diff($currentDirect, $desired));

        foreach ($toGrant as $perm) {
            $newUser->givePermissionTo($perm);
        }
        foreach ($toRevoke as $perm) {
            $newUser->revokePermissionTo($perm);
        }

        $result['granted'] = $toGrant;
        if (! $managerChanged && $toRevoke !== []) {
            $result['revoked_from_old'] = $toRevoke;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private static function recordPermissionSyncAudit(
        Department $department,
        ?int $oldManagerId,
        ?int $newManagerId,
        ?int $actorUserId,
        array $result,
    ): void {
        $auditCompanyId = RenewalDepartmentScopeService::companyIdsCoveredByAdministration($department)[0] ?? null;
        if ($auditCompanyId === null) {
            return;
        }

        OperationsAuditService::record(
            companyId: $auditCompanyId,
            transactionId: null,
            actionType: 'renewal_permissions_synced',
            oldStatus: $oldManagerId ? "manager:{$oldManagerId}" : null,
            newStatus: $newManagerId ? "manager:{$newManagerId}" : null,
            payload: array_merge($result, [
                'department_id' => $department->id,
                'department_code' => $department->department_code,
            ]),
            userId: $actorUserId ?? auth()->id(),
        );
    }
}
