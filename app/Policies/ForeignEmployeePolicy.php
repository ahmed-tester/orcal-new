<?php

namespace App\Policies;

use App\Models\ForeignEmployee;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class ForeignEmployeePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_foreign_employee');
    }

    public function view(User $user, ForeignEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_foreign_employee', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_foreign_employee');
    }

    public function update(User $user, ForeignEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_foreign_employee', $model);
    }

    public function delete(User $user, ForeignEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_foreign_employee', $model);
    }
}
