<?php

namespace App\Policies;

use App\Models\LoanFundLoan;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class LoanFundLoanPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_loan_fund_loan');
    }

    public function view(User $user, LoanFundLoan $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_loan_fund_loan');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_loan_fund_loan');
    }

    public function update(User $user, LoanFundLoan $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_loan_fund_loan');
    }

    public function delete(User $user, LoanFundLoan $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_loan_fund_loan');
    }
}
