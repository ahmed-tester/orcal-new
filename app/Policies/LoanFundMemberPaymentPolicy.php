<?php

namespace App\Policies;

use App\Models\LoanFundMemberPayment;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class LoanFundMemberPaymentPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        $auth = app(CompanyAuthorizationService::class);

        return $auth->hasExplicitPermission($user, 'view_any_loan_fund_member_payment')
            || $auth->hasExplicitPermission($user, 'view_any_loan_fund_member');
    }

    public function view(User $user, LoanFundMemberPayment $model): bool
    {
        $auth = app(CompanyAuthorizationService::class);

        return $auth->hasExplicitPermission($user, 'view_any_loan_fund_member_payment')
            || $auth->hasExplicitPermission($user, 'view_any_loan_fund_member');
    }

    public function create(User $user): bool
    {
        $auth = app(CompanyAuthorizationService::class);

        return $auth->hasExplicitPermission($user, 'create_loan_fund_member_payment')
            || $auth->hasExplicitPermission($user, 'create_loan_fund_member');
    }

    public function update(User $user, LoanFundMemberPayment $model): bool
    {
        $auth = app(CompanyAuthorizationService::class);

        return $auth->hasExplicitPermission($user, 'update_loan_fund_member_payment')
            || $auth->hasExplicitPermission($user, 'update_loan_fund_member');
    }

    public function delete(User $user, LoanFundMemberPayment $model): bool
    {
        $auth = app(CompanyAuthorizationService::class);

        return $auth->hasExplicitPermission($user, 'delete_loan_fund_member_payment')
            || $auth->hasExplicitPermission($user, 'delete_loan_fund_member');
    }
}
