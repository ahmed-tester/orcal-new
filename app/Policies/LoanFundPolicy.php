<?php

namespace App\Policies;

use App\Models\LoanFund;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class LoanFundPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_loan_fund');
    }

    public function view(User $user, LoanFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_loan_fund');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_loan_fund');
    }

    public function update(User $user, LoanFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_loan_fund');
    }

    public function delete(User $user, LoanFund $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_loan_fund');
    }
}
