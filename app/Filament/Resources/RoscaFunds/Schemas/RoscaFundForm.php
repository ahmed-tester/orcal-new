<?php

namespace App\Filament\Resources\RoscaFunds\Schemas;

use App\Enums\RoscaAllocationMethod;
use App\Enums\RoscaInstallmentType;
use App\Models\RoscaFund;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class RoscaFundForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('funds.rosca_funds.sections.basic_info'))
                    ->icon('heroicon-o-users')
                    ->columns(3)
                    ->schema([
                        TextInput::make('fund_number')
                            ->label(__('funds.rosca_funds.fields.fund_number'))
                            ->disabled()
                            ->dehydrated(false)
                            ->visible(fn ($record) => $record !== null),

                        TextInput::make('fund_name')
                            ->label(__('funds.rosca_funds.fields.fund_name'))
                            ->required(),

                        DatePicker::make('start_date')
                            ->label(__('funds.rosca_funds.fields.start_date'))
                            ->default(now())
                            ->required()
                            ->disabled(fn (?RoscaFund $record): bool => $record !== null && $record->members()->exists())
                            ->dehydrated(fn (?RoscaFund $record): bool => $record === null || ! $record->members()->exists())
                            ->helperText(fn (?RoscaFund $record): ?string => ($record !== null && $record->members()->exists())
                                ? __('funds.rosca_funds.helpers.start_date_locked_with_members')
                                : null)
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set, callable $get, ?RoscaFund $record) => static::recalculatePool($set, $get, $record)),

                        TextInput::make('members_count')
                            ->label(__('funds.rosca_funds.fields.members_count'))
                            ->numeric()
                            ->default(1)
                            ->minValue(1)
                            ->required()
                            ->dehydrateStateUsing(fn ($state) => max(1, (int) ($state ?: 1)))
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set, callable $get, ?RoscaFund $record) => static::recalculatePool($set, $get, $record)),

                        Select::make('installment_type')
                            ->label(__('funds.rosca_funds.fields.installment_type'))
                            ->options([
                                RoscaInstallmentType::FIXED->value => __('funds.enums.installment_type.fixed'),
                                RoscaInstallmentType::VARIABLE->value => __('funds.enums.installment_type.variable'),
                            ])
                            ->placeholder(__('funds.enums.installment_type.untyped'))
                            ->default(fn (?RoscaFund $record) => $record === null ? RoscaInstallmentType::FIXED->value : null)
                            ->required(fn (?RoscaFund $record) => $record === null)
                            ->disabled(fn (?RoscaFund $record) => $record !== null)
                            ->dehydrated(fn (?RoscaFund $record) => $record === null)
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, callable $get, ?RoscaFund $record): void {
                                if ($state === RoscaInstallmentType::VARIABLE->value) {
                                    $set('monthly_installment', 0);
                                }
                                static::recalculatePool($set, $get, $record);
                            })
                            ->helperText(fn (?RoscaFund $record) => $record !== null
                                ? __('funds.rosca_funds.helpers.change_type_via_action')
                                : __('funds.rosca_funds.helpers.installment_type')),

                        TextInput::make('monthly_installment')
                            ->label(__('funds.rosca_funds.fields.monthly_installment'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->minValue(fn (callable $get) => $get('installment_type') === RoscaInstallmentType::FIXED->value ? 0.01 : 0)
                            ->required(fn (callable $get, ?RoscaFund $record) => $record === null && $get('installment_type') === RoscaInstallmentType::FIXED->value)
                            ->visible(fn (callable $get, ?RoscaFund $record) => ($record?->installment_type?->value ?? $get('installment_type')) !== RoscaInstallmentType::VARIABLE->value)
                            ->disabled(fn (?RoscaFund $record) => $record !== null)
                            ->dehydrated(fn (?RoscaFund $record) => $record === null)
                            ->dehydrateStateUsing(fn ($state, callable $get) => $get('installment_type') === RoscaInstallmentType::VARIABLE->value ? 0.00 : (float) ($state ?? 0))
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set, callable $get, ?RoscaFund $record) => static::recalculatePool($set, $get, $record))
                            ->helperText(fn (?RoscaFund $record) => $record !== null
                                ? __('funds.rosca_funds.helpers.change_installment_via_action')
                                : null),

                        TextInput::make('total_pool_amount')
                            ->label(__('funds.rosca_funds.fields.total_pool_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->disabled()
                            ->dehydrated(fn (?RoscaFund $record) => $record === null)
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->helperText(fn (callable $get, ?RoscaFund $record) => ($record?->installment_type?->value ?? $get('installment_type')) === RoscaInstallmentType::VARIABLE->value
                                ? __('funds.rosca_funds.helpers.total_pool_amount_variable')
                                : __('funds.rosca_funds.helpers.total_pool_amount')),

                        DatePicker::make('end_date')
                            ->label(__('funds.rosca_funds.fields.end_date'))
                            ->default(fn () => RoscaFund::calculateEndDate(now(), 1))
                            ->disabled()
                            ->dehydrated(false)
                            ->helperText(__('funds.rosca_funds.helpers.end_date')),

                        Select::make('allocation_method')
                            ->label(__('funds.rosca_funds.fields.allocation_method'))
                            ->options(function (?RoscaFund $record): array {
                                $method = RoscaAllocationMethod::CONSENSUS;
                                $options = [$method->value => $method->getLabel()];
                                if ($current = $record?->allocation_method) {
                                    $options[$current->value] = $current->getLabel();
                                }

                                return $options;
                            })
                            ->default(RoscaAllocationMethod::CONSENSUS->value)
                            ->required(),

                        Select::make('status')
                            ->label(__('funds.rosca_funds.fields.status'))
                            ->options([
                                'draft' => __('funds.enums.general_status.draft'),
                                'active' => __('funds.enums.general_status.active'),
                                'completed' => __('funds.enums.general_status.completed'),
                                'closed' => __('funds.enums.general_status.closed'),
                            ])
                            ->default('active')
                            ->required(),
                    ]),

                Section::make(__('funds.rosca_funds.sections.management'))
                    ->icon('heroicon-o-shield-check')
                    ->columns(1)
                    ->schema([
                        Select::make('assigned_manager_id')
                            ->label(__('funds.rosca_funds.fields.assigned_manager'))
                            ->relationship(
                                name: 'assignedManager',
                                titleAttribute: 'name',
                                modifyQueryUsing: fn ($query) => $query
                                    ->with('employee')
                                    ->whereHas('employee', fn ($q) => $q->withoutGlobalScopes()->where('status', 'active')->saudi())
                            )
                            ->getOptionLabelFromRecordUsing(
                                fn ($record) => $record->name.($record->employee?->employee_number ? " ({$record->employee->employee_number})" : '')
                            )
                            ->searchable()
                            ->preload(),

                        Textarea::make('rules_and_conditions')
                            ->label(__('funds.rosca_funds.fields.rules_and_conditions'))
                            ->rows(4),

                        Textarea::make('notes')
                            ->label(__('funds.rosca_funds.fields.notes'))
                            ->rows(2),
                    ]),
            ]);
    }

    public static function recalculatePool(callable $set, callable $get, ?RoscaFund $record = null): void
    {
        $count = max(1, (int) ($get('members_count') ?? 0));
        $type = $record?->installment_type?->value ?? $get('installment_type');

        if ($type === RoscaInstallmentType::VARIABLE->value) {
            $total = $record
                ? round((float) $record->members()->sum('monthly_installment'), 2)
                : 0.00;
        } else {
            $monthly = (float) ($get('monthly_installment') ?? 0);
            $total = round($count * $monthly, 2);
        }

        $set('total_pool_amount', $total);

        $startDate = $get('start_date') ?? $record?->start_date;
        if ($startDate && $count > 0) {
            $set('end_date', RoscaFund::calculateEndDate($startDate, $count));
        }
    }
}
