<?php

namespace App\Policies;

use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Models\ViolationRegulation;

class ViolationRegulationPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_violation_regulation');
    }

    public function view(User $user, ViolationRegulation $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_violation_regulation');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_violation_regulation');
    }

    public function update(User $user, ViolationRegulation $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_violation_regulation');
    }

    public function delete(User $user, ViolationRegulation $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_violation_regulation');
    }
}
