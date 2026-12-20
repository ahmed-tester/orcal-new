<?php

namespace App\Policies;

use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    use HasSuperAdminBypass;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_role');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Role $role): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_role');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_role');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Role $role): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_role');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Role $role): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_role');
    }
}
