<?php

namespace App\Policies;

use App\Models\LoanFundMember;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class LoanFundMemberPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_loan_fund_member');
    }

    public function view(User $user, LoanFundMember $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_loan_fund_member');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_loan_fund_member');
    }

    public function update(User $user, LoanFundMember $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_loan_fund_member');
    }

    public function delete(User $user, LoanFundMember $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_loan_fund_member');
    }
}
