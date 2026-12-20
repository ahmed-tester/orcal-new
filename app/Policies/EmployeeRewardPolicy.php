<?php

namespace App\Policies;

use App\Models\EmployeeReward;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class EmployeeRewardPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_employee_reward');
    }

    public function view(User $user, EmployeeReward $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_employee_reward', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_employee_reward');
    }

    public function update(User $user, EmployeeReward $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_employee_reward', $model);
    }

    public function delete(User $user, EmployeeReward $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_employee_reward', $model);
    }
}
