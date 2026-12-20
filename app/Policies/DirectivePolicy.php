<?php

namespace App\Policies;

use App\Models\Directives\Directive;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Services\CompanyAuthorizationService;

class DirectivePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_directive');
    }

    public function view(User $user, Directive $directive): bool
    {
        return app(CompanyAuthorizationService::class)
            ->canForDirective($user, 'view_any_directive', $directive);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_directive');
    }

    public function update(User $user, Directive $directive): bool
    {
        return app(CompanyAuthorizationService::class)
            ->canForDirective($user, 'update_directive', $directive);
    }

    public function delete(User $user, Directive $directive): bool
    {
        return app(CompanyAuthorizationService::class)
            ->canForDirective($user, 'delete_directive', $directive);
    }
}
