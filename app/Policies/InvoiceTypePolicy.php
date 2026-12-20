<?php

namespace App\Policies;

use App\Models\InvoiceType;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class InvoiceTypePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_invoice_type', null, 'viewAny');
    }

    public function view(User $user, InvoiceType $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_invoice_type', $model, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'create_invoice_type', null, 'create');
    }

    public function update(User $user, InvoiceType $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'update_invoice_type', $model, 'update');
    }

    public function delete(User $user, InvoiceType $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'delete_invoice_type', $model, 'delete');
    }
}
