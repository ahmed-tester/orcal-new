<?php

namespace App\Policies;

use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Models\ViolationCategory;

class ViolationCategoryPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_violation_category');
    }

    public function view(User $user, ViolationCategory $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_violation_category');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_violation_category');
    }

    public function update(User $user, ViolationCategory $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_violation_category');
    }

    public function delete(User $user, ViolationCategory $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_violation_category');
    }
}
