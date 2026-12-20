<?php

namespace App\Filament\Pages;

use App\Filament\Resources\AttendanceDevices\AttendanceDeviceResource;
use App\Filament\Resources\Mail\MailExclusionKeywords\MailExclusionKeywordResource;
use App\Filament\Resources\Mail\MailImportanceKeywords\MailImportanceKeywordResource;
use App\Filament\Schemas\MailSettingsForm;
use App\Filament\Schemas\Settings\DatabaseResetTab;
use App\Filament\Schemas\Settings\GeneralSettingsTabs;
use App\Filament\Schemas\Settings\SystemToolsTab;
use App\Models\Setting;
use App\Services\CompanyAuthorizationService;
use App\Services\DatabaseResetService;
use App\Services\Mail\MailAccessService;
use App\Services\Mail\MailSettingsService;
use App\Services\Payroll\SaudiPayrollPolicyService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

class ManageSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $slug = 'settings';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.manage-settings';

    public ?array $data = [];

    public static function canAccessGeneralSettings(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $auth = app(CompanyAuthorizationService::class);

        return $user->isSuperAdmin()
            || $auth->hasExplicitPermission($user, 'view_any_setting')
            || $auth->hasExplicitPermission($user, 'manage_settings')
            || $auth->hasExplicitPermission($user, 'update_setting');
    }

    public static function canEditGeneralSettings(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $auth = app(CompanyAuthorizationService::class);

        return $user->isSuperAdmin()
            || $auth->hasExplicitPermission($user, 'manage_settings')
            || $auth->hasExplicitPermission($user, 'update_setting');
    }

    public static function canResetDatabase(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin()
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'reset_database');
    }

    public static function canAccessLogViewer(): bool
    {
        return Route::has('log-viewer.index') && (auth()->user()?->isSuperAdmin() ?? false);
    }

    public static function canAccessMailTab(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        return MailAccessService::canAdministerAllMail($user)
            || MailImportanceKeywordResource::canViewAny()
            || MailExclusionKeywordResource::canViewAny();
    }

    public static function canAccess(): bool
    {
        return static::canAccessGeneralSettings()
            || ManageTranslations::canAccess()
            || static::canAccessMailTab()
            || AttendanceDeviceResource::canViewAny();
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.system_settings_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('navigation.general_settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('settings.plural');
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function mount(): void
    {
        $settings = Setting::all()->pluck('value', 'key')->toArray();

        if (auth()->user() && MailAccessService::canAdministerAllMail(auth()->user())) {
            $settings = array_replace($settings, MailSettingsService::values());
        }

        $settings['saudi_payroll_default_days'] = SaudiPayrollPolicyService::getGlobalDefaultDays();
        $settings[RenewalDocumentRegistry::SETTING_LEAD_DAYS] = RenewalDocumentRegistry::leadDays();
        $settings[RenewalDocumentRegistry::SETTING_DEADLINE_DAYS] = RenewalDocumentRegistry::deadlineDays();
        $settings[RenewalDocumentRegistry::SETTING_TASK_WEIGHT] = RenewalDocumentRegistry::taskWeight();
        $settings[RenewalDocumentRegistry::SETTING_LATE_COMPLETION_PERCENTAGE] = RenewalDocumentRegistry::lateCompletionPercentage();
        $settings[RenewalDocumentRegistry::SETTING_TRACKING_START_DATE] = RenewalDocumentRegistry::trackingStartDate();

        $this->form->fill($settings);
    }

    public function form(Schema $schema): Schema
    {
        $canAccessGeneralSettings = static::canAccessGeneralSettings();
        $canEdit = static::canEditGeneralSettings();

        return $schema
            ->components([
                Tabs::make('settings_tabs')
                    ->tabs([
                        ...GeneralSettingsTabs::make(
                            $canAccessGeneralSettings,
                            $canEdit,
                            fn ($get) => $this->testGeminiConnection($get),
                        ),
                        Tab::make('mail')
                            ->id('mail')
                            ->key('mail', isInheritable: false)
                            ->label(__('mail_inbox.actions.settings'))
                            ->icon('heroicon-m-envelope')
                            ->visible(fn (): bool => static::canAccessMailTab())
                            ->schema(MailSettingsForm::configure(Schema::make($this))),
                        SystemToolsTab::make(),
                        DatabaseResetTab::make(fn (string $moduleKey) => $this->performModuleReset($moduleKey)),
                    ])
                    ->persistTab()
                    ->persistTabInQueryString('tab')
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    public function getFormActions(): array
    {
        if (! static::canEditGeneralSettings()) {
            return [];
        }

        return [
            Action::make('save')
                ->label(__('settings.manage.save_changes'))
                ->icon('heroicon-m-check')
                ->color('primary')
                ->submit('saveSettings')
                ->keyBindings(['mod+s']),
        ];
    }

    public function saveSettings(): void
    {
        $user = auth()->user();
        $canEditGeneral = static::canEditGeneralSettings();
        $canEditMail = $user && MailAccessService::canAdministerAllMail($user);

        abort_unless($canEditGeneral || $canEditMail, 403);

        $formData = $this->form->getState();

        $mailKeys = array_keys(MailSettingsService::values());
        $mailData = Arr::only($formData, $mailKeys);
        if ($canEditMail && $mailData !== []) {
            MailSettingsService::save($mailData);
        }

        if (! $canEditGeneral) {
            Notification::make()
                ->title(__('settings.manage.save_success'))
                ->success()
                ->send();

            return;
        }

        if (array_key_exists('saudi_payroll_default_days', $formData) && SaudiPayrollPolicyService::canEditGlobalDefaultDays($user)) {
            SaudiPayrollPolicyService::setGlobalDefaultDays((int) $formData['saudi_payroll_default_days'], $user);
        }

        $formData = Arr::except($formData, array_merge($mailKeys, ['saudi_payroll_default_days']));

        foreach ($formData as $key => $value) {
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => $value]
            );

            Cache::forget("setting_{$key}");
            Cache::forget("setting_is_active_{$key}");
        }

        Cache::forget('settings_all');

        Notification::make()
            ->title(__('settings.manage.save_success'))
            ->success()
            ->send();
    }

    /**
     * Test connection to Google Gemini AI API with currently selected key and model.
     */
    public function testGeminiConnection($get = null): void
    {
        $apiKey = is_callable($get) ? $get('gemini_api_key') : ($this->data['gemini_api_key'] ?? null);
        $model = is_callable($get) ? $get('gemini_model') : ($this->data['gemini_model'] ?? null);

        if (blank($apiKey)) {
            $apiKey = Setting::getGeminiApiKey();
        }

        if (blank($model)) {
            $model = Setting::getGeminiModel();
        }

        if (blank($apiKey)) {
            Notification::make()
                ->title(__('settings.manage.ai.no_api_key_title'))
                ->body(__('settings.manage.ai.no_api_key_body'))
                ->warning()
                ->send();

            return;
        }

        try {
            $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";
            $response = Http::timeout(15)->post($endpoint, [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => 'Hello, respond with SUCCESS only.'],
                        ],
                    ],
                ],
            ]);

            if ($response->successful()) {
                Notification::make()
                    ->title(__('settings.manage.ai.test_success_title'))
                    ->body(__('settings.manage.ai.test_success_body', ['model' => $model]))
                    ->success()
                    ->duration(8000)
                    ->send();
            } else {
                $rawError = $response->json('error.message') ?? ('HTTP '.$response->status());
                $formattedError = $this->formatGeminiErrorMessage($rawError);

                Notification::make()
                    ->title(__('settings.manage.ai.test_failed_title'))
                    ->body(__('settings.manage.ai.test_failed_body', ['error' => $formattedError]))
                    ->danger()
                    ->duration(12000)
                    ->send();
            }
        } catch (\Throwable $e) {
            Notification::make()
                ->title(__('settings.manage.ai.test_error_title'))
                ->body($e->getMessage())
                ->danger()
                ->duration(12000)
                ->send();
        }
    }

    /**
     * Translate Google API error messages to user-friendly Arabic/English messages.
     */
    protected function formatGeminiErrorMessage(string $rawError): string
    {
        if (str_contains($rawError, 'API key not valid') || str_contains($rawError, 'API_KEY_INVALID')) {
            return __('settings.manage.ai.errors.invalid_api_key');
        }

        if (str_contains($rawError, 'exceeded your current quota') || str_contains($rawError, 'RESOURCE_EXHAUSTED')) {
            return __('settings.manage.ai.errors.quota_exceeded');
        }

        if (str_contains($rawError, 'is no longer available') || str_contains($rawError, 'not found')) {
            return __('settings.manage.ai.errors.model_not_found');
        }

        if (str_contains($rawError, 'PERMISSION_DENIED')) {
            return __('settings.manage.ai.errors.permission_denied');
        }

        return $rawError;
    }

    /**
     * Wipe all operational database records while preserving admin users and settings.
     */
    public function performDatabaseReset(): void
    {
        abort_unless(static::canResetDatabase(), 403);

        try {
            $result = DatabaseResetService::resetDatabase();

            Notification::make()
                ->title(__('settings.manage.database_reset.success_title'))
                ->body(__('settings.manage.database_reset.success_body', [
                    'tables' => $result['truncated_tables_count'],
                    'admins' => $result['preserved_admins'],
                ]))
                ->success()
                ->duration(10000)
                ->send();

            $this->redirect(static::getUrl());
        } catch (\Throwable $e) {
            Notification::make()
                ->title(__('settings.manage.database_reset.failed_title'))
                ->body($e->getMessage())
                ->danger()
                ->duration(12000)
                ->send();
        }
    }

    /**
     * Wipe specific module operational records while preserving other data.
     */
    public function performModuleReset(string $moduleKey): void
    {
        abort_unless(static::canResetDatabase(), 403);

        try {
            $result = DatabaseResetService::resetModule($moduleKey);

            $moduleName = __('settings.manage.database_reset.modules.'.$moduleKey.'.title');

            Notification::make()
                ->title(__('settings.manage.database_reset.module_success_title', ['module' => $moduleName]))
                ->body(__('settings.manage.database_reset.module_success_body', [
                    'module' => $moduleName,
                    'tables' => $result['truncated_tables_count'],
                ]))
                ->success()
                ->duration(8000)
                ->send();

            $this->redirect(static::getUrl());
        } catch (\Throwable $e) {
            Notification::make()
                ->title(__('settings.manage.database_reset.failed_title'))
                ->body($e->getMessage())
                ->danger()
                ->duration(12000)
                ->send();
        }
    }
}
