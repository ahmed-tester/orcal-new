<?php

namespace App\Filament\Resources\TemporaryEmployees\Pages;

use App\Filament\Resources\SaudiEmployees\SaudiEmployeeResource;
use App\Filament\Resources\TemporaryEmployees\TemporaryEmployeeResource;
use App\Services\Panel\SectionNavigationService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTemporaryEmployees extends ListRecords
{
    protected static string $resource = TemporaryEmployeeResource::class;

    public function getTitle(): string
    {
        return __('navigation.temporary_employees');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('navEmployees')
                ->label(__('navigation.employees'))
                ->icon('heroicon-o-user-group')
                ->color('gray')
                ->outlined()
                ->url(fn (): string => SaudiEmployeeResource::getUrl('index'))
                ->visible(fn (): bool => SectionNavigationService::canAccessClass(SaudiEmployeeResource::class)),

            CreateAction::make()
                ->label(__('employees.actions.create_temporary'))
                ->icon('heroicon-o-user-plus')
                ->color('success'),
        ];
    }
}
