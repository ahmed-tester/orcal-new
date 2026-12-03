<?php

namespace App\Services\Panel;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\DocumentRenewals;
use App\Filament\Pages\MyTasks;
use App\Filament\Pages\NotificationsReport;
use App\Filament\Pages\ViewEmployeeProfile;
use App\Filament\Resources\Attendance\AttendanceResource;
use App\Filament\Resources\Attendance\Pages\AttendanceSummary;
use App\Filament\Resources\Leaves\LeaveResource;
use App\Filament\Resources\Mail\MailMessages\MailMessageResource;
use App\Filament\Resources\TaskAssignments\TaskAssignmentResource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Lang;
use Throwable;

class DashboardModulesService
{
    public function __construct(
        protected DashboardAccessService $accessService,
    ) {}

    /**
     * Build authorized module cards and fallback "My Permissions" card data.
     *
     * @return array{
     *     modules: list<array{key: string, label: string, description: string, url: string, icon: string, color: string}>,
     *     permissions_fallback: ?array{permissions: list<string>}
     * }
     */
    public function getModuleCardsAndPermissionsFallback(?User $user): array
    {
        if (! $user) {
            return ['modules' => [], 'permissions_fallback' => null];
        }

        $modules = [];
        $seenUrls = [];

        $registerModuleCard = function (string $key, string $label, string $description, ?string $url, string $icon, string $color = 'primary') use (&$modules, &$seenUrls): void {
            if (! is_string($url) || $url === '' || isset($seenUrls[$url])) {
                return;
            }
            $seenUrls[$url] = true;
            $modules[] = [
                'key' => $key,
                'label' => $label,
                'description' => $description,
                'url' => $url,
                'icon' => $icon,
                'color' => $color,
            ];
        };

        $this->appendCoreModuleCards($registerModuleCard);
        $this->appendDiscoveredModuleCards($registerModuleCard);

        $permissionsFallback = null;
        if ($modules === []
            && ! $this->accessService->canViewManagementStats($user)
            && ! $this->accessService->canViewFinancialStats($user)
        ) {
            $permissionsFallback = $this->buildMyPermissionsCard($user);
        }

        return [
            'modules' => $modules,
            'permissions_fallback' => $permissionsFallback,
        ];
    }

    protected function appendCoreModuleCards(callable $registerModuleCard): void
    {
        $resolvedGroups = [];

        foreach ($this->coreModuleDefinitions() as $definition) {
            $group = $definition['group'] ?? $definition['key'];
            if (isset($resolvedGroups[$group]) || ! $this->passesAccessCheck($definition['check'])) {
                continue;
            }

            $url = $this->resolveRouteUrl($definition['url']);
            if ($url === null) {
                continue;
            }

            $resolvedGroups[$group] = true;
            $registerModuleCard(
                $definition['key'],
                (string) ($definition['label'])(),
                $definition['description'],
                $url,
                $definition['icon'],
                $definition['color']
            );
        }
    }

    /**
     * Declarative map of core module cards (ordered by precedence per group).
     *
     * @return list<array{
     *     key: string,
     *     group?: string,
     *     check: callable(): bool,
     *     label: callable(): string,
     *     description: string,
     *     url: callable(): string,
     *     icon: string,
     *     color: string
     * }>
     */
    protected function coreModuleDefinitions(): array
    {
        return [
            [
                'key' => 'my_tasks',
                'check' => fn () => MyTasks::canAccess(),
                'label' => fn () => MyTasks::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.my_tasks_desc'),
                'url' => fn () => MyTasks::getUrl(),
                'icon' => 'heroicon-o-clipboard-document-check',
                'color' => 'success',
            ],
            [
                'key' => 'task_assignments',
                'check' => fn () => TaskAssignmentResource::canAccess() && TaskAssignmentResource::canViewAny(),
                'label' => fn () => TaskAssignmentResource::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.task_assignments_desc'),
                'url' => fn () => TaskAssignmentResource::getUrl('index'),
                'icon' => 'heroicon-o-clipboard-document-list',
                'color' => 'info',
            ],
            [
                'key' => 'attendance_summary',
                'group' => 'attendance',
                'check' => fn () => AttendanceSummary::canAccess(),
                'label' => fn () => __('attendance.summary.title'),
                'description' => __('dashboard.shortcuts.attendance_desc'),
                'url' => fn () => AttendanceSummary::getUrl(),
                'icon' => 'heroicon-o-clock',
                'color' => 'primary',
            ],
            [
                'key' => 'attendance',
                'group' => 'attendance',
                'check' => fn () => AttendanceResource::canAccess() && AttendanceResource::canViewAny(),
                'label' => fn () => AttendanceResource::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.attendance_desc'),
                'url' => fn () => AttendanceResource::getUrl('index'),
                'icon' => 'heroicon-o-clock',
                'color' => 'primary',
            ],
            [
                'key' => 'attendance_create',
                'group' => 'attendance',
                'check' => fn () => AttendanceResource::canCreate() && array_key_exists('create', AttendanceResource::getPages()),
                'label' => fn () => AttendanceResource::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.create_action_desc'),
                'url' => fn () => AttendanceResource::getUrl('create'),
                'icon' => 'heroicon-o-clock',
                'color' => 'primary',
            ],
            [
                'key' => 'leaves',
                'group' => 'leaves',
                'check' => fn () => LeaveResource::canAccess() && LeaveResource::canViewAny(),
                'label' => fn () => LeaveResource::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.leaves_desc'),
                'url' => fn () => LeaveResource::getUrl('index'),
                'icon' => 'heroicon-o-calendar-days',
                'color' => 'warning',
            ],
            [
                'key' => 'leaves_create',
                'group' => 'leaves',
                'check' => fn () => LeaveResource::canCreate(),
                'label' => fn () => LeaveResource::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.create_action_desc'),
                'url' => fn () => LeaveResource::getUrl('create'),
                'icon' => 'heroicon-o-calendar-days',
                'color' => 'warning',
            ],
            [
                'key' => 'document_renewals',
                'check' => fn () => DocumentRenewals::canAccess(),
                'label' => fn () => DocumentRenewals::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.document_renewals_desc'),
                'url' => fn () => DocumentRenewals::getUrl(),
                'icon' => 'heroicon-o-document-duplicate',
                'color' => 'warning',
            ],
            [
                'key' => 'mail_messages',
                'check' => fn () => MailMessageResource::canAccess() && MailMessageResource::canViewAny(),
                'label' => fn () => MailMessageResource::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.mail_desc'),
                'url' => fn () => MailMessageResource::getUrl('index'),
                'icon' => 'heroicon-o-envelope',
                'color' => 'info',
            ],
            [
                'key' => 'notifications_report',
                'check' => fn () => NotificationsReport::canAccess(),
                'label' => fn () => NotificationsReport::getNavigationLabel(),
                'description' => __('dashboard.shortcuts.notifications_report_desc'),
                'url' => fn () => NotificationsReport::getUrl(),
                'icon' => 'heroicon-o-bell-alert',
                'color' => 'danger',
            ],
        ];
    }

    protected function appendDiscoveredModuleCards(callable $registerModuleCard): void
    {
        $panel = Filament::getCurrentPanel();
        if (! $panel) {
            return;
        }

        $coreResources = [
            TaskAssignmentResource::class,
            AttendanceResource::class,
            LeaveResource::class,
            MailMessageResource::class,
        ];

        foreach ($panel->getResources() as $resourceClass) {
            if (in_array($resourceClass, $coreResources, true)) {
                continue;
            }

            if ($this->passesAccessCheck(fn () => $resourceClass::canAccess() && $resourceClass::canViewAny())) {
                $registerModuleCard(
                    'resource_'.class_basename($resourceClass),
                    (string) $resourceClass::getNavigationLabel(),
                    __('dashboard.shortcuts.open_module_desc'),
                    $this->resolveRouteUrl(fn () => $resourceClass::getUrl('index')),
                    $this->resolveModuleIcon($resourceClass::getNavigationIcon()),
                    'gray'
                );
            } elseif ($this->passesAccessCheck(fn () => $resourceClass::canCreate()) && array_key_exists('create', $resourceClass::getPages())) {
                $registerModuleCard(
                    'resource_create_'.class_basename($resourceClass),
                    (string) $resourceClass::getNavigationLabel(),
                    __('dashboard.shortcuts.create_action_desc'),
                    $this->resolveRouteUrl(fn () => $resourceClass::getUrl('create')),
                    $this->resolveModuleIcon($resourceClass::getNavigationIcon()),
                    'gray'
                );
            }
        }

        $excludedPages = [
            Dashboard::class,
            MyTasks::class,
            DocumentRenewals::class,
            NotificationsReport::class,
            ViewEmployeeProfile::class,
        ];

        foreach ($panel->getPages() as $pageClass) {
            if (in_array($pageClass, $excludedPages, true)) {
                continue;
            }

            if ($this->passesAccessCheck(fn () => $pageClass::canAccess())) {
                $registerModuleCard(
                    'page_'.class_basename($pageClass),
                    (string) $pageClass::getNavigationLabel(),
                    __('dashboard.shortcuts.open_page_desc'),
                    $this->resolveRouteUrl(fn () => $pageClass::getUrl()),
                    $this->resolveModuleIcon($pageClass::getNavigationIcon()),
                    'gray'
                );
            }
        }
    }

    /**
     * @return ?array{permissions: list<string>}
     */
    protected function buildMyPermissionsCard(User $user): ?array
    {
        $permissionNames = $user->getAllPermissions()
            ->pluck('name')
            ->unique()
            ->values()
            ->all();

        if ($permissionNames === []) {
            return null;
        }

        $translated = array_map(function (string $name): string {
            $key = 'permissions.'.$name;

            return Lang::has($key) ? __($key) : str_replace('_', ' ', $name);
        }, $permissionNames);

        return ['permissions' => $translated];
    }

    protected function passesAccessCheck(callable $callback): bool
    {
        try {
            return (bool) $callback();
        } catch (Throwable) {
            return false;
        }
    }

    protected function resolveRouteUrl(callable $callback): ?string
    {
        try {
            $url = $callback();

            return is_string($url) && $url !== '' ? $url : null;
        } catch (Throwable) {
            return null;
        }
    }

    protected function resolveModuleIcon(mixed $icon): string
    {
        return is_string($icon) && $icon !== '' ? $icon : 'heroicon-o-squares-2x2';
    }
}
