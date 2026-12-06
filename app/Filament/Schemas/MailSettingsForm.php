<?php

namespace App\Filament\Schemas;

use App\Filament\Resources\Mail\MailExclusionKeywords\MailExclusionKeywordResource;
use App\Filament\Resources\Mail\MailImportanceKeywords\MailImportanceKeywordResource;
use App\Services\Mail\EmailClassifierService;
use App\Services\Mail\MailAccessService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class MailSettingsForm
{
    public static function configure(Schema $schema): Schema
    {
        $canAdministerAllMail = fn (): bool => auth()->user() && MailAccessService::canAdministerAllMail(auth()->user());

        return $schema->components([
            Section::make(__('mail_inbox.settings.ai_section'))
                ->description(__('mail_inbox.settings.ai_description'))
                ->icon('heroicon-o-sparkles')
                ->visible($canAdministerAllMail)
                ->columns(2)
                ->schema([
                    TextInput::make('mail_gemini_model')
                        ->label(__('mail_inbox.settings.mail_gemini_model'))
                        ->required()
                        ->helperText(__('mail_inbox.settings.shared_key')),
                    TextInput::make('mail_gemini_daily_limit')
                        ->label(__('mail_inbox.settings.mail_gemini_daily_limit'))
                        ->numeric()
                        ->minValue(0)
                        ->required()
                        ->helperText(__('mail_inbox.settings.daily_limit_hint')),
                    Action::make('test_mail_gemini')
                        ->label(__('mail_inbox.settings.test_gemini'))
                        ->icon('heroicon-m-beaker')
                        ->color('gray')
                        ->action(function (Get $get): void {
                            abort_unless(auth()->user() && MailAccessService::canAdministerAllMail(auth()->user()), 403);
                            $result = app(EmailClassifierService::class)->testConnection((string) $get('mail_gemini_model'));
                            Notification::make()
                                ->title($result['message'])
                                ->{$result['success'] ? 'success' : 'danger'}()
                                ->send();
                        }),
                ]),
            Grid::make([
                'default' => 1,
                'md' => 2,
            ])
                ->extraAttributes(['class' => 'equal-height-grid'])
                ->visible($canAdministerAllMail)
                ->schema([
                    Section::make(__('mail_inbox.settings.sync_section'))
                        ->description(__('mail_inbox.settings.sync_description'))
                        ->icon('heroicon-o-arrow-path')
                        ->schema([
                            TextInput::make('mail_escalation_hours')
                                ->label(__('mail_inbox.settings.mail_escalation_hours'))
                                ->numeric()
                                ->minValue(1)
                                ->required()
                                ->helperText(__('mail_inbox.settings.escalation_hint')),
                        ]),
                    Section::make(__('mail_inbox.settings.notifications_section'))
                        ->description(__('mail_inbox.settings.notifications_description'))
                        ->icon('heroicon-o-bell')
                        ->schema([
                            Toggle::make('mail_enable_email_notifications')
                                ->label(__('mail_inbox.settings.mail_enable_email_notifications'))
                                ->helperText(__('mail_inbox.settings.email_notifications_hint'))
                                ->live(),
                            TextInput::make('mail_notification_email')
                                ->label(__('mail_inbox.settings.mail_notification_email'))
                                ->email()
                                ->visible(fn (Get $get): bool => (bool) $get('mail_enable_email_notifications'))
                                ->required(fn (Get $get): bool => (bool) $get('mail_enable_email_notifications')),
                        ]),
                ]),
            Section::make(__('mail_inbox.settings.keywords_section'))
                ->description(__('mail_inbox.settings.keywords_description'))
                ->icon('heroicon-o-funnel')
                ->visible(fn (): bool => MailImportanceKeywordResource::canViewAny() || MailExclusionKeywordResource::canViewAny())
                ->schema([
                    Grid::make([
                        'default' => 1,
                        'md' => 2,
                    ])
                        ->extraAttributes(['class' => 'equal-height-grid'])
                        ->schema([
                        Section::make(__('mail_inbox.nav.importance_keywords'))
                            ->description(__('mail_inbox.settings.importance_keywords_desc'))
                            ->icon('heroicon-o-bookmark')
                            ->visible(fn (): bool => MailImportanceKeywordResource::canViewAny())
                            ->schema([
                                Actions::make([
                                    Action::make('open_mail_importance_keywords')
                                        ->label(__('mail_inbox.settings.open_importance_keywords'))
                                        ->icon('heroicon-o-bookmark')
                                        ->color('primary')
                                        ->url(fn (): string => MailImportanceKeywordResource::getUrl('index')),
                                ]),
                            ]),

                        Section::make(__('mail_inbox.nav.exclusion_keywords'))
                            ->description(__('mail_inbox.settings.exclusion_keywords_desc'))
                            ->icon('heroicon-o-no-symbol')
                            ->visible(fn (): bool => MailExclusionKeywordResource::canViewAny())
                            ->schema([
                                Actions::make([
                                    Action::make('open_mail_exclusion_keywords')
                                        ->label(__('mail_inbox.settings.open_exclusion_keywords'))
                                        ->icon('heroicon-o-no-symbol')
                                        ->color('gray')
                                        ->url(fn (): string => MailExclusionKeywordResource::getUrl('index')),
                                ]),
                            ]),
                    ]),
                ]),
        ]);
    }
}
