<?php

namespace App\Filament\Schemas\Settings;

use App\Services\Payroll\SaudiPayrollPolicyService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;

class GeneralSettingsTabs
{
    /**
     * @return array<int, Tab>
     */
    public static function make(bool $canAccessGeneralSettings, bool $canEdit, Closure $onTestGemini): array
    {
        return [
            static::generalTab($canAccessGeneralSettings, $canEdit),
            static::alertsTab($canAccessGeneralSettings, $canEdit),
            static::uploadsTab($canAccessGeneralSettings, $canEdit),
            static::aiTab($canAccessGeneralSettings, $canEdit, $onTestGemini),
        ];
    }

    protected static function generalTab(bool $visible, bool $canEdit): Tab
    {
        return Tab::make('general')
            ->label(__('settings.groups.general'))
            ->icon('heroicon-m-cog-6-tooth')
            ->visible($visible)
            ->schema([
                Section::make(__('settings.groups.general'))
                    ->description(__('settings.manage.general.section_desc'))
                    ->icon('heroicon-o-building-office')
                    ->columns(2)
                    ->schema([
                        TextInput::make('site_name')
                            ->label(__('settings.manage.general.site_name'))
                            ->helperText(__('settings.manage.general.site_name_helper'))
                            ->required()
                            ->columnSpan(2)
                            ->disabled(! $canEdit),

                        TextInput::make('company_phone')
                            ->label(__('settings.manage.general.company_phone'))
                            ->helperText(__('settings.manage.general.company_phone_helper'))
                            ->tel()
                            ->disabled(! $canEdit),

                        TextInput::make('company_email')
                            ->label(__('settings.manage.general.company_email'))
                            ->helperText(__('settings.manage.general.company_email_helper'))
                            ->email()
                            ->disabled(! $canEdit),

                        TextInput::make('saudi_payroll_default_days')
                            ->label(__('settings.manage.payroll_attendance.default_days'))
                            ->helperText(__('settings.manage.payroll_attendance.default_days_helper'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(31)
                            ->default(26)
                            ->disabled(fn (): bool => ! SaudiPayrollPolicyService::canEditGlobalDefaultDays(auth()->user())),
                    ]),
            ]);
    }

    protected static function alertsTab(bool $visible, bool $canEdit): Tab
    {
        return Tab::make('alerts')
            ->label(__('settings.groups.alerts'))
            ->icon('heroicon-m-bell-alert')
            ->visible($visible)
            ->schema([
                Section::make(__('settings.groups.alerts'))
                    ->description(__('settings.manage.alerts.section_desc'))
                    ->icon('heroicon-o-clock')
                    ->columns(3)
                    ->schema([
                        TextInput::make('iqama_alert_first_days')
                            ->label(__('settings.manage.alerts.iqama_alert_first_days'))
                            ->helperText(__('settings.manage.alerts.iqama_alert_first_days_helper'))
                            ->numeric()
                            ->minValue(1)
                            ->default(90)
                            ->disabled(! $canEdit),

                        TextInput::make('iqama_alert_second_days')
                            ->label(__('settings.manage.alerts.iqama_alert_second_days'))
                            ->helperText(__('settings.manage.alerts.iqama_alert_second_days_helper'))
                            ->numeric()
                            ->minValue(1)
                            ->default(60)
                            ->disabled(! $canEdit),

                        TextInput::make('iqama_alert_third_days')
                            ->label(__('settings.manage.alerts.iqama_alert_third_days'))
                            ->helperText(__('settings.manage.alerts.iqama_alert_third_days_helper'))
                            ->numeric()
                            ->minValue(1)
                            ->default(30)
                            ->disabled(! $canEdit),
                    ]),

                Section::make(__('document_renewals.settings.section_title'))
                    ->description(__('document_renewals.settings.section_desc'))
                    ->icon('heroicon-o-document-check')
                    ->columns(3)
                    ->schema([
                        TextInput::make(RenewalDocumentRegistry::SETTING_LEAD_DAYS)
                            ->label(__('document_renewals.settings.lead_days'))
                            ->helperText(__('document_renewals.settings.lead_days_helper'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(365)
                            ->default(0)
                            ->disabled(! $canEdit),

                        TextInput::make(RenewalDocumentRegistry::SETTING_DEADLINE_DAYS)
                            ->label(__('document_renewals.settings.deadline_days'))
                            ->helperText(__('document_renewals.settings.deadline_days_helper'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(180)
                            ->default(7)
                            ->disabled(! $canEdit),

                        TextInput::make(RenewalDocumentRegistry::SETTING_TASK_WEIGHT)
                            ->label(__('document_renewals.settings.task_weight'))
                            ->helperText(__('document_renewals.settings.task_weight_helper'))
                            ->numeric()
                            ->minValue(0.01)
                            ->maxValue(100)
                            ->default(10)
                            ->disabled(! $canEdit),

                        TextInput::make(RenewalDocumentRegistry::SETTING_LATE_COMPLETION_PERCENTAGE)
                            ->label(__('document_renewals.settings.late_completion_percentage'))
                            ->helperText(__('document_renewals.settings.late_completion_percentage_helper'))
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->suffix('%')
                            ->default(50)
                            ->disabled(! $canEdit),

                        DatePicker::make(RenewalDocumentRegistry::SETTING_TRACKING_START_DATE)
                            ->label(__('document_renewals.settings.tracking_start_date'))
                            ->helperText(__('document_renewals.settings.tracking_start_date_helper'))
                            ->nullable()
                            ->disabled(! $canEdit),
                    ]),
            ]);
    }

    protected static function uploadsTab(bool $visible, bool $canEdit): Tab
    {
        return Tab::make('uploads')
            ->label(__('settings.groups.uploads'))
            ->icon('heroicon-m-document-arrow-up')
            ->visible($visible)
            ->schema([
                Section::make(__('settings.groups.uploads'))
                    ->description(__('settings.manage.uploads.section_desc'))
                    ->icon('heroicon-o-paper-clip')
                    ->columns(2)
                    ->schema([
                        TextInput::make('allowed_upload_extensions')
                            ->label(__('settings.manage.uploads.allowed_upload_extensions'))
                            ->helperText(__('settings.manage.uploads.allowed_upload_extensions_helper'))
                            ->default('pdf,jpg,jpeg,png')
                            ->required()
                            ->disabled(! $canEdit),

                        TextInput::make('max_upload_size_kb')
                            ->label(__('settings.manage.uploads.max_upload_size_kb'))
                            ->helperText(__('settings.manage.uploads.max_upload_size_kb_helper'))
                            ->numeric()
                            ->minValue(100)
                            ->default(5120)
                            ->required()
                            ->disabled(! $canEdit),
                    ]),
            ]);
    }

    protected static function aiTab(bool $visible, bool $canEdit, Closure $onTestGemini): Tab
    {
        return Tab::make('ai')
            ->label(__('settings.groups.ai'))
            ->icon('heroicon-m-sparkles')
            ->visible($visible)
            ->schema([
                Section::make(__('settings.groups.ai'))
                    ->description(__('settings.manage.ai.section_desc'))
                    ->icon('heroicon-o-cpu-chip')
                    ->headerActions([
                        Action::make('test_gemini_header')
                            ->label(__('settings.manage.ai.test_header_btn'))
                            ->icon('heroicon-m-bolt')
                            ->color('success')
                            ->action($onTestGemini),
                    ])
                    ->columns(2)
                    ->schema([
                        TextInput::make('gemini_api_key')
                            ->label(__('settings.manage.ai.gemini_api_key'))
                            ->helperText(__('settings.manage.ai.gemini_api_key_helper'))
                            ->password()
                            ->revealable()
                            ->live()
                            ->disabled(! $canEdit),

                        Select::make('gemini_model')
                            ->label(__('settings.manage.ai.gemini_model'))
                            ->helperText(__('settings.manage.ai.gemini_model_helper'))
                            ->options([
                                'gemini-4-argon' => __('settings.manage.ai.models.gemini_4_argon'),
                                'gemini-3.5-flash' => __('settings.manage.ai.models.gemini_3_5_flash'),
                                'gemini-3.6-flash' => __('settings.manage.ai.models.gemini_3_6_flash'),
                                'gemini-3.7-flash' => __('settings.manage.ai.models.gemini_3_7_flash'),
                                'gemini-3.8-flash' => __('settings.manage.ai.models.gemini_3_8_flash'),
                                'gemini-3.5-flash-lite' => __('settings.manage.ai.models.gemini_3_5_flash_lite'),
                            ])
                            ->default('gemini-3.5-flash')
                            ->required()
                            ->live()
                            ->disabled(! $canEdit),

                        Actions::make([
                            Action::make('test_gemini_btn')
                                ->label(__('settings.manage.ai.test_btn'))
                                ->icon('heroicon-m-check-badge')
                                ->color('success')
                                ->action($onTestGemini),
                        ])->columnSpanFull(),
                    ]),
            ]);
    }
}
