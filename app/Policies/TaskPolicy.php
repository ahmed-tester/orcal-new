<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class TaskPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_task');
    }

    public function view(User $user, Task $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_task');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_task');
    }

    public function update(User $user, Task $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_task');
    }

    public function delete(User $user, Task $model): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_task');
    }
}
