<?php

namespace App\Policies;

use App\Models\Attendance;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class AttendancePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_attendance');
    }

    public function view(User $user, Attendance $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_attendance', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_attendance');
    }

    public function update(User $user, Attendance $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_attendance', $model);
    }

    public function delete(User $user, Attendance $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_attendance', $model);
    }
}
