<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Models\ViolationTransaction;

class ViolationTransactionPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_violation_transaction');
    }

    public function view(User $user, ViolationTransaction $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_violation_transaction', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_violation_transaction');
    }

    public function update(User $user, ViolationTransaction $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_violation_transaction', $model);
    }

    public function delete(User $user, ViolationTransaction $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_violation_transaction', $model);
    }
}
