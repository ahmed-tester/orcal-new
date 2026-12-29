<?php

namespace App\Filament\Resources\RoscaFundMembers\Schemas;

use App\Enums\RoscaInstallmentType;
use App\Models\Employee;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Services\CompanyFormService;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\PhoneService;
use Carbon\Carbon;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Throwable;

class RoscaFundMemberForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('funds.rosca_fund_members.sections.member_info'))
                    ->icon('heroicon-o-user')
                    ->columns(3)
                    ->schema([
                        Select::make('rosca_fund_id')
                            ->label(__('funds.rosca_fund_members.fields.fund'))
                            ->relationship('roscaFund', 'fund_name')
                            ->searchable()
                            ->preload()
                            ->required()
                            ->disabled(fn (?RoscaFundMember $record): bool => $record !== null)
                            ->dehydrated(fn (?RoscaFundMember $record): bool => $record === null)
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set): void {
                                if (! $state) {
                                    return;
                                }
                                $fund = RoscaFund::find($state);
                                if (! $fund) {
                                    return;
                                }
                                $set('installments_count', max(1, (int) $fund->members_count));
                                $nextTurn = ((int) RoscaFundMember::query()->where('rosca_fund_id', $fund->id)->max('turn_order')) + 1;
                                $set('turn_order', max(1, $nextTurn));
                                if ($fund->installment_type === RoscaInstallmentType::FIXED) {
                                    $set('monthly_installment', (float) $fund->monthly_installment);
                                    $set('total_final_amount', RoscaFundCalculator::fromCents(
                                        RoscaFundCalculator::obligationCents(
                                            max(1, (int) $fund->members_count),
                                            RoscaFundCalculator::toCents($fund->monthly_installment)
                                        )
                                    ));
                                } elseif ($fund->installment_type === RoscaInstallmentType::VARIABLE) {
                                    $set('monthly_installment', null);
                                    $set('total_final_amount', 0.00);
                                } else {
                                    $set('monthly_installment', (float) $fund->monthly_installment);
                                    $set('total_final_amount', (float) $fund->total_pool_amount);
                                }
                            }),

                        Select::make('member_type')
                            ->label(__('funds.rosca_fund_members.fields.member_type'))
                            ->options([
                                'external' => __('funds.enums.member_type.external'),
                                'employee' => __('funds.enums.member_type.employee'),
                            ])
                            ->default('external')
                            ->required()
                            ->reactive(),

                        CompanyFormService::makeEmployeeSelect(
                            name: 'employee_id',
                            label: __('funds.rosca_fund_members.fields.employee'),
                            required: false,
                            saudiOnly: true,
                            ignoreCompanyScope: true,
                        )
                            ->visible(fn (callable $get) => $get('member_type') === 'employee')
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set): void {
                                if (! $state) {
                                    return;
                                }
                                $employee = Employee::find($state);
                                if ($employee) {
                                    $set('full_name', $employee->user?->name);
                                    $set('phone', $employee->user?->phone ?? $employee->phone);
                                    $set('national_id', $employee->details?->national_id ?? $employee->saudiDetail?->national_id);
                                }
                            }),

                        TextInput::make('full_name')
                            ->label(__('funds.rosca_fund_members.fields.full_name'))
                            ->required(),

                        TextInput::make('national_id')
                            ->label(__('funds.rosca_fund_members.fields.national_id')),

                        PhoneService::makeFormField('phone', __('funds.rosca_fund_members.fields.phone')),

                        TextInput::make('address')
                            ->label(__('funds.rosca_fund_members.fields.address'))
                            ->columnSpanFull(),
                    ]),

                Section::make(__('funds.rosca_fund_members.sections.financial_turn'))
                    ->icon('heroicon-o-calendar-days')
                    ->columns(3)
                    ->schema([
                        TextInput::make('turn_order')
                            ->label(__('funds.rosca_fund_members.fields.turn_order'))
                            ->numeric()
                            ->default(1)
                            ->minValue(1)
                            ->required()
                            ->rule(function (callable $get, ?RoscaFundMember $record): Closure {
                                return function (string $attribute, $value, Closure $fail) use ($get, $record): void {
                                    $fundId = $record?->rosca_fund_id ?? $get('rosca_fund_id');
                                    if (! $fundId || ! is_numeric($value)) {
                                        return;
                                    }
                                    $turn = max(1, (int) $value);
                                    if ($record && $turn === (int) $record->turn_order) {
                                        return;
                                    }
                                    $existing = RoscaFundMember::query()
                                        ->where('rosca_fund_id', $fundId)
                                        ->where('turn_order', $turn)
                                        ->when($record, fn ($q) => $q->whereKeyNot($record->id))
                                        ->first(['id', 'full_name']);
                                    if ($existing) {
                                        $fail(__('funds.rosca_fund_members.validation.turn_order_duplicate', [
                                            'turn' => $turn,
                                            'member' => $existing->full_name,
                                        ]));
                                    }
                                };
                            })
                            ->dehydrateStateUsing(fn ($state) => max(1, (int) ($state ?: 1))),

                        TextInput::make('installments_count')
                            ->label(__('funds.rosca_fund_members.fields.installments_count'))
                            ->numeric()
                            ->default(1)
                            ->minValue(1)
                            ->required()
                            ->dehydrateStateUsing(fn ($state) => max(1, (int) ($state ?: 1)))
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set, callable $get) => static::recalculate($set, $get)),

                        TextInput::make('monthly_installment')
                            ->label(__('funds.rosca_fund_members.fields.monthly_installment'))
                            ->numeric()
                            ->prefix('SAR')
                            ->minValue(0.01)
                            ->required()
                            ->disabled(fn (callable $get, ?RoscaFundMember $record): bool => static::isSelectedFundFixed($get, $record))
                            ->dehydrated(fn (callable $get, ?RoscaFundMember $record): bool => ! static::isSelectedFundFixed($get, $record))
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set, callable $get) => static::recalculate($set, $get))
                            ->helperText(fn (callable $get, ?RoscaFundMember $record): ?string => static::isSelectedFundFixed($get, $record)
                                ? __('funds.rosca_fund_members.helpers.fixed_installment_from_fund')
                                : null),

                        TextInput::make('total_final_amount')
                            ->label(__('funds.rosca_fund_members.fields.total_final_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->disabled()
                            ->dehydrated(false)
                            ->helperText(__('funds.rosca_fund_members.helpers.total_final_amount')),

                        TextInput::make('paid_amount')
                            ->label(__('funds.rosca_fund_members.fields.paid_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->disabled()
                            ->dehydrated(false)
                            ->helperText(__('funds.rosca_fund_members.helpers.paid_amount_readonly')),

                        TextInput::make('remaining_amount')
                            ->label(__('funds.rosca_fund_members.fields.remaining_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->disabled()
                            ->dehydrated(false),

                        DatePicker::make('payout_month')
                            ->label(__('funds.rosca_fund_members.fields.payout_month'))
                            ->columnSpan(2)
                            ->rule(function (callable $get, ?RoscaFundMember $record): Closure {
                                return function (string $attribute, $value, Closure $fail) use ($get, $record): void {
                                    $fundId = $record?->rosca_fund_id ?? $get('rosca_fund_id');
                                    if (! $fundId || empty($value)) {
                                        return;
                                    }

                                    try {
                                        $parsed = Carbon::parse($value);
                                    } catch (Throwable) {
                                        $fail(__('funds.rosca_fund_members.validation.payout_month_invalid'));

                                        return;
                                    }

                                    $monthKey = $parsed->format('Y-m');
                                    if ($record && $record->payout_month?->format('Y-m') === $monthKey) {
                                        return;
                                    }

                                    $fundStartDate = $record?->roscaFund?->start_date
                                        ?? RoscaFund::query()->whereKey($fundId)->value('start_date');

                                    if ($fundStartDate) {
                                        $fundStart = Carbon::parse($fundStartDate)->startOfMonth();
                                        if ($monthKey < $fundStart->format('Y-m')) {
                                            $fail(__('funds.rosca_fund_members.validation.payout_month_before_fund_start', [
                                                'start' => FundFilterOptions::formatMonthYearLabel($fundStart),
                                            ]));

                                            return;
                                        }
                                    }

                                    $monthStart = $parsed->copy()->startOfMonth();
                                    $existing = RoscaFundMember::query()
                                        ->where('rosca_fund_id', $fundId)
                                        ->where('payout_month', '>=', $monthStart->toDateString())
                                        ->where('payout_month', '<', $monthStart->copy()->addMonth()->toDateString())
                                        ->when($record, fn ($q) => $q->whereKeyNot($record->id))
                                        ->first(['id', 'full_name']);
                                    if ($existing) {
                                        $fail(__('funds.rosca_fund_members.validation.payout_month_duplicate', [
                                            'month' => $monthKey,
                                            'member' => $existing->full_name,
                                        ]));
                                    }
                                };
                            }),

                        Select::make('status')
                            ->label(__('funds.rosca_fund_members.fields.status'))
                            ->options(function (?RoscaFundMember $record): array {
                                $options = [
                                    'active' => __('funds.enums.general_status.active'),
                                    'completed' => __('funds.enums.general_status.completed'),
                                ];

                                if ($record?->status === 'dropped') {
                                    $options['dropped'] = __('funds.enums.general_status.dropped');
                                }

                                return $options;
                            })
                            ->default('active')
                            ->required(),

                        Placeholder::make('payout_status_summary')
                            ->hiddenLabel()
                            ->columnSpanFull()
                            ->visible(fn (?RoscaFundMember $record): bool => $record !== null)
                            ->content(fn (?RoscaFundMember $record) => view('filament.rosca.member-payout-status', [
                                'record' => $record,
                            ])),
                    ]),
            ]);
    }

    public static function recalculate(callable $set, callable $get): void
    {
        $count = max(1, (int) ($get('installments_count') ?? 1));
        $monthlyCents = RoscaFundCalculator::toCents($get('monthly_installment') ?? 0);
        $totalCents = RoscaFundCalculator::obligationCents($count, $monthlyCents);
        $paidCents = RoscaFundCalculator::toCents($get('paid_amount') ?? 0);

        $set('total_final_amount', RoscaFundCalculator::fromCents($totalCents));
        $set('remaining_amount', RoscaFundCalculator::fromCents(max(0, $totalCents - $paidCents)));
    }

    private static function isSelectedFundFixed(callable $get, ?RoscaFundMember $record): bool
    {
        if ($record !== null) {
            return $record->roscaFund?->installment_type === RoscaInstallmentType::FIXED;
        }

        $fundId = $get('rosca_fund_id');
        if (! $fundId) {
            return false;
        }

        $type = RoscaFund::query()->whereKey($fundId)->value('installment_type');

        return $type === RoscaInstallmentType::FIXED || $type === RoscaInstallmentType::FIXED->value;
    }
}
