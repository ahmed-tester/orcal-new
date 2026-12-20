<?php

namespace App\Policies;

use App\Models\PosDevice;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class PosDevicePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_pos_device');
    }

    public function view(User $user, PosDevice $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_pos_device', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_pos_device');
    }

    public function update(User $user, PosDevice $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_pos_device', $model);
    }

    public function delete(User $user, PosDevice $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_pos_device', $model);
    }
}
