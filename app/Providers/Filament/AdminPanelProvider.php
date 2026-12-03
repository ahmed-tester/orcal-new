<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\AssetStatsOverviewWidget;
use App\Filament\Widgets\DashboardEmptyStateWidget;
use App\Filament\Widgets\DashboardPermissionsStatWidget;
use App\Filament\Widgets\FinancialStatsOverviewWidget;
use App\Filament\Widgets\OverviewOperationalStatsWidget;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Filament\Widgets\TaskStatsOverviewWidget;
use App\Models\Setting;
use App\Services\Panel\NavigationOrderService;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('')
            // ->spa()
            ->resourceCreatePageRedirect('index')
            ->resourceEditPageRedirect('index')
            ->brandName(fn () => rescue(fn () => Setting::getActive('site_name') ?: Setting::getActive('system_name'), 'مجموعة فواز القابضة', false) ?: 'مجموعة فواز القابضة')
            ->login(Login::class)
            ->profile()
            ->colors([
                'primary' => Color::hex('#082c50ff'),
            ])
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->renderHook(
                PanelsRenderHook::PAGE_HEADER_ACTIONS_BEFORE,
                fn () => view('filament.back-button')
            )
            ->renderHook(
                PanelsRenderHook::PAGE_HEADER_ACTIONS_BEFORE,
                fn () => view('filament.favorite-button')
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => view('filament.custom-sidebar')
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => request()->is('*company-department-performance*')
                    ? new HtmlString('<link rel="stylesheet" href="'.asset('css/company-department-performance.css').'?v='.filemtime(public_path('css/company-department-performance.css')).'">')
                    : ''
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn () => view('filament.topbar-dual-date')
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn () => view('filament.sidebar-search')
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_START,
                fn () => view('filament.sidebar-favorites')
            )
            ->renderHook(
                TablesRenderHook::TOOLBAR_AFTER,
                fn () => view('filament.global-table-scrollbar')
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.directive-popup-hook')
            )
            ->navigationGroups(NavigationOrderService::navigationGroups())
            ->navigationItems([
                NavigationItem::make(fn () => __('navigation.system_logs') ?: 'سجل الأخطاء والعمليات')
                    ->key('system_logs')
                    ->url(fn (): string => Route::has('log-viewer.index') ? route('log-viewer.index') : '#')
                    ->icon('heroicon-o-bug-ant')
                    ->group(fn () => __('navigation.system_group'))
                    ->sort(99)
                    ->visible(fn (): bool => Route::has('log-viewer.index') && (auth()->user()?->isSuperAdminOrOwner() ?? false)),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                FinancialStatsOverviewWidget::class,
                StatsOverviewWidget::class,
                TaskStatsOverviewWidget::class,
                AssetStatsOverviewWidget::class,
                OverviewOperationalStatsWidget::class,
                DashboardPermissionsStatWidget::class,
                DashboardEmptyStateWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
