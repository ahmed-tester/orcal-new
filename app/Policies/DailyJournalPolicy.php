<?php

namespace App\Policies;

use App\Models\DailyJournal;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class DailyJournalPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_daily_journal');
    }

    public function view(User $user, DailyJournal $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_daily_journal', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_daily_journal');
    }

    public function update(User $user, DailyJournal $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_daily_journal', $model);
    }

    public function delete(User $user, DailyJournal $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_daily_journal', $model);
    }
}
