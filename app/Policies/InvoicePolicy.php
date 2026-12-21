<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class InvoicePolicy
{
    use AuthorizesCompanyManagement;

    public static function isGloballyHardDenied(string $ability, mixed $subject): bool
    {
        return $subject instanceof Invoice
            && $subject->isRenewalExpense()
            && in_array($ability, ['update', 'delete'], true);
    }

    public function before(User $user, string $ability, mixed $record = null): ?bool
    {
        if (self::isGloballyHardDenied($ability, $record)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return null;
    }

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_invoice');
    }

    public function view(User $user, Invoice $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_invoice', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_invoice');
    }

    public function update(User $user, Invoice $model): bool
    {
        if ($model->isRenewalExpense()) {
            return false;
        }

        return $this->allowsCompanyAction($user, 'update_invoice', $model);
    }

    public function delete(User $user, Invoice $model): bool
    {
        if ($model->isRenewalExpense()) {
            return false;
        }

        return $this->allowsCompanyAction($user, 'delete_invoice', $model);
    }
}
