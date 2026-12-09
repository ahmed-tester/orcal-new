<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Companies\CompanyResource;
use App\Filament\Resources\Owners\OwnerResource;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class OrganizationDirectory extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 0;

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
}
