<?php

namespace App\Policies;

use App\Enums\UserType;
use App\Models\Employee;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class EmployeePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_saudi_employee')
            || $this->allowsCompanyViewAny($user, 'view_any_foreign_employee');
    }

    public function view(User $user, Employee $model): bool
    {
        if ($model->user?->user_type === UserType::FOREIGN_EMPLOYEE) {
            return $this->allowsCompanyAction($user, 'view_any_foreign_employee', $model);
        }

        return $this->allowsCompanyAction($user, 'view_any_saudi_employee', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_saudi_employee')
            || $this->allowsCompanyCreate($user, 'create_foreign_employee');
    }

    public function update(User $user, Employee $model): bool
    {
        if ($model->user?->user_type === UserType::FOREIGN_EMPLOYEE) {
            return $this->allowsCompanyAction($user, 'update_foreign_employee', $model);
        }

        return $this->allowsCompanyAction($user, 'update_saudi_employee', $model);
    }

    public function delete(User $user, Employee $model): bool
    {
        if ($model->user?->user_type === UserType::FOREIGN_EMPLOYEE) {
            return $this->allowsCompanyAction($user, 'delete_foreign_employee', $model);
        }

        return $this->allowsCompanyAction($user, 'delete_saudi_employee', $model);
    }
}
