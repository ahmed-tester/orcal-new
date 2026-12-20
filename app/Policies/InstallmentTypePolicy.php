<?php

namespace App\Policies;

use App\Models\InstallmentType;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class InstallmentTypePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_installment_type', null, 'viewAny');
    }

    public function view(User $user, InstallmentType $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_installment_type', $model, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'create_installment_type', null, 'create');
    }

    public function update(User $user, InstallmentType $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'update_installment_type', $model, 'update');
    }

    public function delete(User $user, InstallmentType $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'delete_installment_type', $model, 'delete');
    }
}
