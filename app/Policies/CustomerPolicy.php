<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class CustomerPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_customer', null, 'viewAny');
    }

    public function view(User $user, Customer $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_customer', $model, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'create_customer', null, 'create');
    }

    public function update(User $user, Customer $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'update_customer', $model, 'update');
    }

    public function delete(User $user, Customer $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'delete_customer', $model, 'delete');
    }
}
