<?php

namespace App\Policies;

use App\Models\SupervisionShift;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class SupervisionShiftPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_supervision_shift');
    }

    public function view(User $user, SupervisionShift $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_supervision_shift', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_supervision_shift');
    }

    public function update(User $user, SupervisionShift $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_supervision_shift', $model);
    }

    public function delete(User $user, SupervisionShift $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_supervision_shift', $model);
    }
}
