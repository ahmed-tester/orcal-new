<?php

namespace App\Policies;

use App\Models\Debt;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class DebtPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_debt');
    }

    public function view(User $user, Debt $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_debt', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_debt');
    }

    public function update(User $user, Debt $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_debt', $model);
    }

    public function delete(User $user, Debt $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_debt', $model);
    }
}
