<?php

namespace App\Filament\Widgets;

use App\Services\Notifications\NotificationAlertsService;
use App\Services\Panel\DashboardAccessService;
use Filament\Widgets\Widget;

class NotificationsBannerWidget extends Widget
{
    protected string $view = 'filament.widgets.notifications-banner-widget';

    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    public array $counts = [];

    public static function canView(): bool
    {
        return app(DashboardAccessService::class)->canViewNotificationsBanner(auth()->user());
    }

    public function mount(): void
    {
        if (! static::canView()) {
            $this->counts = [];

            return;
        }

        $service = app(NotificationAlertsService::class);
        $this->counts = $service->getSummaryCounts();
    }

    public function getCounts(): array
    {
        if (! static::canView()) {
            return [];
        }

        return $this->counts;
    }
}
