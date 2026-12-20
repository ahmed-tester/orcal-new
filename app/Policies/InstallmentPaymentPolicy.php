<?php

namespace App\Policies;

use App\Models\InstallmentPayment;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class InstallmentPaymentPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_installment_payment');
    }

    public function view(User $user, InstallmentPayment $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_installment_payment', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_installment_payment');
    }

    public function update(User $user, InstallmentPayment $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_installment_payment', $model);
    }

    public function delete(User $user, InstallmentPayment $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_installment_payment', $model);
    }
}
