<?php

namespace App\Policies;

use App\Models\User;

trait HasSuperAdminBypass
{
    public function before(User $user, string $ability): ?bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        return null;
    }
}
