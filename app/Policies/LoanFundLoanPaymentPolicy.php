<?php

namespace App\Policies;

use App\Models\LoanFundLoanPayment;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class LoanFundLoanPaymentPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_loan_fund_loan_payment');
    }

    public function view(User $user, LoanFundLoanPayment $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_loan_fund_loan_payment');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_loan_fund_loan_payment');
    }

    public function update(User $user, LoanFundLoanPayment $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_loan_fund_loan_payment');
    }

    public function delete(User $user, LoanFundLoanPayment $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_loan_fund_loan_payment');
    }
}
