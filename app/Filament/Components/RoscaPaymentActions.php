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
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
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

        $resolvePreview = static function (mixed $fundId, mixed $periodMonth, mixed $scope = null) use (&$previewCache): ?array {
            if (! is_numeric($fundId)) {
                return null;
            }

            $normalizedScope = $scope === RoscaPaymentBatchService::SCOPE_FULL_FUND
                ? RoscaPaymentBatchService::SCOPE_FULL_FUND
                : RoscaPaymentBatchService::SCOPE_SINGLE_MONTH;
            $month = RoscaPaymentBatchService::normalizePeriodMonth($periodMonth);
            $cacheKey = (int) $fundId.':'.$normalizedScope.':'.($month['target_date'] ?? (blank($periodMonth) ? 'none' : 'invalid'));

            if (! array_key_exists($cacheKey, $previewCache)) {
                $previewCache[$cacheKey] = RoscaPaymentBatchService::previewGenerationById((int) $fundId, $periodMonth, $normalizedScope);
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
                $preview = $resolvePreview(
                    $formData['rosca_fund_id'] ?? null,
                    $formData['period_month'] ?? null,
                    $formData['generation_scope'] ?? RoscaPaymentBatchService::SCOPE_SINGLE_MONTH,
                );

                return $action->disabled(! (bool) ($preview['can_generate'] ?? false));
            })
            ->visible(fn (): bool => (bool) auth()->user()?->can('create', RoscaFundPayment::class))
            ->fillForm(function () use ($resolveSelectedFundIds, $resolvePreview): array {
                $defaultFundId = RoscaPaymentBatchService::resolveSingleActiveFundId($resolveSelectedFundIds());
                $today = now()->toDateString();
                $fundStart = RoscaPaymentBatchService::resolveFundStartDate($defaultFundId);
                $defaultMonth = ($fundStart !== null && $today < $fundStart) ? $fundStart : $today;
                $defaultScope = RoscaPaymentBatchService::SCOPE_SINGLE_MONTH;
                $preview = $resolvePreview($defaultFundId, $defaultMonth, $defaultScope);

                return [
                    'rosca_fund_id' => $defaultFundId,
                    'generation_scope' => $defaultScope,
                    'period_month' => $defaultMonth,
                    'notes' => null,
                    'fingerprint' => (string) ($preview['fingerprint'] ?? ''),
                ];
            })
            ->form(self::generateFormSchema($resolvePreview))
            ->action(function (array $data, Action $action) use ($afterGenerated, &$previewCache): void {
                $previewCache = [];
                $fundId = $data['rosca_fund_id'] ?? null;
                $scope = (string) ($data['generation_scope'] ?? RoscaPaymentBatchService::SCOPE_SINGLE_MONTH);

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
                        scope: $scope,
                    );

                    $afterGenerated();

                    $notificationTitle = $scope === RoscaPaymentBatchService::SCOPE_FULL_FUND
                        ? __('funds.rosca_fund_payments.notifications.bulk_generated_full_fund', [
                            'created' => $result['created_count'],
                            'skipped' => $result['skipped_count'],
                            'amount' => number_format($result['total_scheduled_amount'], 2),
                            'range' => $result['period_label'],
                        ])
                        : __('funds.rosca_fund_payments.notifications.bulk_generated', [
                            'created' => $result['created_count'],
                            'skipped' => $result['skipped_count'],
                            'amount' => number_format($result['total_scheduled_amount'], 2),
                            'month' => $result['period_month'],
                        ]);

                    Notification::make()
                        ->title($notificationTitle)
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
            ->modalWidth(Width::ThreeExtraLarge)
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
                        closeBond: false,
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
     * @param  callable(mixed, mixed, mixed): ?array  $resolvePreview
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
                        ->afterStateUpdated(function ($state, callable $set, callable $get) use ($resolvePreview): void {
                            $periodMonth = $get('period_month');
                            $fundStart = RoscaPaymentBatchService::resolveFundStartDate($state);
                            $normalized = RoscaPaymentBatchService::normalizePeriodMonth($periodMonth);

                            if ($fundStart !== null && ($normalized === null || $normalized['target_date'] < $fundStart)) {
                                $periodMonth = $fundStart;
                                $set('period_month', $fundStart);
                            }

                            $set(
                                'fingerprint',
                                (string) ($resolvePreview($state, $periodMonth, $get('generation_scope'))['fingerprint'] ?? '')
                            );
                        }),

                    DatePicker::make('period_month')
                        ->label(__('funds.rosca_fund_payments.fields.period_month'))
                        ->native(false)
                        ->displayFormat('Y-m-d')
                        ->format('Y-m-d')
                        ->minDate(fn (callable $get): ?string => RoscaPaymentBatchService::resolveFundStartDate($get('rosca_fund_id')))
                        ->closeOnDateSelection()
                        ->default(now()->toDateString())
                        ->required(fn (callable $get): bool => ($get('generation_scope') ?? RoscaPaymentBatchService::SCOPE_SINGLE_MONTH) === RoscaPaymentBatchService::SCOPE_SINGLE_MONTH)
                        ->live()
                        ->afterStateUpdated(fn ($state, callable $set, callable $get) => $set(
                            'fingerprint',
                            (string) ($resolvePreview($get('rosca_fund_id'), $state, $get('generation_scope'))['fingerprint'] ?? '')
                        )),

                    Radio::make('generation_scope')
                        ->label(__('funds.rosca_fund_payments.fields.generation_scope'))
                        ->options([
                            RoscaPaymentBatchService::SCOPE_SINGLE_MONTH => __('funds.rosca_fund_payments.generate_modal.scope_single_month'),
                            RoscaPaymentBatchService::SCOPE_FULL_FUND => __('funds.rosca_fund_payments.generate_modal.scope_full_fund'),
                        ])
                        ->default(RoscaPaymentBatchService::SCOPE_SINGLE_MONTH)
                        ->inline()
                        ->inlineLabel(false)
                        ->required()
                        ->live()
                        ->columnSpanFull()
                        ->afterStateUpdated(fn ($state, callable $set, callable $get) => $set(
                            'fingerprint',
                            (string) ($resolvePreview($get('rosca_fund_id'), $get('period_month'), $state)['fingerprint'] ?? '')
                        )),
                ]),

            Hidden::make('fingerprint'),

            Placeholder::make('generation_preview')
                ->hiddenLabel()
                ->content(fn (callable $get): HtmlString => new HtmlString(
                    view('filament.rosca.generate-payments-preview', [
                        'preview' => $resolvePreview($get('rosca_fund_id'), $get('period_month'), $get('generation_scope')),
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

            Grid::make(12)
                ->extraAttributes(['class' => 'rosca-confirm-grid-end'])
                ->schema([
                    TextInput::make('amount_to_pay')
                        ->label(__('funds.rosca_fund_payments.confirm_modal.amount_to_pay'))
                        ->numeric()
                        ->prefix('SAR')
                        ->minValue(0.01)
                        ->maxValue(fn (RoscaFundPayment $record): float => RoscaFundCalculator::fromCents(max(
                            0,
                            RoscaFundCalculator::toCents($record->scheduled_amount) - RoscaFundCalculator::toCents($record->paid_amount),
                        )))
                        ->required()
                        ->live(onBlur: true)
                        ->columnSpan(['default' => 12, 'sm' => 5]),

                    DatePicker::make('payment_date')
                        ->label(__('funds.rosca_fund_payments.fields.payment_date'))
                        ->default(now())
                        ->required()
                        ->columnSpan(['default' => 12, 'sm' => 7]),
                ]),

            Textarea::make('notes')
                ->label(__('funds.rosca_fund_payments.fields.notes'))
                ->rows(1)
                ->autosize()
                ->maxLength(1000),
        ];
    }

    public static function rethrowFormValidationException(ValidationException $exception, ?string $title = null): never
    {
        $messages = [];
        foreach ($exception->errors() as $field => $fieldMessages) {
            $key = str_starts_with($field, 'data.') ? $field : "data.{$field}";
            $messages[$key] = $fieldMessages;
        }

        self::notifyFormValidationError($exception, $title);

        throw ValidationException::withMessages($messages);
    }

    public static function notifyFormValidationError(ValidationException $exception, ?string $title = null): void
    {
        if (! ($firstMessage = collect($exception->errors())->flatten()->first())) {
            return;
        }

        $notification = Notification::make()->danger();

        if ($title !== null) {
            $notification->title($title)->body(e((string) $firstMessage))->seconds(10);
        } else {
            $notification->title((string) $firstMessage);
        }

        $notification->send();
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
