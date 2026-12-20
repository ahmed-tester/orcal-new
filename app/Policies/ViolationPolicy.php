<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Models\Violation;

class ViolationPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_violation');
    }

    public function view(User $user, Violation $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_violation', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_violation');
    }

    public function update(User $user, Violation $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_violation', $model);
    }

    public function delete(User $user, Violation $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_violation', $model);
    }
}
