<?php

namespace App\Policies;

use App\Models\Leave;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class LeavePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_leave');
    }

    public function view(User $user, Leave $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_leave', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_leave');
    }

    public function update(User $user, Leave $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_leave', $model);
    }

    public function delete(User $user, Leave $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_leave', $model);
    }
}
