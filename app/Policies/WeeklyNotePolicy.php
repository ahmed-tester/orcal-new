<?php

namespace App\Policies;

use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Models\WeeklyNote;

class WeeklyNotePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_weekly_note');
    }

    public function view(User $user, WeeklyNote $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_weekly_note', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_weekly_note');
    }

    public function update(User $user, WeeklyNote $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_weekly_note', $model);
    }

    public function delete(User $user, WeeklyNote $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_weekly_note', $model);
    }
}
