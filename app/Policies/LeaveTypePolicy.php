<?php

namespace App\Policies;

use App\Models\LeaveType;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class LeaveTypePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_leave_type', null, 'viewAny')
            || $this->allowsCompanyCatalogAction($user, 'create_leave', null, 'viewAny')
            || $this->allowsCompanyCatalogAction($user, 'view_any_leave', null, 'viewAny');
    }

    public function view(User $user, LeaveType $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_leave_type', $model, 'view')
            || $this->allowsCompanyCatalogAction($user, 'create_leave', $model, 'view')
            || $this->allowsCompanyCatalogAction($user, 'view_any_leave', $model, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'create_leave_type', null, 'create');
    }

    public function update(User $user, LeaveType $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'update_leave_type', $model, 'update');
    }

    public function delete(User $user, LeaveType $model): bool
    {
        if ($model->hasProtectedIdentity()) {
            return false;
        }

        return $this->allowsCompanyCatalogAction($user, 'delete_leave_type', $model, 'delete');
    }
}
