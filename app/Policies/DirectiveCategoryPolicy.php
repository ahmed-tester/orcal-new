<?php

namespace App\Policies;

use App\Models\Directives\DirectiveCategory;
use App\Models\User;
use App\Services\CompanyAuthorizationService;

class DirectiveCategoryPolicy
{
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_directive_category');
    }

    public function view(User $user, DirectiveCategory $category): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'view_any_directive_category');
    }

    public function create(User $user): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'create_directive_category');
    }

    public function update(User $user, DirectiveCategory $category): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_directive_category');
    }

    public function delete(User $user, DirectiveCategory $category): bool
    {
        return app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'delete_directive_category')
            && $category->directives()->doesntExist();
    }
}
