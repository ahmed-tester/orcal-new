<?php

namespace App\Policies\Concerns;

use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Illuminate\Database\Eloquent\Model;

trait AuthorizesCompanyManagement
{
    protected function allowsCompanyViewAny(User $user, string $permission): bool
    {
        return app(CompanyAuthorizationService::class)
            ->canAccessAnyCompanyFor($user, $permission, delegatedByPolicy: true);
    }

    protected function allowsCompanyCreate(User $user, string $permission): bool
    {
        return app(CompanyAuthorizationService::class)
            ->canAccessAnyCompanyFor($user, $permission, delegatedByPolicy: true);
    }

    protected function allowsCompanyAction(User $user, string $permission, ?Model $record = null): bool
    {
        $service = app(CompanyAuthorizationService::class);

        if ($record === null) {
            return $service->canAccessAnyCompanyFor($user, $permission, delegatedByPolicy: true);
        }

        return $service->can($user, $permission, $record, delegatedByPolicy: true);
    }

    protected function allowsCompanyCatalogAction(
        User $user,
        string $permission,
        ?Model $record,
        string $ability,
    ): bool {
        return app(CompanyAuthorizationService::class)
            ->canForOptionalCatalog($user, $permission, $record, $ability);
    }
}
