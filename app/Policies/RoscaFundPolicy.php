<?php

namespace App\Policies;

use App\Models\RoscaFund;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class RoscaFundPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_rosca_fund');
    }

    public function view(User $user, RoscaFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_rosca_fund');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_rosca_fund');
    }

    public function update(User $user, RoscaFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_rosca_fund');
    }

    public function delete(User $user, RoscaFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_rosca_fund');
    }
}
