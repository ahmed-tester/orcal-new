<?php

namespace App\Filament\Schemas\Settings;

use App\Filament\Pages\ManageSettings;
use App\Filament\Pages\ManageTranslations;
use App\Filament\Pages\NavigationOrderPage;
use App\Filament\Resources\AttendanceDevices\AttendanceDeviceResource;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Support\Facades\Route;

class SystemToolsTab
{
    public static function make(): Tab
    {
        return Tab::make('system_tools')
            ->label(__('settings.manage.system_tools.tab_label'))
            ->icon('heroicon-m-wrench-screwdriver')
            ->visible(fn (): bool => ManageTranslations::canAccess() || NavigationOrderPage::canAccess() || ManageSettings::canAccessLogViewer() || AttendanceDeviceResource::canViewAny())
            ->schema([
                Section::make(__('settings.manage.system_tools.section_title'))
                    ->description(__('settings.manage.system_tools.section_desc'))
                    ->icon('heroicon-o-wrench-screwdriver')
                    ->schema([
                        Grid::make([
                            'default' => 1,
                            'md' => 2,
                            'xl' => 3,
                        ])
                            ->extraAttributes(['class' => 'equal-height-grid'])
                            ->schema([
                                Section::make(__('settings.manage.system_tools.translations.title'))
                                    ->description(__('settings.manage.system_tools.translations.desc'))
                                    ->icon('heroicon-o-language')
                                    ->visible(fn (): bool => ManageTranslations::canAccess())
                                    ->schema([
                                        Actions::make([
                                            Action::make('open_translations')
                                                ->label(__('settings.manage.system_tools.translations.button'))
                                                ->icon('heroicon-o-language')
                                                ->color('primary')
                                                ->url(fn (): string => ManageTranslations::getUrl()),
                                        ]),
                                    ]),

                                Section::make(__('settings.manage.system_tools.navigation_order.title'))
                                    ->description(__('settings.manage.system_tools.navigation_order.desc'))
                                    ->icon('heroicon-o-queue-list')
                                    ->visible(fn (): bool => NavigationOrderPage::canAccess())
                                    ->schema([
                                        Actions::make([
                                            Action::make('open_navigation_order')
                                                ->label(__('settings.manage.system_tools.navigation_order.button'))
                                                ->icon('heroicon-o-queue-list')
                                                ->color('primary')
                                                ->url(fn (): string => NavigationOrderPage::getUrl()),
                                        ]),
                                    ]),

                                Section::make(__('settings.manage.system_tools.log_viewer.title'))
                                    ->description(__('settings.manage.system_tools.log_viewer.desc'))
                                    ->icon('heroicon-o-bug-ant')
                                    ->visible(fn (): bool => ManageSettings::canAccessLogViewer())
                                    ->schema([
                                        Actions::make([
                                            Action::make('open_log_viewer')
                                                ->label(__('settings.manage.system_tools.log_viewer.button'))
                                                ->icon('heroicon-o-bug-ant')
                                                ->color('gray')
                                                ->url(fn (): string => Route::has('log-viewer.index') ? route('log-viewer.index') : '#')
                                                ->openUrlInNewTab(),
                                        ]),
                                    ]),

                                Section::make(__('settings.manage.system_tools.attendance_devices.title'))
                                    ->description(__('settings.manage.system_tools.attendance_devices.desc'))
                                    ->icon('heroicon-o-finger-print')
                                    ->visible(fn (): bool => AttendanceDeviceResource::canViewAny())
                                    ->schema([
                                        Actions::make([
                                            Action::make('open_attendance_devices')
                                                ->label(__('settings.manage.system_tools.attendance_devices.button'))
                                                ->icon('heroicon-o-finger-print')
                                                ->color('primary')
                                                ->url(fn (): string => AttendanceDeviceResource::getUrl('index')),
                                        ]),
                                    ]),
                            ]),
                    ]),
            ]);
    }
}
