<?php

namespace App\Policies;

use App\Models\Branch;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class BranchPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_branch');
    }

    public function view(User $user, Branch $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_branch', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_branch');
    }

    public function update(User $user, Branch $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_branch', $model);
    }

    public function delete(User $user, Branch $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_branch', $model);
    }
}
