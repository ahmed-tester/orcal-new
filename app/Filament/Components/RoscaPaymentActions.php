<?php

namespace App\Filament\Components;

use App\Enums\FundPaymentStatus;
use App\Models\RoscaFundPayment;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaPaymentBatchService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

/**
 * Reusable Filament Actions for ROSCA monthly batch payment generation
 * and per-row full/partial payment confirmation.
 */
class RoscaPaymentActions
{
    /**
     * @param  callable(): array<int, mixed>  $resolveSelectedFundIds
     * @param  callable(): void  $afterGenerated
     */
    public static function generateForFundAction(
        callable $resolveSelectedFundIds,
        callable $afterGenerated,
    ): Action {
        $previewCache = [];

        $resolvePreview = static function (mixed $fundId, mixed $periodMonth) use (&$previewCache): ?array {
            if (! is_numeric($fundId)) {
                return null;
            }

            $month = RoscaPaymentBatchService::normalizePeriodMonth($periodMonth);
            $cacheKey = (int) $fundId.':'.($month['month_key'] ?? 'invalid');

            if (! array_key_exists($cacheKey, $previewCache)) {
                $previewCache[$cacheKey] = RoscaPaymentBatchService::previewGenerationById((int) $fundId, $periodMonth);
            }

            return $previewCache[$cacheKey];
        };

        return Action::make('generateFundPayments')
            ->label(__('funds.rosca_fund_payments.actions.generate_for_fund'))
            ->icon('heroicon-o-squares-plus')
            ->color('success')
            ->modalHeading(__('funds.rosca_fund_payments.actions.generate_for_fund_heading'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.rosca_fund_payments.actions.generate_for_fund_submit'))
            ->modalSubmitAction(function (Action $action, mixed $livewire) use ($resolvePreview): Action {
                $mounted = is_array($livewire->mountedActions ?? null) ? end($livewire->mountedActions) : null;
                $formData = is_array($mounted['data'] ?? null) ? $mounted['data'] : [];
                $preview = $resolvePreview($formData['rosca_fund_id'] ?? null, $formData['period_month'] ?? null);

                return $action->disabled(! (bool) ($preview['can_generate'] ?? false));
            })
            ->visible(fn (): bool => (bool) auth()->user()?->can('create', RoscaFundPayment::class))
            ->fillForm(function () use ($resolveSelectedFundIds, $resolvePreview): array {
                $defaultFundId = RoscaPaymentBatchService::resolveSingleActiveFundId($resolveSelectedFundIds());
                $defaultMonth = now()->startOfMonth()->toDateString();
                $preview = $resolvePreview($defaultFundId, $defaultMonth);

                return [
                    'rosca_fund_id' => $defaultFundId,
                    'period_month' => $defaultMonth,
                    'notes' => null,
                    'fingerprint' => (string) ($preview['fingerprint'] ?? ''),
                ];
            })
            ->form(self::generateFormSchema($resolvePreview))
            ->action(function (array $data, Action $action) use ($afterGenerated, &$previewCache): void {
                $previewCache = [];
                $fundId = $data['rosca_fund_id'] ?? null;

                if (! is_numeric($fundId)) {
                    self::notifyDanger(__('funds.rosca_fund_members.validation.fund_required'));
                    $action->halt();
                }

                try {
                    $result = RoscaPaymentBatchService::generateForFund(
                        fund: (int) $fundId,
                        periodMonth: $data['period_month'] ?? null,
                        notes: $data['notes'] ?? null,
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        actor: auth()->user(),
                    );

                    $afterGenerated();

                    Notification::make()
                        ->title(__('funds.rosca_fund_payments.notifications.bulk_generated', [
                            'created' => $result['created_count'],
                            'skipped' => $result['skipped_count'],
                            'amount' => number_format($result['total_scheduled_amount'], 2),
                            'month' => $result['month_key'],
                        ]))
                        ->success()
                        ->send();
                } catch (ValidationException|AuthorizationException $e) {
                    self::notifyException($e);
                    $action->halt();
                }
            });
    }

    public static function confirmPaymentAction(): Action
    {
        return Action::make('confirmPayment')
            ->label(__('funds.rosca_fund_payments.actions.confirm_payment'))
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->button()
            ->size('sm')
            ->modalHeading(__('funds.rosca_fund_payments.actions.confirm_payment_heading'))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel(__('funds.rosca_fund_payments.actions.confirm_payment_submit'))
            ->visible(fn (RoscaFundPayment $record): bool => ! $record->is_bond_closed
                && $record->payment_status !== FundPaymentStatus::PAID
                && (bool) auth()->user()?->can('update', $record))
            ->fillForm(fn (RoscaFundPayment $record): array => self::fillConfirmForm($record))
            ->form(self::confirmFormSchema())
            ->action(function (RoscaFundPayment $record, array $data, Action $action): void {
                try {
                    $result = RoscaPaymentBatchService::confirmPayment(
                        payment: $record,
                        amountToPay: (float) ($data['amount_to_pay'] ?? 0),
                        paymentDate: $data['payment_date'] ?? null,
                        closeBond: (bool) ($data['is_bond_closed'] ?? false),
                        notes: $data['notes'] ?? null,
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        actor: auth()->user(),
                        updateNotes: true,
                    );

                    Notification::make()
                        ->title(__('funds.rosca_fund_payments.notifications.payment_confirmed', [
                            'member' => $result['member_name'],
                            'amount' => number_format($result['confirmed_amount'], 2),
                            'status' => $result['status_label'],
                        ]))
                        ->success()
                        ->send();
                } catch (ValidationException|AuthorizationException $e) {
                    self::notifyException($e);
                    $action->halt();
                }
            });
    }

    /**
     * @param  callable(mixed, mixed): ?array  $resolvePreview
     * @return array<int, mixed>
     */
    private static function generateFormSchema(callable $resolvePreview): array
    {
        return [
            Grid::make(2)
                ->schema([
                    Select::make('rosca_fund_id')
                        ->label(__('funds.rosca_fund_payments.fields.fund'))
                        ->options(fn (): array => RoscaPaymentBatchService::activeFundsOptions())
                        ->searchable()
                        ->preload()
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn ($state, callable $set, callable $get) => $set(
                            'fingerprint',
                            (string) ($resolvePreview($state, $get('period_month'))['fingerprint'] ?? '')
                        )),

                    DatePicker::make('period_month')
                        ->label(__('funds.rosca_fund_payments.fields.period_month'))
                        ->native(false)
                        ->displayFormat('Y-m')
                        ->format('Y-m-d')
                        ->closeOnDateSelection()
                        ->default(now()->startOfMonth()->toDateString())
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn ($state, callable $set, callable $get) => $set(
                            'fingerprint',
                            (string) ($resolvePreview($get('rosca_fund_id'), $state)['fingerprint'] ?? '')
                        )),
                ]),

            Hidden::make('fingerprint'),

            Placeholder::make('generation_preview')
                ->hiddenLabel()
                ->content(fn (callable $get): HtmlString => new HtmlString(
                    view('filament.rosca.generate-payments-preview', [
                        'preview' => $resolvePreview($get('rosca_fund_id'), $get('period_month')),
                    ])->render()
                )),

            Textarea::make('notes')
                ->label(__('funds.rosca_fund_payments.fields.notes'))
                ->rows(2)
                ->maxLength(1000),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function fillConfirmForm(RoscaFundPayment $record): array
    {
        $remainingCents = max(
            0,
            RoscaFundCalculator::toCents($record->scheduled_amount) - RoscaFundCalculator::toCents($record->paid_amount)
        );

        return [
            'fingerprint' => RoscaPaymentBatchService::confirmationFingerprint($record),
            'amount_to_pay' => $remainingCents > 0 ? RoscaFundCalculator::fromCents($remainingCents) : null,
            'payment_date' => now()->toDateString(),
            'is_bond_closed' => false,
            'notes' => $record->notes,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private static function confirmFormSchema(): array
    {
        return [
            Hidden::make('fingerprint'),

            Placeholder::make('payment_summary')
                ->hiddenLabel()
                ->content(fn (RoscaFundPayment $record, callable $get): HtmlString => new HtmlString(
                    view('filament.rosca.confirm-payment-summary', [
                        'preview' => RoscaPaymentBatchService::previewConfirmation(
                            $record,
                            is_numeric($get('amount_to_pay')) ? (float) $get('amount_to_pay') : 0.0,
                        ),
                    ])->render()
                )),

            Grid::make(2)
                ->schema([
                    TextInput::make('amount_to_pay')
                        ->label(__('funds.rosca_fund_payments.confirm_modal.amount_to_pay'))
                        ->numeric()
                        ->prefix('SAR')
                        ->minValue(0.01)
                        ->required()
                        ->live(onBlur: true)
                        ->afterStateUpdated(function ($state, callable $set, RoscaFundPayment $record): void {
                            if (! RoscaPaymentBatchService::canCloseBondForAmount($record, $state)) {
                                $set('is_bond_closed', false);
                            }
                        }),

                    DatePicker::make('payment_date')
                        ->label(__('funds.rosca_fund_payments.fields.payment_date'))
                        ->default(now())
                        ->required(),
                ]),

            Toggle::make('is_bond_closed')
                ->label(__('funds.rosca_fund_payments.fields.is_bond_closed'))
                ->default(false)
                ->disabled(fn (callable $get, RoscaFundPayment $record): bool => ! RoscaPaymentBatchService::canCloseBondForAmount($record, $get('amount_to_pay'))),

            Textarea::make('notes')
                ->label(__('funds.rosca_fund_payments.fields.notes'))
                ->rows(2)
                ->maxLength(1000),
        ];
    }

    public static function rethrowFormValidationException(ValidationException $exception): never
    {
        $messages = [];
        foreach ($exception->errors() as $field => $fieldMessages) {
            $key = str_starts_with($field, 'data.') ? $field : "data.{$field}";
            $messages[$key] = $fieldMessages;
        }

        if ($firstMessage = collect($exception->errors())->flatten()->first()) {
            self::notifyDanger((string) $firstMessage);
        }

        throw ValidationException::withMessages($messages);
    }

    private static function notifyException(ValidationException|AuthorizationException $exception): void
    {
        $message = $exception instanceof ValidationException
            ? (collect($exception->errors())->flatten()->first() ?? $exception->getMessage())
            : $exception->getMessage();

        self::notifyDanger($message);
    }

    private static function notifyDanger(string $message): void
    {
        Notification::make()
            ->title($message)
            ->danger()
            ->send();
    }
}
