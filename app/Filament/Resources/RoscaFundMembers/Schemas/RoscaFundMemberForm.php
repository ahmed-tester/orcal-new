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
                                    $set('payout_month', null);

                                    return;
                                }
                                $fund = RoscaFund::find($state);
                                if (! $fund) {
                                    $set('payout_month', null);

                                    return;
                                }
                                $set('installments_count', max(1, (int) $fund->members_count));
                                $nextTurn = ((int) RoscaFundMember::query()->where('rosca_fund_id', $fund->id)->max('turn_order')) + 1;
                                $turnOrder = max(1, $nextTurn);
                                $set('turn_order', $turnOrder);
                                $set('payout_month', static::formatPayoutMonthForFund($fund, $turnOrder));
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
                            ->dehydrateStateUsing(fn ($state) => max(1, (int) ($state ?: 1)))
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set, callable $get, ?RoscaFundMember $record) => static::syncPayoutMonth($set, $get, $record)),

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

                        TextInput::make('payout_month')
                            ->label(__('funds.rosca_fund_members.fields.payout_month'))
                            ->columnSpan(2)
                            ->disabled()
                            ->dehydrated(false)
                            ->placeholder('—')
                            ->formatStateUsing(function ($state, ?RoscaFundMember $record): ?string {
                                $value = $state ?: $record?->payout_month;
                                if (blank($value)) {
                                    return null;
                                }

                                return static::formatPayoutMonthDisplay($value);
                            })
                            ->helperText(__('funds.rosca_fund_members.helpers.payout_month_auto')),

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

    public static function syncPayoutMonth(callable $set, callable $get, ?RoscaFundMember $record = null): void
    {
        $fundId = $record?->rosca_fund_id ?? $get('rosca_fund_id');
        if (! $fundId) {
            $set('payout_month', null);

            return;
        }

        $fund = $record?->roscaFund ?? RoscaFund::query()->find($fundId);
        if (! $fund) {
            $set('payout_month', null);

            return;
        }

        $rawTurn = $get('turn_order');
        if (! is_numeric($rawTurn) || (int) $rawTurn < 1) {
            $set('payout_month', null);

            return;
        }

        $set('payout_month', static::formatPayoutMonthForFund($fund, (int) $rawTurn));
    }

    private static function formatPayoutMonthForFund(RoscaFund $fund, int $turnOrder): ?string
    {
        $payoutMonth = RoscaFund::calculatePayoutMonth($fund->start_date, max(1, $turnOrder));

        return $payoutMonth ? static::formatPayoutMonthDisplay($payoutMonth) : null;
    }

    private static function formatPayoutMonthDisplay(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            return FundFilterOptions::formatMonthYearLabel(Carbon::parse($value));
        } catch (Throwable) {
            return is_string($value) ? $value : null;
        }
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
