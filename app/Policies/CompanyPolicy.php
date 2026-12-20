<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Services\CompanyAuthorizationService;

class CompanyPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_company');
    }

    public function view(User $user, Company $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_company', $model);
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->canCreateCompany($user);
    }

    public function update(User $user, Company $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_company', $model);
    }

    public function delete(User $user, Company $model): bool
    {
        return app(CompanyAuthorizationService::class)->canDeleteCompany($user, $model);
    }
}
