<?php

namespace App\Policies;

use App\Models\Offer;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class OfferPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_offer');
    }

    public function view(User $user, Offer $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_offer', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_offer');
    }

    public function update(User $user, Offer $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_offer', $model);
    }

    public function delete(User $user, Offer $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_offer', $model);
    }
}
