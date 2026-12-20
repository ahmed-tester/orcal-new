<?php

namespace App\Policies;

use App\Models\ServiceTransaction;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class ServiceTransactionPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_service_transaction');
    }

    public function view(User $user, ServiceTransaction $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_service_transaction', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_service_transaction');
    }

    public function update(User $user, ServiceTransaction $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_service_transaction', $model);
    }

    public function delete(User $user, ServiceTransaction $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_service_transaction', $model);
    }
}
