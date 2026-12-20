<?php

namespace App\Policies;

use App\Models\OfficialLetter;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class OfficialLetterPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_official_letter');
    }

    public function view(User $user, OfficialLetter $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_official_letter', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_official_letter');
    }

    public function update(User $user, OfficialLetter $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_official_letter', $model);
    }

    public function delete(User $user, OfficialLetter $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_official_letter', $model);
    }
}
