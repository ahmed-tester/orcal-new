<?php

namespace App\Policies;

use App\Models\AssetFundVoucher;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class AssetFundVoucherPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_asset_fund_voucher');
    }

    public function view(User $user, AssetFundVoucher $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_asset_fund_voucher')
            && (bool) $model->fund?->isAccessibleBy($user);
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_asset_fund_voucher');
    }

    public function update(User $user, AssetFundVoucher $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_asset_fund_voucher')
            && (bool) $model->fund?->isAccessibleBy($user);
    }

    public function delete(User $user, AssetFundVoucher $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_asset_fund_voucher')
            && (bool) $model->fund?->isAccessibleBy($user);
    }
}

