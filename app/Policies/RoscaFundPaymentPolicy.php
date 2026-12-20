<?php

namespace App\Policies;

use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class RoscaFundPaymentPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_rosca_fund_payment');
    }

    public function view(User $user, RoscaFundPayment $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_rosca_fund_payment');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_rosca_fund_payment');
    }

    public function update(User $user, RoscaFundPayment $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_rosca_fund_payment');
    }

    public function delete(User $user, RoscaFundPayment $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_rosca_fund_payment');
    }
}
