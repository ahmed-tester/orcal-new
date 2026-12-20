<?php

namespace App\Policies;

use App\Models\AttendanceDevice;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class AttendanceDevicePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_attendance_device');
    }

    public function view(User $user, AttendanceDevice $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_attendance_device', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_attendance_device');
    }

    public function update(User $user, AttendanceDevice $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_attendance_device', $model);
    }

    public function delete(User $user, AttendanceDevice $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_attendance_device', $model);
    }
}
