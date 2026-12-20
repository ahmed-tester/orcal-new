<?php

namespace App\Policies;

use App\Models\PaymentCollectionItem;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class PaymentCollectionItemPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_payment_collection_item');
    }

    public function view(User $user, PaymentCollectionItem $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_payment_collection_item', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_payment_collection_item');
    }

    public function update(User $user, PaymentCollectionItem $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_payment_collection_item', $model);
    }

    public function delete(User $user, PaymentCollectionItem $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_payment_collection_item', $model);
    }
}
