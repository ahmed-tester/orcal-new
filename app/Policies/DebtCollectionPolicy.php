<?php

namespace App\Policies;

use App\Models\DebtCollection;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class DebtCollectionPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_debt_collection');
    }

    public function view(User $user, DebtCollection $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_debt_collection', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_debt_collection');
    }

    public function update(User $user, DebtCollection $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_debt_collection', $model);
    }

    public function delete(User $user, DebtCollection $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_debt_collection', $model);
    }
}
