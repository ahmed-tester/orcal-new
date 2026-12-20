<?php

namespace App\Policies;

use App\Models\User;
use App\Services\CompanyAuthorizationService;

class UserPolicy
{
    use HasSuperAdminBypass;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_admin');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, User $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_admin');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_admin');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, User $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_admin');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, User $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_admin');
    }
}
