<?php

namespace App\Filament\Traits;

use App\Services\CompanyAccessScopeService;
use App\Services\CompanyAuthorizationService;
use Illuminate\Database\Eloquent\Builder;

trait HasCompanyScope
{
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $permissions = static::resolveCompanyScopeViewPermissions($query);

        if ($permissions !== []) {
            return CompanyAccessScopeService::apply($query, $permissions);
        }

        return CompanyAccessScopeService::apply($query);
    }

    /**
     * @return list<string>
     */
    protected static function resolveCompanyScopeViewPermissions(Builder $query): array
    {
        if (property_exists(static::class, 'companyScopeViewPermission')) {
            $override = static::$companyScopeViewPermission;
            $normalized = array_values(array_filter(
                array_map(static fn ($item): string => is_string($item) ? trim($item) : '', (array) $override)
            ));

            if ($normalized !== []) {
                return $normalized;
            }
        }

        return app(CompanyAuthorizationService::class)->resolveDefaultViewPermissionsForModel($query->getModel());
    }
}
