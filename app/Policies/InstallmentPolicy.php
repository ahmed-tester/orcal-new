<?php

namespace App\Policies;

use App\Models\Installment;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class InstallmentPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_installment');
    }

    public function view(User $user, Installment $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_installment', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_installment');
    }

    public function update(User $user, Installment $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_installment', $model);
    }

    public function delete(User $user, Installment $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_installment', $model);
    }
}
