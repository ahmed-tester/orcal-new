<?php

namespace App\Policies;

use App\Models\AssetFund;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class AssetFundPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_asset_fund');
    }

    public function view(User $user, AssetFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_asset_fund')
            && $model->isAccessibleBy($user);
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_asset_fund');
    }

    public function update(User $user, AssetFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_asset_fund')
            && $model->isAccessibleBy($user);
    }

    public function delete(User $user, AssetFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_asset_fund')
            && $model->isAccessibleBy($user);
    }
}

