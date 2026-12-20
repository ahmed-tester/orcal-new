<?php

namespace App\Policies;

use App\Models\SaudiEmployee;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Services\Payroll\EmployeeCompensationEligibilityService;

class SaudiEmployeePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_saudi_employee');
    }

    public function view(User $user, SaudiEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_saudi_employee', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_saudi_employee');
    }

    public function update(User $user, SaudiEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_saudi_employee', $model);
    }

    public function delete(User $user, SaudiEmployee $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_saudi_employee', $model);
    }

    public function manageCompensation(User $user, SaudiEmployee $model): bool
    {
        return EmployeeCompensationEligibilityService::canManage($user, $model);
    }
}
