<?php

namespace App\Policies;

use App\Models\Setting;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class SettingPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_setting');
    }

    public function view(User $user, Setting $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_setting');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_setting');
    }

    public function update(User $user, Setting $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_setting');
    }

    public function delete(User $user, Setting $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_setting');
    }
}
