<?php

namespace App\Filament\Schemas\Settings;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;

class DatabaseResetTab
{
    /**
     * @var array<string, array{icon: string, checkbox: string}>
     */
    protected const MODULES = [
        'finance' => [
            'icon' => 'heroicon-o-banknotes',
            'checkbox' => 'confirm_finance_reset',
        ],
        'hr' => [
            'icon' => 'heroicon-o-user-group',
            'checkbox' => 'confirm_hr_reset',
        ],
        'contracts_offers' => [
            'icon' => 'heroicon-o-document-text',
            'checkbox' => 'confirm_contracts_reset',
        ],
        'tasks_violations' => [
            'icon' => 'heroicon-o-clipboard-document-check',
            'checkbox' => 'confirm_tasks_reset',
        ],
        'funds_rosca' => [
            'icon' => 'heroicon-o-arrows-right-left',
            'checkbox' => 'confirm_funds_reset',
        ],
        'asset_funds' => [
            'icon' => 'heroicon-o-archive-box',
            'checkbox' => 'confirm_asset_funds_reset',
        ],
        'companies_clients' => [
            'icon' => 'heroicon-o-building-office-2',
            'checkbox' => 'confirm_companies_reset',
        ],
    ];

    public static function make(Closure $onModuleReset): Tab
    {
        $cards = [];

        foreach (static::MODULES as $moduleKey => $config) {
            $prefix = "settings.manage.database_reset.modules.{$moduleKey}";

            $cards[] = Section::make(__("{$prefix}.title"))
                ->description(__("{$prefix}.desc"))
                ->icon($config['icon'])
                ->schema([
                    Actions::make([
                        Action::make("reset_{$moduleKey}")
                            ->label(__("{$prefix}.button"))
                            ->icon('heroicon-o-trash')
                            ->color('danger')
                            ->requiresConfirmation()
                            ->modalIcon('heroicon-o-exclamation-triangle')
                            ->modalHeading(__("{$prefix}.modal_heading"))
                            ->modalDescription(__("{$prefix}.modal_desc"))
                            ->modalSubmitActionLabel(__('settings.manage.database_reset.submit_label'))
                            ->form([
                                Checkbox::make($config['checkbox'])
                                    ->label(__("{$prefix}.checkbox"))
                                    ->required()
                                    ->accepted(),
                            ])
                            ->action(fn () => $onModuleReset($moduleKey)),
                    ]),
                ]);
        }

        return Tab::make('database_reset')
            ->label(__('settings.manage.database_reset.tab_label'))
            ->icon('heroicon-m-trash')
            ->visible(fn (): bool => auth()->user() !== null && (
                auth()->user()->isSuperAdmin()
                || app(\App\Services\CompanyAuthorizationService::class)->hasExplicitPermission(auth()->user(), 'reset_database')
            ))
            ->schema([
                Section::make(__('settings.manage.database_reset.modular_section_title'))
                    ->description(__('settings.manage.database_reset.modular_section_desc'))
                    ->icon('heroicon-o-squares-2x2')
                    ->schema([
                        Grid::make([
                            'default' => 1,
                            'md' => 2,
                            'xl' => 3,
                        ])
                            ->extraAttributes(['class' => 'equal-height-grid'])
                            ->schema($cards),
                    ]),
            ]);
    }
}
