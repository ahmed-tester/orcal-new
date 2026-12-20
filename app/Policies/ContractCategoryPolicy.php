<?php

namespace App\Policies;

use App\Models\ContractCategory;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Services\CompanyAuthorizationService;

class ContractCategoryPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'manage_contract_categories');
    }

    public function view(User $user, ContractCategory $model): bool
    {
        return $this->allowsForRecord($user, $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'manage_contract_categories');
    }

    public function update(User $user, ContractCategory $model): bool
    {
        return $this->allowsForRecord($user, $model);
    }

    public function delete(User $user, ContractCategory $model): bool
    {
        if ($model->isProtectedQuotation() || $model->offers()->exists()) {
            return false;
        }

        return $this->allowsForRecord($user, $model);
    }

    private function allowsForRecord(User $user, ContractCategory $model): bool
    {
        if ($model->company_id !== null) {
            return $this->allowsCompanyAction($user, 'manage_contract_categories', $model);
        }

        return app(CompanyAuthorizationService::class)
            ->hasExplicitPermission($user, 'manage_contract_categories');
    }
}
