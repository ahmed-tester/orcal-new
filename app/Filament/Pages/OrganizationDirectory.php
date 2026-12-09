<?php

namespace App\Filament\Pages;

use App\Enums\GeneralStatus;
use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Owners\OwnerResource;
use App\Models\Branch;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class OrganizationDirectory extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.organization-directory';

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.organization_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('navigation.organization_directory');
    }

    public static function canAccess(): bool
    {
        return CompanyResource::canCreate() || OwnerResource::canCreate();
    }

    public function getTitle(): string|Htmlable
    {
        return __('navigation.organization_group');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('organization.directory.subheading');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addCompany')
                ->label(__('navigation.add_company'))
                ->icon('heroicon-o-building-office-2')
                ->url(fn (): string => CompanyResource::getUrl('create'))
                ->visible(fn (): bool => CompanyResource::canCreate()),
            Action::make('addOwner')
                ->label(__('navigation.add_owner'))
                ->icon('heroicon-o-user-plus')
                ->url(fn (): string => OwnerResource::getUrl('create'))
                ->visible(fn (): bool => OwnerResource::canCreate()),
        ];
    }

    /**
     * Prepare permission-scoped summary metrics for the directory KPI strip.
     *
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'companies' => $this->buildCompaniesData(),
            'owners' => $this->buildOwnersData(),
        ];
    }

    /**
     * Build permission-scoped summary metrics for companies.
     *
     * @return array<string, mixed>
     */
    private function buildCompaniesData(): array
    {
        $canView = CompanyResource::canViewAny();
        $canCreate = CompanyResource::canCreate();

        $total = 0;
        $active = 0;
        $branchesTotal = 0;

        if ($canView) {
            $baseQuery = CompanyResource::getEloquentQuery();
            $total = (clone $baseQuery)->count();
            $active = (clone $baseQuery)->where('status', GeneralStatus::ACTIVE->value)->count();
            $branchesTotal = Branch::query()
                ->whereIn('company_id', (clone $baseQuery)->select('companies.id'))
                ->count();
        }

        return [
            'can_view' => $canView,
            'can_create' => $canCreate,
            'index_url' => $canView ? CompanyResource::getUrl('index') : null,
            'create_url' => $canCreate ? CompanyResource::getUrl('create') : null,
            'total' => $total,
            'active' => $active,
            'branches_total' => $branchesTotal,
        ];
    }

    /**
     * Build permission-scoped summary metrics for owners.
     *
     * @return array<string, mixed>
     */
    private function buildOwnersData(): array
    {
        $canView = OwnerResource::canViewAny();
        $canCreate = OwnerResource::canCreate();

        $total = 0;
        $active = 0;

        if ($canView) {
            $baseQuery = OwnerResource::getEloquentQuery();
            $total = (clone $baseQuery)->count();
            $active = (clone $baseQuery)->where('status', GeneralStatus::ACTIVE->value)->count();
        }

        return [
            'can_view' => $canView,
            'can_create' => $canCreate,
            'index_url' => $canView ? OwnerResource::getUrl('index') : null,
            'create_url' => $canCreate ? OwnerResource::getUrl('create') : null,
            'total' => $total,
            'active' => $active,
        ];
    }
}
