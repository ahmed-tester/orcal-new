<?php

namespace App\Policies;

use App\Models\TemporaryEmployee;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class TemporaryEmployeePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_temporary_employee')
            || $this->allowsCompanyViewAny($user, 'view_any_employee')
            || $this->allowsCompanyViewAny($user, 'view_any_saudi_employee');
    }

    public function view(User $user, TemporaryEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_temporary_employee', $model)
            || $this->allowsCompanyAction($user, 'view_any_employee', $model)
            || $this->allowsCompanyAction($user, 'view_any_saudi_employee', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_temporary_employee')
            || $this->allowsCompanyCreate($user, 'create_employee')
            || $this->allowsCompanyCreate($user, 'create_saudi_employee');
    }

    public function update(User $user, TemporaryEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_temporary_employee', $model)
            || $this->allowsCompanyAction($user, 'update_employee', $model)
            || $this->allowsCompanyAction($user, 'update_saudi_employee', $model);
    }

    public function delete(User $user, TemporaryEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_temporary_employee', $model)
            || $this->allowsCompanyAction($user, 'delete_employee', $model)
            || $this->allowsCompanyAction($user, 'delete_saudi_employee', $model);
    }
}

