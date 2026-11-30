<?php

namespace App\Filament\Resources\Owners\Schemas;

use App\Enums\GeneralStatus;
use App\Filament\Resources\Owners\Pages\CreateOwner;
use App\Models\Owner;
use App\Models\Setting;
use App\Models\User;
use App\Services\CompanyFormService;
use App\Services\Owners\OwnerFormService;
use App\Services\PersonCapacityService;
use App\Services\PhoneService;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class OwnerForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('owners.sections.info'))
                    ->columns(3)
                    ->schema([
                        ...OwnerFormService::makeRegistrationFields(),

                        TextInput::make('user_name')
                            ->label(__('owners.fields.name'))
                            ->required(),

                        TextInput::make('name_en')
                            ->label(__('owners.fields.name_en'))
                            ->placeholder(__('owners.fields.name_en_placeholder'))
                            ->maxLength(255),

                        TextInput::make('user_email')
                            ->label(__('owners.fields.email'))
                            ->email()
                            ->required()
                            ->unique(User::class, 'email', ignoreRecord: false, modifyRuleUsing: PersonCapacityService::ignoreLinkedUserRule('owner')),

                        PhoneService::makeFormField('user_phone', __('owners.fields.phone'), required: true)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn ($state, callable $set) => $set('user_phone', PhoneService::normalize($state) ?? $state))
                            ->unique(User::class, 'phone', ignoreRecord: false, modifyRuleUsing: PersonCapacityService::ignoreLinkedUserRule('owner')),

                        TextInput::make('user_password')
                            ->label(__('owners.fields.password'))
                            ->password()
                            ->revealable()
                            ->required(fn ($get, $livewire) => $livewire instanceof CreateOwner && $get('registration_source') !== 'from_saudi_employee')
                            ->helperText(OwnerFormService::getPasswordHelperText()),

                        CompanyFormService::makeCompanySelect('company_id', __('owners.fields.company'))
                            ->required(),

                        TextInput::make('national_id')
                            ->label(__('owners.fields.national_id')),

                        PersonCapacityService::makeFormField('owner'),

                        TextInput::make('nationality')
                            ->label(__('owners.fields.nationality')),

                        DatePicker::make('birth_date')
                            ->label(__('owners.fields.birth_date'))
                            ->native(false),

                        TextInput::make('ownership_percentage')
                            ->label(__('owners.fields.ownership_percentage'))
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->suffix('%')
                            ->default(fn (Get $get): float => Owner::getRemainingOwnershipPercentage($get('company_id') ? (int) $get('company_id') : null))
                            ->helperText(fn (Get $get, ?Owner $record): ?string => $get('company_id')
                                ? __('owners.fields.ownership_percentage_helper', [
                                    'remaining' => number_format(Owner::getRemainingOwnershipPercentage((int) $get('company_id'), $record?->id), 2),
                                ])
                                : null)
                            ->rule(function (Get $get, ?Owner $record): Closure {
                                return function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                    $status = $get('status');
                                    $statusValue = $status instanceof GeneralStatus
                                        ? $status->value
                                        : ($status ?? GeneralStatus::ACTIVE->value);

                                    if ($statusValue !== GeneralStatus::ACTIVE->value) {
                                        return;
                                    }

                                    $companyId = $get('company_id') ? (int) $get('company_id') : null;
                                    if (! $companyId || $value === null || $value === '') {
                                        return;
                                    }

                                    $percentage = round((float) $value, 2);
                                    if ($percentage < 0 || $percentage > 100) {
                                        $fail(__('owners.fields.errors.ownership_percentage_range'));

                                        return;
                                    }

                                    if ($record && $record->exists) {
                                        $originalStatus = $record->status instanceof GeneralStatus
                                            ? $record->status->value
                                            : ($record->status ?? GeneralStatus::ACTIVE->value);

                                        if ((int) $record->company_id === $companyId
                                            && $originalStatus === $statusValue
                                            && round((float) ($record->ownership_percentage ?? 0), 2) === $percentage) {
                                            return;
                                        }
                                    }

                                    if ($percentage <= 0) {
                                        return;
                                    }

                                    $remaining = Owner::getRemainingOwnershipPercentage($companyId, $record?->id);
                                    if ($percentage > $remaining) {
                                        $fail(__('owners.fields.errors.ownership_percentage_exceeded', [
                                            'remaining' => number_format($remaining, 2),
                                        ]));
                                    }
                                };
                            }),

                        DatePicker::make('employment_date')
                            ->label(__('owners.fields.employment_date'))
                            ->native(false)
                            ->required(),

                        DatePicker::make('termination_date')
                            ->label(__('owners.fields.termination_date'))
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set) {
                                if (! empty($state)) {
                                    $set('status', 'inactive');
                                }
                            }),

                        Select::make('status')
                            ->label(__('owners.fields.status'))
                            ->options(__('owners.statuses'))
                            ->default('active'),

                        TextInput::make('address')
                            ->label(__('owners.fields.address')),

                        FileUpload::make('image')
                            ->label(__('owners.fields.image'))
                            ->disk('public')
                            ->directory('owners/images')
                            ->image()
                            ->maxSize(Setting::getMaxUploadSizeKb())
                            ->columnSpanFull(),
                    ]),

                Section::make(__('owners.sections.financial_info'))
                    ->icon('heroicon-o-banknotes')
                    ->columns(['sm' => 2, 'lg' => 4])
                    ->schema(OwnerFormService::makeFinancialFields()),
            ]);
    }
}
