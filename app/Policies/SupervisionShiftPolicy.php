<?php

namespace App\Policies;

use App\Models\SupervisionShift;
use App\Models\User;
use App\Services\Tasks\Supervision\SupervisionShiftAccessService;

class SupervisionShiftPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return SupervisionShiftAccessService::canViewAny($user);
    }

    public function view(User $user, SupervisionShift $model): bool
    {
        return SupervisionShiftAccessService::canViewRecord($user, $model);
    }

    public function create(User $user): bool
    {
        return SupervisionShiftAccessService::canCreate($user);
    }

    public function update(User $user, SupervisionShift $model): bool
    {
        return SupervisionShiftAccessService::canUpdateRecord($user, $model);
    }

    public function delete(User $user, SupervisionShift $model): bool
    {
        return SupervisionShiftAccessService::canDeleteRecord($user, $model);
    }
}
