<?php

namespace App\Policies;

use App\Models\Service;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class ServicePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_service', null, 'viewAny');
    }

    public function view(User $user, Service $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_service', $model, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'create_service', null, 'create');
    }

    public function update(User $user, Service $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'update_service', $model, 'update');
    }

    public function delete(User $user, Service $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'delete_service', $model, 'delete');
    }
}
