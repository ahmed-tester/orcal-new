<?php

namespace App\Policies;

use App\Models\ContractVoucher;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class ContractVoucherPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_contract_voucher')
            || $this->allowsCompanyViewAny($user, 'view_any_offer');
    }

    public function view(User $user, ContractVoucher $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_contract_voucher', $model)
            || $this->allowsCompanyAction($user, 'view_any_offer', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_contract_voucher')
            || $this->allowsCompanyCreate($user, 'create_offer');
    }

    public function update(User $user, ContractVoucher $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_contract_voucher', $model)
            || $this->allowsCompanyAction($user, 'update_offer', $model);
    }

    public function delete(User $user, ContractVoucher $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_contract_voucher', $model)
            || $this->allowsCompanyAction($user, 'delete_offer', $model);
    }
}
