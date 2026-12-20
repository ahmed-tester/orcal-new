<?php

namespace App\Filament\Resources\Installments\Schemas;

use App\Enums\InstallmentStatus;
use App\Filament\Components\OrgSelect;
use App\Filament\Resources\InstallmentTypes\Schemas\InstallmentTypeForm;
use App\Models\Employee;
use App\Models\Guarantor;
use App\Services\CompanyFormService;
use App\Services\Installments\InstallmentTypeService;
use App\Services\PhoneService;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InstallmentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('finance.installments.sections.type_and_source'))
                    ->description(__('finance.installments.sections.type_and_source_desc'))
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->columns([
                        'default' => 1,
                        'lg' => 2,
                    ])
                    ->schema([
                        ToggleButtons::make('entry_mode')
                            ->label(__('finance.installments.approval.fields.entry_mode'))
                            ->options([
                                'prior_obligation' => __('finance.installments.approval.entry_modes.prior_obligation'),
                                'new_advance_disbursement' => __('finance.installments.approval.entry_modes.new_advance_disbursement'),
                            ])
                            ->icons([
                                'prior_obligation' => 'heroicon-m-document-text',
                                'new_advance_disbursement' => 'heroicon-m-banknotes',
                            ])
                            ->colors([
                                'prior_obligation' => 'info',
                                'new_advance_disbursement' => 'success',
                            ])
                            ->default('prior_obligation')
                            ->inline()
                            ->grouped()
                            ->required()
                            ->reactive()
                            ->visible(fn ($record) => $record === null)
                            ->afterStateUpdated(function ($state, callable $set, callable $get): void {
                                if ($state === 'new_advance_disbursement') {
                                    $set('transaction_type', 'advance');
                                    $set('down_payment', 0);
                                    static::syncComputedFinalDueDate($set, $get);
                                }
                            })
                            ->columnSpanFull()
                            ->extraAttributes([
                                'class' => '!w-full !max-w-full',
                            ]),

                        ToggleButtons::make('transaction_type')
                            ->label(__('finance.installments.fields.transaction_type'))
                            ->options([
                                'installment' => __('finance.installments.toggle_options.installment'),
                                'advance' => __('finance.installments.toggle_options.advance'),
                            ])
                            ->icons([
                                'installment' => 'heroicon-m-calendar-days',
                                'advance' => 'heroicon-m-banknotes',
                            ])
                            ->colors([
                                'installment' => 'info',
                                'advance' => 'success',
                            ])
                            ->default('installment')
                            ->inline()
                            ->grouped()
                            ->required()
                            ->reactive()
                            ->disabled(fn ($record, callable $get): bool => $record !== null || $get('entry_mode') === 'new_advance_disbursement')
                            ->dehydrated()
                            ->afterStateUpdated(function ($state, callable $get, callable $set): void {
                                $companyId = ($get('beneficiary_type') ?? 'internal') === 'internal'
                                    ? $get('company_id')
                                    : null;

                                if (! InstallmentTypeService::isValidSelectionForInstallment($get('installment_type_id'), (string) ($state ?? 'installment'), $companyId)) {
                                    $set('installment_type_id', null);
                                }
                            })
                            ->extraAttributes([
                                'class' => '!w-full !max-w-full',
                            ]),

                        ToggleButtons::make('beneficiary_type')
                            ->label(__('finance.installments.fields.beneficiary_type'))
                            ->options([
                                'internal' => __('finance.installments.toggle_options.internal'),
                                'external' => __('finance.installments.toggle_options.external'),
                            ])
                            ->icons([
                                'internal' => 'heroicon-m-building-office-2',
                                'external' => 'heroicon-m-user-plus',
                            ])
                            ->colors([
                                'internal' => 'primary',
                                'external' => 'warning',
                            ])
                            ->default('internal')
                            ->inline()
                            ->grouped()
                            ->required()
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $get, callable $set): void {
                                $companyId = ($get('beneficiary_type') ?? 'internal') === 'internal'
                                    ? $get('company_id')
                                    : null;

                                if (! InstallmentTypeService::isValidSelectionForInstallment($get('installment_type_id'), (string) ($state ?? 'installment'), $companyId)) {
                                    $set('installment_type_id', null);
                                }
                            })
                            ->extraAttributes([
                                'class' => '!w-full !max-w-full',
                            ]),

                        DatePicker::make('installment_date')
                            ->label(__('finance.installments.fields.installment_date'))
                            ->default(now())
                            ->required(),

                        Select::make('status')
                            ->label(__('finance.installments.fields.status'))
                            ->options(InstallmentStatus::class)
                            ->default(InstallmentStatus::OPEN->value)
                            ->required(),

                        TextInput::make('installment_number')
                            ->label(__('finance.installments.fields.installment_number'))
                            ->disabled()
                            ->dehydrated(false)
                            ->visible(fn ($record) => $record !== null)
                            ->columnSpanFull(),
                    ]),

                Section::make(__('finance.installments.sections.loan_info'))
                    ->description(__('finance.installments.sections.loan_info_desc'))
                    ->icon('heroicon-o-building-office-2')
                    ->columns(3)
                    ->visible(fn (callable $get) => ($get('beneficiary_type') ?? 'internal') === 'internal')
                    ->schema([
                        OrgSelect::company('company_id', __('finance.installments.fields.company'), 'employee_id')
                            ->afterStateUpdated(function ($state, callable $get, callable $set): void {
                                $set('employee_id', null);

                                if (! InstallmentTypeService::isValidSelectionForInstallment($get('installment_type_id'), (string) ($get('transaction_type') ?? 'installment'), $state)) {
                                    $set('installment_type_id', null);
                                }
                            }),

                        CompanyFormService::makeEmployeeSelect(
                            label: __('finance.installments.fields.employee'),
                            required: false,
                            companyFieldName: 'company_id',
                        )
                            ->required(fn (callable $get) => ($get('beneficiary_type') ?? 'internal') === 'internal')
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set) {
                                if ($state) {
                                    $employee = Employee::find($state);
                                    if ($employee && $employee->company_id) {
                                        $set('company_id', $employee->company_id);
                                    }
                                }
                            }),

                        static::getInstallmentTypeSelect(isRequired: true),
                    ]),

                Section::make(__('finance.installments.sections.external_legal_info'))
                    ->description(__('finance.installments.sections.external_legal_info_desc'))
                    ->icon('heroicon-o-identification')
                    ->columns(3)
                    ->visible(fn (callable $get) => $get('beneficiary_type') === 'external')
                    ->schema([
                        OrgSelect::company('company_id', __('finance.installments.fields.company'))
                            ->required(fn (callable $get) => $get('beneficiary_type') === 'external'),

                        TextInput::make('external_name')
                            ->label(__('finance.installments.fields.external_name'))
                            ->placeholder(__('finance.installments.placeholders.external_name'))
                            ->required(fn (callable $get) => $get('beneficiary_type') === 'external')
                            ->maxLength(255),

                        TextInput::make('external_national_id')
                            ->label(__('finance.installments.fields.external_national_id'))
                            ->placeholder(__('finance.installments.placeholders.external_national_id'))
                            ->required(fn (callable $get) => $get('beneficiary_type') === 'external')
                            ->maxLength(50),

                        PhoneService::makeFormField('external_phone', __('finance.installments.fields.external_phone'))
                            ->required(fn (callable $get) => $get('beneficiary_type') === 'external'),

                        TextInput::make('external_email')
                            ->label(__('finance.installments.fields.external_email'))
                            ->email()
                            ->maxLength(100),

                        TextInput::make('external_address')
                            ->label(__('finance.installments.fields.external_address'))
                            ->placeholder(__('finance.installments.placeholders.external_address')),

                        static::getInstallmentTypeSelect(isRequired: false),
                    ]),

                Section::make(__('guarantors.section_title'))
                    ->description(__('guarantors.section_desc'))
                    ->icon('heroicon-o-user-group')
                    ->columns(1)
                    ->collapsed(true)
                    ->collapsible()
                    ->schema([
                        Select::make('guarantor_id')
                            ->label(__('finance.installments.fields.guarantor'))
                            ->relationship('guarantor', 'name')
                            ->getOptionLabelFromRecordUsing(fn ($record) => "{$record->name} ".($record->national_id ? "({$record->national_id})" : '').($record->phone ? " - {$record->phone}" : ''))
                            ->searchable(['name', 'national_id', 'phone'])
                            ->preload()
                            ->createOptionModalHeading(__('guarantors.actions.create'))
                            ->createOptionAction(fn ($action) => $action->modalWidth('3xl'))
                            ->createOptionForm([
                                Grid::make(2)
                                    ->schema([
                                        Select::make('type')
                                            ->label(__('guarantors.fields.type'))
                                            ->options([
                                                'internal' => __('guarantors.types.internal'),
                                                'external' => __('guarantors.types.external'),
                                            ])
                                            ->default('external')
                                            ->required(),

                                        TextInput::make('name')
                                            ->label(__('guarantors.fields.name'))
                                            ->placeholder(__('guarantors.placeholders.name'))
                                            ->required()
                                            ->maxLength(255),

                                        TextInput::make('national_id')
                                            ->label(__('guarantors.fields.national_id'))
                                            ->placeholder(__('guarantors.placeholders.national_id'))
                                            ->maxLength(50),

                                        PhoneService::makeFormField('phone', __('guarantors.fields.phone')),

                                        TextInput::make('job_title')
                                            ->label(__('guarantors.fields.job_title'))
                                            ->placeholder(__('guarantors.placeholders.job_title'))
                                            ->maxLength(100),

                                        TextInput::make('address')
                                            ->label(__('guarantors.fields.address'))
                                            ->placeholder(__('guarantors.placeholders.address')),

                                        Textarea::make('notes')
                                            ->label(__('guarantors.fields.notes'))
                                            ->placeholder(__('guarantors.placeholders.notes'))
                                            ->rows(2)
                                            ->columnSpanFull(),
                                    ]),
                            ])
                            ->createOptionUsing(function (array $data, callable $get) {
                                $companyId = $get('company_id') ?? auth()->user()?->company_id;

                                return Guarantor::create([
                                    'type' => $data['type'] ?? 'external',
                                    'company_id' => $companyId,
                                    'name' => $data['name'],
                                    'national_id' => $data['national_id'] ?? null,
                                    'phone' => $data['phone'] ?? null,
                                    'job_title' => $data['job_title'] ?? null,
                                    'address' => $data['address'] ?? null,
                                    'notes' => $data['notes'] ?? null,
                                    'status' => 'active',
                                ])->id;
                            }),
                    ]),

                Section::make(__('finance.installments.sections.financial'))
                    ->description(__('finance.installments.sections.financial_desc'))
                    ->icon('heroicon-o-calculator')
                    ->columns(3)
                    ->schema([
                        TextInput::make('total_amount')
                            ->label(__('finance.installments.fields.total_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->required()
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->reactive()
                            ->afterStateUpdated(fn ($state, callable $set, callable $get) => static::recalculateLoan($set, $get, (float) $state)),

                        TextInput::make('down_payment')
                            ->label(__('finance.installments.fields.down_payment'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->placeholder('0.00')
                            ->minValue(0)
                            ->hidden(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement')
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->reactive()
                            ->afterStateUpdated(fn ($state, callable $set, callable $get) => static::recalculateLoan($set, $get)),

                        TextInput::make('months_count')
                            ->label(__('finance.installments.fields.months_count'))
                            ->numeric()
                            ->default(1)
                            ->minValue(1)
                            ->dehydrateStateUsing(fn ($state) => max(1, (int) ($state ?: 1)))
                            ->reactive()
                            ->afterStateUpdated(fn ($state, callable $set, callable $get) => static::recalculateLoan($set, $get)),

                        TextInput::make('monthly_amount')
                            ->label(__('finance.installments.fields.monthly_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->helperText(__('finance.installments.placeholders.monthly_amount_helper')),

                        TextInput::make('paid_amount')
                            ->label(__('finance.installments.fields.paid_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->disabled()
                            ->dehydrated(false),

                        Select::make('payment_method')
                            ->label(__('financial.approval.item_columns.method'))
                            ->options([
                                'cash' => __('financial.payment_methods.cash'),
                                'bank' => __('financial.payment_methods.bank_transfer'),
                            ])
                            ->default('cash')
                            ->reactive()
                            ->required(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement')
                            ->visible(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement'),

                        TextInput::make('reference_number')
                            ->label(__('financial.fields.reference_number'))
                            ->maxLength(100)
                            ->required(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement' && $get('payment_method') === 'bank')
                            ->visible(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement' && $get('payment_method') === 'bank'),

                        TextInput::make('destination_reference')
                            ->label(__('financial.fields.destination_reference'))
                            ->maxLength(150)
                            ->required(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement' && $get('payment_method') === 'bank')
                            ->visible(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement' && $get('payment_method') === 'bank'),

                        FileUpload::make('proof_path')
                            ->label(__('financial.fields.proof'))
                            ->disk('local')
                            ->directory('private/installment-disbursement-proofs')
                            ->visibility('private')
                            ->required(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement' && $get('payment_method') === 'bank')
                            ->visible(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement' && $get('payment_method') === 'bank'),

                        TextInput::make('prior_reference')
                            ->label(__('finance.installments.approval.fields.prior_reference'))
                            ->maxLength(120)
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('entry_mode') ?? 'prior_obligation') === 'prior_obligation'),

                        TextInput::make('prior_reason')
                            ->label(__('finance.installments.approval.fields.prior_reason'))
                            ->maxLength(255)
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('entry_mode') ?? 'prior_obligation') === 'prior_obligation'),

                        TextInput::make('remaining_amount')
                            ->label(__('finance.installments.fields.remaining_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->disabled()
                            ->dehydrated()
                            ->default(0)
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->extraAttributes(['class' => 'font-bold text-lg text-amber-600']),

                        DatePicker::make('start_due_date')
                            ->label(__('finance.installments.fields.start_due_date'))
                            ->default(now())
                            ->reactive()
                            ->afterStateUpdated(fn ($state, callable $set, callable $get) => static::syncComputedFinalDueDate($set, $get)),

                        DatePicker::make('final_due_date')
                            ->label(__('finance.installments.fields.final_due_date'))
                            ->disabled(fn ($record, callable $get): bool => $record === null && $get('entry_mode') === 'new_advance_disbursement')
                            ->dehydrated(fn ($record, callable $get): bool => ! ($record === null && $get('entry_mode') === 'new_advance_disbursement')),

                        CompanyFormService::makeEmployeeSelect(
                            name: 'executed_by',
                            label: __('finance.installments.fields.executed_by'),
                            required: false,
                            relationshipName: 'executor',
                        )
                            ->default(fn () => auth()->user()?->employee?->id)
                            ->disabled(fn () => ! (auth()->user()?->isSuperAdmin() ?? false))
                            ->dehydrated(),

                        Textarea::make('description')
                            ->label(__('finance.installments.fields.description'))
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),

                Section::make(__('finance.installments.sections.notification'))
                    ->description(__('finance.installments.sections.notification_desc'))
                    ->icon('heroicon-o-bell-alert')
                    ->columns(2)
                    ->schema([
                        CompanyFormService::makeEmployeeSelect(
                            name: 'notify_employee_id',
                            label: __('finance.installments.fields.notify_employee'),
                            required: false,
                            relationshipName: 'notifyEmployee',
                        ),

                        Textarea::make('notification_notes')
                            ->label(__('finance.installments.fields.notification_notes'))
                            ->placeholder(__('finance.installments.placeholders.notification_notes'))
                            ->rows(2),
                    ]),
            ]);
    }

    public static function recalculateLoan(callable $set, callable $get, ?float $totalAmount = null): void
    {
        $total = $totalAmount !== null ? $totalAmount : (float) ($get('total_amount') ?? 0);
        $down = (float) ($get('down_payment') ?? 0);
        $months = max(1, (int) ($get('months_count') ?? 1));
        $paid = (float) ($get('paid_amount') ?? 0);

        $netToPay = max(0, $total - $down);
        $monthly = round($netToPay / $months, 2);
        $remaining = round(max(0, $total - $down - $paid), 2);

        $set('monthly_amount', $monthly);
        $set('remaining_amount', $remaining);

        static::syncComputedFinalDueDate($set, $get);
    }

    public static function syncComputedFinalDueDate(callable $set, callable $get): void
    {
        if ($get('entry_mode') !== 'new_advance_disbursement') {
            return;
        }

        $startRaw = $get('start_due_date') ?: $get('installment_date') ?: now()->toDateString();
        $months = max(1, (int) ($get('months_count') ?: 1));

        try {
            $computed = Carbon::parse((string) $startRaw)->addMonthsNoOverflow($months - 1)->toDateString();
            $set('final_due_date', $computed);
        } catch (\Throwable) {
            // Ignore invalid transient date input while typing.
        }
    }

    public static function getInstallmentTypeSelect(bool $isRequired = true): Select
    {
        return InstallmentTypeForm::makeQuickManageSelect($isRequired);
    }
}
