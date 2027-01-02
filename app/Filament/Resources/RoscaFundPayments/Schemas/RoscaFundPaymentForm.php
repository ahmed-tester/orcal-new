<?php

namespace App\Filament\Resources\RoscaFundPayments\Schemas;

use App\Enums\FundPaymentStatus;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Services\Financial\Funds\RoscaFundService;
use App\Services\Financial\Funds\RoscaPaymentBatchService;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class RoscaFundPaymentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('funds.rosca_fund_payments.sections.payment_info'))
                    ->icon('heroicon-o-banknotes')
                    ->columns(3)
                    ->schema([
                        Hidden::make('payment_fingerprint')
                            ->dehydrated(fn ($record): bool => $record !== null),

                        Select::make('rosca_fund_id')
                            ->label(__('funds.rosca_fund_payments.fields.fund'))
                            ->relationship('roscaFund', 'fund_name')
                            ->searchable()
                            ->preload()
                            ->required()
                            ->disabled(fn ($record): bool => $record !== null)
                            ->dehydrated(fn ($record): bool => $record === null)
                            ->reactive()
                            ->afterStateUpdated(fn (callable $set) => $set('rosca_fund_member_id', null)),

                        Select::make('rosca_fund_member_id')
                            ->label(__('funds.rosca_fund_payments.fields.member'))
                            ->options(function (callable $get, $record) {
                                $fundId = $record?->rosca_fund_id ?? $get('rosca_fund_id');
                                $query = RoscaFundMember::query();
                                if ($fundId) {
                                    $query->where('rosca_fund_id', $fundId);
                                }
                                if ($record === null) {
                                    $query->where('status', 'active');
                                }

                                return $query->pluck('full_name', 'id');
                            })
                            ->searchable()
                            ->preload()
                            ->required()
                            ->disabled(fn ($record): bool => $record !== null)
                            ->dehydrated(fn ($record): bool => $record === null)
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set) {
                                if ($state) {
                                    $member = RoscaFundMember::find($state);
                                    if ($member) {
                                        $nextOrder = RoscaFundService::nextAvailableInstallmentOrder(
                                            (int) $member->rosca_fund_id,
                                            (int) $member->id,
                                        );

                                        $set('rosca_fund_id', $member->rosca_fund_id);
                                        $set('installment_order', max(1, $nextOrder));
                                        $set('scheduled_amount', $member->monthly_installment);
                                        $set('paid_amount', $member->monthly_installment);
                                        $set('payment_status', FundPaymentStatus::PAID->value);
                                        $set('payment_date', now()->toDateString());
                                    }
                                }
                            }),

                        DatePicker::make('period_month')
                            ->label(__('funds.rosca_fund_payments.fields.period_month'))
                            ->minDate(fn (callable $get, ?RoscaFundPayment $record): ?string => RoscaPaymentBatchService::resolveFundStartDate($record?->rosca_fund_id ?? $get('rosca_fund_id')))
                            ->default(now())
                            ->required(),

                        TextInput::make('installment_order')
                            ->label(__('funds.rosca_fund_payments.fields.installment_order'))
                            ->numeric()
                            ->default(1)
                            ->minValue(1)
                            ->required()
                            ->rule(function (callable $get, ?RoscaFundPayment $record): Closure {
                                return function (string $attribute, $value, Closure $fail) use ($get, $record): void {
                                    $memberId = $record?->rosca_fund_member_id ?? $get('rosca_fund_member_id');
                                    if (! $memberId || ! is_numeric($value)) {
                                        return;
                                    }

                                    $order = max(1, (int) $value);
                                    if ($record && $order === (int) $record->installment_order) {
                                        return;
                                    }

                                    $fundId = $record?->rosca_fund_id ?? $get('rosca_fund_id');
                                    $existing = RoscaFundPayment::query()
                                        ->where('rosca_fund_member_id', (int) $memberId)
                                        ->when($fundId, fn ($q) => $q->where('rosca_fund_id', (int) $fundId))
                                        ->where('installment_order', $order)
                                        ->when($record, fn ($q) => $q->whereKeyNot($record->id))
                                        ->first(['id', 'period_month']);

                                    if ($existing) {
                                        $fail(__('funds.rosca_fund_payments.validation.installment_order_duplicate', [
                                            'order' => $order,
                                            'month' => $existing->period_month?->format('Y-m') ?? '—',
                                        ]));
                                    }
                                };
                            })
                            ->dehydrateStateUsing(fn ($state) => max(1, (int) ($state ?: 1))),

                        TextInput::make('scheduled_amount')
                            ->label(__('funds.rosca_fund_payments.fields.scheduled_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->required()
                            ->disabled()
                            ->dehydrated()
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0)),

                        TextInput::make('paid_amount')
                            ->label(__('funds.rosca_fund_payments.fields.paid_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->minValue(0)
                            ->maxValue(function (callable $get, ?RoscaFundPayment $record): ?float {
                                $scheduled = (float) ($record?->scheduled_amount ?? $get('scheduled_amount') ?? 0);
                                if ($record !== null) {
                                    return max($scheduled, (float) $record->paid_amount);
                                }

                                return $scheduled > 0 ? $scheduled : null;
                            })
                            ->required()
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->reactive()
                            ->afterStateUpdated(function ($state, callable $set, callable $get) {
                                $scheduled = (float) ($get('scheduled_amount') ?? 0);
                                $paid = (float) $state;
                                if ($paid >= $scheduled && $scheduled > 0) {
                                    $set('payment_status', FundPaymentStatus::PAID->value);
                                    $set('payment_date', now()->toDateString());
                                } elseif ($paid > 0) {
                                    $set('payment_status', FundPaymentStatus::PARTIAL->value);
                                } else {
                                    $set('payment_status', FundPaymentStatus::UNPAID->value);
                                }
                            }),

                        Select::make('payment_status')
                            ->label(__('funds.rosca_fund_payments.fields.payment_status'))
                            ->options(FundPaymentStatus::class)
                            ->default(FundPaymentStatus::UNPAID->value)
                            ->required(),

                        DatePicker::make('payment_date')
                            ->label(__('funds.rosca_fund_payments.fields.payment_date'))
                            ->default(now()),

                        Toggle::make('is_bond_closed')
                            ->label(__('funds.rosca_fund_payments.fields.is_bond_closed'))
                            ->default(false),

                        Textarea::make('notes')
                            ->label(__('funds.rosca_fund_payments.fields.notes'))
                            ->columnSpanFull()
                            ->rows(2),
                    ]),
            ]);
    }
}
