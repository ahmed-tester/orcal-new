<?php

namespace App\Policies;

use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Models\ViolationType;

class ViolationTypePolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_violation_type');
    }

    public function view(User $user, ViolationType $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_violation_type');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_violation_type');
    }

    public function update(User $user, ViolationType $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_violation_type');
    }

    public function delete(User $user, ViolationType $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_violation_type');
    }
}
