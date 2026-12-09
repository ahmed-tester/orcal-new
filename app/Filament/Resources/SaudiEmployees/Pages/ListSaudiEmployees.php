<?php

namespace App\Filament\Resources\SaudiEmployees\Pages;

use App\Filament\Actions\EmployeesStatementAction;
use App\Filament\Resources\ForeignEmployees\ForeignEmployeeResource;
use App\Filament\Resources\SaudiEmployees\SaudiEmployeeResource;
use App\Filament\Resources\TemporaryEmployees\TemporaryEmployeeResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSaudiEmployees extends ListRecords
{
    protected static string $resource = SaudiEmployeeResource::class;

    public function getTitle(): string
    {
        return __('navigation.employees');
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('create_saudi_permanent')
                    ->label(__('employees.actions.create_saudi_permanent'))
                    ->icon('heroicon-o-user-plus')
                    ->url(fn (): string => SaudiEmployeeResource::getUrl('create'))
                    ->visible(fn (): bool => SaudiEmployeeResource::canCreate()),

                Action::make('create_temporary')
                    ->label(__('employees.actions.create_temporary'))
                    ->icon('heroicon-o-clock')
                    ->url(fn (): string => TemporaryEmployeeResource::getUrl('create'))
                    ->visible(fn (): bool => TemporaryEmployeeResource::canCreate()),
            ])
                ->label(__('employees.actions.create_saudi'))
                ->icon('heroicon-o-user-plus')
                ->color('success')
                ->button()
                ->visible(fn (): bool => SaudiEmployeeResource::canCreate() || TemporaryEmployeeResource::canCreate()),

            Action::make('create_foreign')
                ->label(__('employees.actions.create_foreign'))
                ->icon('heroicon-o-globe-alt')
                ->color('info')
                ->url(fn (): string => ForeignEmployeeResource::getUrl('create'))
                ->visible(fn (): bool => ForeignEmployeeResource::canCreate()),

            Action::make('navTemporaryEmployees')
                ->label(__('navigation.temporary_employees'))
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->outlined()
                ->url(fn (): string => TemporaryEmployeeResource::getUrl('index'))
                ->visible(fn (): bool => TemporaryEmployeeResource::canViewAny()),

            EmployeesStatementAction::make('all', 'saudi'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'saudi';
    }

    public function getTabs(): array
    {
        $baseQuery = SaudiEmployeeResource::getEloquentQuery();

        $allCount = (clone $baseQuery)->count();
        $saudiCount = (clone $baseQuery)->saudi()->count();
        $foreignCount = (clone $baseQuery)->foreign()->count();

        return [
            'saudi' => Tab::make(__('employees.tabs.saudi'))
                ->modifyQueryUsing(fn (Builder $query) => $query->saudi())
                ->badge($saudiCount)
                ->badgeColor('success'),

            'foreign' => Tab::make(__('employees.tabs.foreign'))
                ->modifyQueryUsing(fn (Builder $query) => $query->foreign())
                ->badge($foreignCount)
                ->badgeColor('info'),

            'all' => Tab::make(__('employees.tabs.all'))
                ->badge($allCount)
                ->badgeColor('gray'),
        ];
    }
}
