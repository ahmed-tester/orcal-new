<?php

namespace App\Filament\Resources\InstallmentPayments\Schemas;

use App\Enums\InstallmentPaymentSource;
use App\Enums\InstallmentStatus;
use App\Filament\Components\OrgSelect;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentSchedule;
use App\Services\CompanyFormService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InstallmentPaymentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('finance.installment_payments.sections.payment_info'))
                    ->description(__('finance.installment_payments.sections.payment_info_desc'))
                    ->icon('heroicon-o-receipt-percent')
                    ->columns([
                        'default' => 1,
                        'lg' => 2,
                    ])
                    ->schema([
                        ToggleButtons::make('payment_type')
                            ->label(__('finance.installment_payments.fields.payment_type'))
                            ->options([
                                'installment' => __('finance.installment_payments.types.installment'),
                                'advance' => __('finance.installment_payments.types.advance'),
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
                            ->extraAttributes([
                                'class' => '!w-full !max-w-full',
                            ])
                            ->afterStateUpdated(function ($state, callable $set) {
                                $set('installment_id', null);
                                $set('amount', 0);
                            }),

                        ToggleButtons::make('beneficiary_type')
                            ->label(__('finance.installments.fields.beneficiary_type'))
                            ->options([
                                'internal' => __('finance.installments.toggle_options.internal'),
                                'external' => __('finance.installments.toggle_options.external'),
                            ])
                            ->icons([
                                'internal' => 'heroicon-m-building-office-2',
                                'external' => 'heroicon-m-user',
                            ])
                            ->colors([
                                'internal' => 'primary',
                                'external' => 'warning',
                            ])
                            ->default('internal')
                            ->inline()
                            ->grouped()
                            ->reactive()
                            ->extraAttributes([
                                'class' => '!w-full !max-w-full',
                            ])
                            ->afterStateUpdated(function ($state, callable $set) {
                                $set('installment_id', null);
                                $set('employee_id', null);
                                $set('amount', 0);
                            }),

                        TextInput::make('voucher_number')
                            ->label(__('finance.installment_payments.fields.voucher_number'))
                            ->disabled()
                            ->dehydrated(false)
                            ->visible(fn ($record) => $record !== null),

                        DatePicker::make('payment_date')
                            ->label(__('finance.installment_payments.fields.payment_date'))
                            ->default(now())
                            ->disabled(fn ($record) => $record !== null)
                            ->required(),

                        OrgSelect::company('company_id', __('finance.installment_payments.fields.company'), ['employee_id', 'installment_id'])
                            ->disabled()
                            ->dehydrated(false)
                            ->visible(fn (callable $get) => ($get('beneficiary_type') ?? 'internal') === 'internal' || filled($get('company_id'))),

                        static::getEmployeeSelect()
                            ->disabled(fn ($record) => $record !== null),

                        static::getInstallmentSelect()
                            ->disabled(fn ($record) => $record !== null),

                        Select::make('installment_schedule_id')
                            ->label(__('finance.installments.approval.fields.schedule'))
                            ->options(function (callable $get): array {
                                $installmentId = $get('installment_id');
                                if (! $installmentId) {
                                    return [];
                                }

                                return InstallmentSchedule::query()
                                    ->where('installment_id', $installmentId)
                                    ->where('remaining_amount', '>', 0)
                                    ->orderBy('installment_order')
                                    ->get()
                                    ->mapWithKeys(fn (InstallmentSchedule $s) => [
                                        $s->id => "#{$s->installment_order} — {$s->due_date?->format('Y-m-d')} — ".number_format((float) $s->remaining_amount, 2),
                                    ])
                                    ->all();
                            })
                            ->visible(fn (callable $get): bool => filled($get('installment_id')) && InstallmentSchedule::where('installment_id', $get('installment_id'))->exists())
                            ->required(fn ($record, callable $get): bool => $record === null && filled($get('installment_id')) && InstallmentSchedule::where('installment_id', $get('installment_id'))->exists())
                            ->disabled(fn ($record) => $record !== null)
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set): void {
                                if ($state && ($sched = InstallmentSchedule::find($state))) {
                                    $set('amount', (float) $sched->remaining_amount);
                                }
                            }),

                        TextInput::make('amount')
                            ->label(__('finance.installment_payments.fields.amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->required()
                            ->disabled(fn ($record) => $record !== null)
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0)),

                        Select::make('payment_source')
                            ->label(__('finance.installment_payments.fields.payment_source'))
                            ->options([
                                InstallmentPaymentSource::CASH->value => InstallmentPaymentSource::CASH->getLabel(),
                                InstallmentPaymentSource::BANK->value => InstallmentPaymentSource::BANK->getLabel(),
                            ])
                            ->default(InstallmentPaymentSource::CASH->value)
                            ->disabled(fn ($record) => $record !== null)
                            ->required()
                            ->reactive(),

                        CompanyFormService::makeEmployeeSelect(
                            name: 'collector_employee_id',
                            label: __('financial.fields.collector'),
                            required: false,
                        )
                            ->default(fn () => auth()->user()?->employee?->id)
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'cash')
                            ->required(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'cash'),

                        TextInput::make('payer_name')
                            ->label(__('financial.fields.payer_name'))
                            ->maxLength(255)
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'cash')
                            ->required(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'cash'),

                        DateTimePicker::make('received_at')
                            ->label(__('violations.transactions.approval.received_at'))
                            ->default(now())
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'cash'),

                        Select::make('destination_type')
                            ->label(__('financial.fields.destination_type'))
                            ->options([
                                'company_bank' => __('financial.destination_types.company_bank'),
                                'pos' => __('financial.payment_methods.pos'),
                            ])
                            ->default('company_bank')
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'bank')
                            ->required(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'bank'),

                        TextInput::make('destination_reference')
                            ->label(__('financial.fields.destination_reference'))
                            ->maxLength(150)
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'bank')
                            ->required(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'bank'),

                        TextInput::make('reference_number')
                            ->label(__('financial.fields.reference_number'))
                            ->maxLength(100)
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'bank')
                            ->required(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'bank'),

                        FileUpload::make('proof_path')
                            ->label(__('financial.fields.proof'))
                            ->disk('local')
                            ->directory('private/installment-repayment-proofs')
                            ->visibility('private')
                            ->visible(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'bank')
                            ->required(fn ($record, callable $get): bool => $record === null && ($get('payment_source') instanceof InstallmentPaymentSource ? $get('payment_source')->value : $get('payment_source')) === 'bank'),

                        CompanyFormService::makeEmployeeSelect(
                            name: 'executed_by',
                            label: __('finance.installment_payments.fields.executed_by'),
                            required: false,
                            relationshipName: 'executor',
                        )
                            ->default(fn () => auth()->user()?->employee?->id)
                            ->disabled()
                            ->dehydrated(false),

                        Textarea::make('description')
                            ->label(__('finance.installment_payments.fields.description'))
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Reusable Employee Select component with filtering for active installments.
     */
    public static function getEmployeeSelect(): Select
    {
        return Select::make('employee_id')
            ->label(__('finance.installment_payments.fields.employee'))
            ->relationship('employee', 'id', fn ($query, callable $get) => static::filterEmployeesWithInstallments($query, $get))
            ->getSearchResultsUsing(function (Select $component, ?string $search) {
                $query = Employee::query();
                static::filterEmployeesWithInstallments($query, $component->evaluate(fn (callable $get) => $get));

                return CompanyFormService::employeeSearchResults($search, $query);
            })
            ->getOptionLabelFromRecordUsing(fn ($record) => $record->user?->name ?? "موظف #{$record->id}")
            ->searchable()
            ->preload()
            ->visible(fn (callable $get) => ($get('beneficiary_type') ?? 'internal') === 'internal')
            ->reactive()
            ->afterStateUpdated(fn ($state, callable $set, callable $get) => static::handleEmployeeSelected($state, $set, $get));
    }

    /**
     * Reusable Installment Select component filtered by type and beneficiary.
     */
    public static function getInstallmentSelect(): Select
    {
        return Select::make('installment_id')
            ->label(__('finance.installment_payments.fields.installment'))
            ->relationship('installment', 'installment_number', fn ($query, callable $get) => static::filterInstallments($query, $get))
            ->getOptionLabelFromRecordUsing(function ($record) {
                $beneficiary = $record->beneficiary_name;
                $rem = number_format((float) $record->remaining_amount, 2);
                $code = $record->installment_number;
                $remainingLabel = __('finance.installments.fields.remaining_amount');

                return "{$beneficiary}  —  ({$code})  —  {$remainingLabel}: {$rem}";
            })
            ->searchable(['installment_number', 'external_name', 'external_national_id', 'external_phone'])
            ->preload()
            ->required()
            ->reactive()
            ->columnSpanFull()
            ->afterStateUpdated(fn ($state, callable $set) => static::handleInstallmentSelected($state, $set));
    }

    /**
     * Query scope: Only employees having active installments/advances with remaining amount.
     */
    protected static function filterEmployeesWithInstallments($query, callable $get): void
    {
        $companyId = $get('company_id') ?? auth()->user()?->company_id ?? auth()->user()?->employee?->company_id;
        if ($companyId) {
            $query->where('company_id', $companyId);
        }

        $paymentType = $get('payment_type') ?? 'installment';

        $query->whereHas('installments', function ($q) use ($paymentType) {
            $q->where('remaining_amount', '>', 0)
                ->where('transaction_type', $paymentType)
                ->whereNotIn('status', [InstallmentStatus::COMPLETED, InstallmentStatus::CANCELLED]);
        });
    }

    /**
     * Query scope: Active installments for selected employee / company or external.
     */
    protected static function filterInstallments($query, callable $get): void
    {
        $query->where('remaining_amount', '>', 0)
            ->whereNotIn('status', [InstallmentStatus::COMPLETED, InstallmentStatus::CANCELLED]);

        $paymentType = $get('payment_type');
        if ($paymentType) {
            $query->where('transaction_type', $paymentType);
        }

        $beneficiaryType = $get('beneficiary_type') ?? 'internal';
        if ($beneficiaryType === 'external') {
            $query->where('beneficiary_type', 'external');
        } else {
            $query->where(function ($q) {
                $q->where('beneficiary_type', 'internal')
                    ->orWhereNull('beneficiary_type');
            });

            $employeeId = $get('employee_id');
            if ($employeeId) {
                $query->where('employee_id', $employeeId);
            } else {
                $companyId = $get('company_id') ?? auth()->user()?->company_id ?? auth()->user()?->employee?->company_id;
                if ($companyId) {
                    $query->where('company_id', $companyId);
                }
            }
        }
    }

    /**
     * Handle employee selection: auto-fill installment if only 1 exists, sync company.
     */
    protected static function handleEmployeeSelected($state, callable $set, callable $get): void
    {
        if (! $state) {
            $set('installment_id', null);
            $set('amount', 0);

            return;
        }

        $employee = Employee::find($state);
        if ($employee && $employee->company_id) {
            $set('company_id', $employee->company_id);
        }

        $paymentType = $get('payment_type') ?? 'installment';

        $activeInstallments = Installment::where('employee_id', $state)
            ->where('remaining_amount', '>', 0)
            ->where('transaction_type', $paymentType)
            ->whereNotIn('status', [InstallmentStatus::COMPLETED, InstallmentStatus::CANCELLED])
            ->get();

        if ($activeInstallments->count() === 1) {
            $single = $activeInstallments->first();
            $set('installment_id', $single->id);
            $set('amount', (float) $single->monthly_amount > 0 ? (float) $single->monthly_amount : (float) $single->remaining_amount);
        } else {
            $set('installment_id', null);
            $set('amount', 0);
        }
    }

    /**
     * Handle installment selection: auto-populate company, employee, and monthly amount.
     */
    protected static function handleInstallmentSelected($state, callable $set): void
    {
        if (! $state) {
            return;
        }

        $installment = Installment::find($state);
        if ($installment) {
            if ($installment->company_id) {
                $set('company_id', $installment->company_id);
            }
            if ($installment->employee_id) {
                $set('employee_id', $installment->employee_id);
            }
            if ($installment->transaction_type) {
                $set('payment_type', $installment->transaction_type);
            }
            if ($installment->beneficiary_type) {
                $set('beneficiary_type', $installment->beneficiary_type);
            }

            $set('amount', (float) $installment->monthly_amount > 0 ? (float) $installment->monthly_amount : (float) $installment->remaining_amount);
        }
    }
}
