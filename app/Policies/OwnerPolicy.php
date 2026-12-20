<?php

namespace App\Policies;

use App\Models\Owner;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class OwnerPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_owner');
    }

    public function view(User $user, Owner $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_owner');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_owner');
    }

    public function update(User $user, Owner $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_owner');
    }

    public function delete(User $user, Owner $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_owner');
    }
}
