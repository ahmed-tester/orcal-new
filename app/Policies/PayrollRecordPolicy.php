<?php

namespace App\Policies;

use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class PayrollRecordPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_payroll_record');
    }

    public function view(User $user, PayrollRecord $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_payroll_record', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_payroll_record');
    }

    public function update(User $user, PayrollRecord $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_payroll_record', $model);
    }

    public function delete(User $user, PayrollRecord $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_payroll_record', $model);
    }
}
