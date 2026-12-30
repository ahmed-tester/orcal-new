<?php

namespace App\Filament\Components;

use App\Models\RoscaFundPayment;
use App\Services\Financial\Funds\BulkPayment\RoscaBulkPaymentInput;
use App\Services\Financial\Funds\BulkPayment\RoscaBulkPaymentService;
use App\Services\Panel\FilterBarService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Centered Filament table header action for ROSCA bulk installment settlement.
 * Stores the last preview fingerprint in server-side session (never writable via client form state).
 */
class RoscaBulkPaymentAction
{
    private const PREVIEW_PER_PAGE = 10;

    private const SESSION_KEY_PREFIX = 'rosca_bulk_payment.preview.';

    public static function make(): Action
    {
        $service = app(RoscaBulkPaymentService::class);
        $resolvePreview = self::makePreviewResolver($service);
        $syncServerFingerprint = self::makeFingerprintSynchronizer($resolvePreview);

        return Action::make('bulkPayRoscaInstallments')
            ->label(__('funds.rosca_fund_payments.bulk_payment.action_label'))
            ->icon('heroicon-o-banknotes')
            ->color('primary')
            ->modalHeading(__('funds.rosca_fund_payments.bulk_payment.modal_heading'))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(function (Action $action, mixed $livewire) use ($resolvePreview): Action {
                $mounted = is_array($livewire->mountedActions ?? null) ? end($livewire->mountedActions) : null;
                $formData = is_array($mounted['data'] ?? null) ? $mounted['data'] : [];
                $preview = $resolvePreview($formData);
                $canConfirm = (bool) ($preview['can_confirm'] ?? false);

                $label = $canConfirm
                    ? __('funds.rosca_fund_payments.bulk_payment.submit_with_amount', [
                        'amount' => number_format((float) ($preview['total_amount'] ?? 0), 2),
                    ])
                    : __('funds.rosca_fund_payments.bulk_payment.submit_default');

                return $action
                    ->label($label)
                    ->disabled(! $canConfirm)
                    ->extraAttributes(['wire:loading.attr' => 'disabled']);
            })
            ->visible(fn (): bool => (bool) (
                auth()->user()?->can('viewAny', RoscaFundPayment::class)
                && auth()->user()?->can('update', new RoscaFundPayment)
            ))
            ->fillForm(function (mixed $livewire) use ($service): array {
                $service->clearPreviewCache();
                $selectedFundIds = FilterBarService::values($livewire->roscaFundId ?? null);
                $defaultFundId = $service->resolveSingleEligibleFundId($selectedFundIds, auth()->user());
                $previewToken = (string) Str::uuid();
                self::clearStoredFingerprint($previewToken);

                return [
                    'preview_token' => $previewToken,
                    'rosca_fund_id' => $defaultFundId,
                    'member_scope' => RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS,
                    'member_id' => null,
                    'month_keys' => [],
                    'payment_date' => now()->toDateString(),
                    'close_bond' => false,
                    'excluded_member_ids' => [],
                    'preview_search' => '',
                    'preview_page' => 1,
                ];
            })
            ->form(self::formSchema($service, $resolvePreview, $syncServerFingerprint))
            ->action(function (array $data, Action $action, mixed $livewire) use ($service): void {
                $previewToken = is_string($data['preview_token'] ?? null) ? trim($data['preview_token']) : '';
                $expectedFingerprint = self::readStoredFingerprint($previewToken);

                try {
                    $input = RoscaBulkPaymentInput::validated(
                        fundId: $data['rosca_fund_id'] ?? null,
                        memberScope: $data['member_scope'] ?? null,
                        memberId: $data['member_id'] ?? null,
                        monthKeys: $data['month_keys'] ?? [],
                        paymentDate: $data['payment_date'] ?? null,
                        closeBond: $data['close_bond'] ?? false,
                        excludedMemberIds: $data['excluded_member_ids'] ?? [],
                    );

                    $result = $service->execute(
                        input: $input,
                        expectedFingerprint: $expectedFingerprint,
                        actor: auth()->user(),
                    );

                    self::clearStoredFingerprint($previewToken);

                    if (method_exists($livewire, 'resetTable')) {
                        $livewire->resetTable();
                    }

                    Notification::make()
                        ->title(__('funds.rosca_fund_payments.bulk_payment.notifications.success', [
                            'members' => $result['included_members_count'],
                            'vouchers' => $result['included_vouchers_count'],
                            'amount' => number_format($result['total_amount'], 2),
                        ]))
                        ->success()
                        ->send();
                } catch (ValidationException|AuthorizationException $e) {
                    $message = $e instanceof ValidationException
                        ? (collect($e->errors())->flatten()->first() ?? $e->getMessage())
                        : $e->getMessage();

                    Notification::make()
                        ->title($message)
                        ->danger()
                        ->send();

                    $action->halt();
                }
            });
    }

    /**
     * @return callable(array<string, mixed>): ?array<string, mixed>
     */
    private static function makePreviewResolver(RoscaBulkPaymentService $service): callable
    {
        return static function (array $state) use ($service): ?array {
            $input = RoscaBulkPaymentInput::fromRaw(
                fundId: $state['rosca_fund_id'] ?? null,
                memberScope: $state['member_scope'] ?? RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS,
                memberId: $state['member_id'] ?? null,
                monthKeys: $state['month_keys'] ?? [],
                paymentDate: $state['payment_date'] ?? null,
                closeBond: $state['close_bond'] ?? false,
                excludedMemberIds: $state['excluded_member_ids'] ?? [],
            );

            if ($input === null || $input->monthKeys === []) {
                return null;
            }

            if ($input->memberScope === RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER && $input->memberId === null) {
                return null;
            }

            try {
                return $service->preview($input, auth()->user());
            } catch (AuthorizationException) {
                return null;
            }
        };
    }

    /**
     * @param  callable(array<string, mixed>): ?array<string, mixed>  $resolvePreview
     * @return callable(callable): void
     */
    private static function makeFingerprintSynchronizer(callable $resolvePreview): callable
    {
        return static function (callable $get) use ($resolvePreview): void {
            $token = is_string($get('preview_token')) ? trim($get('preview_token')) : '';
            if ($token === '') {
                return;
            }

            $preview = $resolvePreview([
                'rosca_fund_id' => $get('rosca_fund_id'),
                'member_scope' => $get('member_scope'),
                'member_id' => $get('member_id'),
                'month_keys' => $get('month_keys'),
                'payment_date' => $get('payment_date'),
                'close_bond' => $get('close_bond'),
                'excluded_member_ids' => $get('excluded_member_ids'),
            ]);

            self::storeFingerprint($token, (string) ($preview['fingerprint'] ?? ''));
        };
    }

    private static function sessionKey(string $token): ?string
    {
        $actorId = auth()->id();
        if ($actorId === null || trim($token) === '') {
            return null;
        }

        return self::SESSION_KEY_PREFIX.(int) $actorId.'.'.trim($token);
    }

    private static function storeFingerprint(string $token, string $fingerprint): void
    {
        $key = self::sessionKey($token);
        if ($key === null) {
            return;
        }

        if ($fingerprint === '') {
            session()->forget($key);

            return;
        }

        session()->put($key, $fingerprint);
    }

    private static function readStoredFingerprint(string $token): string
    {
        $key = self::sessionKey($token);

        return $key !== null ? (string) session()->get($key, '') : '';
    }

    private static function clearStoredFingerprint(string $token): void
    {
        $key = self::sessionKey($token);
        if ($key !== null) {
            session()->forget($key);
        }
    }

    /**
     * @param  callable(array<string, mixed>): ?array<string, mixed>  $resolvePreview
     * @param  callable(callable): void  $syncServerFingerprint
     * @return array<int, mixed>
     */
    private static function formSchema(
        RoscaBulkPaymentService $service,
        callable $resolvePreview,
        callable $syncServerFingerprint,
    ): array {
        return [
            Hidden::make('preview_token')
                ->default(''),

            Grid::make(12)
                ->schema([
                    Select::make('rosca_fund_id')
                        ->label(__('funds.rosca_fund_payments.fields.fund'))
                        ->options(fn (): array => $service->eligibleFundsOptions(auth()->user()))
                        ->searchable()
                        ->preload()
                        ->required()
                        ->live()
                        ->columnSpan(['default' => 12, 'md' => 6])
                        ->afterStateUpdated(function (callable $get, callable $set): void {
                            $set('member_id', null);
                            $set('month_keys', []);
                            $set('excluded_member_ids', []);
                            $set('preview_search', '');
                            $set('preview_page', 1);
                            self::clearStoredFingerprint((string) ($get('preview_token') ?? ''));
                        }),

                    Radio::make('member_scope')
                        ->label(__('funds.rosca_fund_payments.bulk_payment.fields.member_scope'))
                        ->options([
                            RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS => __('funds.rosca_fund_payments.bulk_payment.scopes.all_members'),
                            RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER => __('funds.rosca_fund_payments.bulk_payment.scopes.single_member'),
                        ])
                        ->default(RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS)
                        ->inline()
                        ->inlineLabel(false)
                        ->required()
                        ->live()
                        ->columnSpan(['default' => 12, 'md' => 6])
                        ->afterStateUpdated(function (callable $get, callable $set) use ($syncServerFingerprint): void {
                            $set('member_id', null);
                            $set('excluded_member_ids', []);
                            $set('preview_search', '');
                            $set('preview_page', 1);
                            $syncServerFingerprint($get);
                        }),

                    Select::make('member_id')
                        ->label(__('funds.rosca_fund_payments.fields.member'))
                        ->placeholder(__('funds.rosca_fund_payments.bulk_payment.placeholders.search_member'))
                        ->searchable()
                        ->options(fn (callable $get): array => is_numeric($get('rosca_fund_id'))
                            ? $service->searchFundMembers((int) $get('rosca_fund_id'), null, 50, auth()->user())
                            : [])
                        ->getSearchResultsUsing(fn (string $search, callable $get): array => is_numeric($get('rosca_fund_id'))
                            ? $service->searchFundMembers((int) $get('rosca_fund_id'), $search, 50, auth()->user())
                            : [])
                        ->getOptionLabelUsing(fn (mixed $value, callable $get): ?string => is_numeric($get('rosca_fund_id'))
                            ? $service->memberOptionLabel((int) $get('rosca_fund_id'), $value)
                            : null)
                        ->visible(fn (callable $get): bool => $get('member_scope') === RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER)
                        ->required(fn (callable $get): bool => $get('member_scope') === RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER)
                        ->live()
                        ->columnSpan(['default' => 12, 'md' => 6])
                        ->afterStateUpdated(function (callable $get, callable $set) use ($syncServerFingerprint): void {
                            $set('excluded_member_ids', []);
                            $set('preview_page', 1);
                            $syncServerFingerprint($get);
                        }),

                    Select::make('month_keys')
                        ->label(__('funds.rosca_fund_payments.bulk_payment.fields.months'))
                        ->placeholder(__('funds.rosca_fund_payments.bulk_payment.placeholders.select_months'))
                        ->multiple()
                        ->searchable()
                        ->options(fn (callable $get): array => $service->monthOptionsForFund($get('rosca_fund_id')))
                        ->required()
                        ->live()
                        ->columnSpan(fn (callable $get): array => $get('member_scope') === RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER
                            ? ['default' => 12, 'md' => 6]
                            : ['default' => 12])
                        ->afterStateUpdated(function (callable $get, callable $set) use ($syncServerFingerprint): void {
                            $set('preview_page', 1);
                            $syncServerFingerprint($get);
                        }),

                    DatePicker::make('payment_date')
                        ->label(__('funds.rosca_fund_payments.fields.payment_date'))
                        ->native(false)
                        ->displayFormat('Y-m-d')
                        ->format('Y-m-d')
                        ->closeOnDateSelection()
                        ->default(now()->toDateString())
                        ->required()
                        ->live()
                        ->columnSpan(['default' => 12, 'md' => 5])
                        ->afterStateUpdated(fn (callable $get) => $syncServerFingerprint($get)),

                    Checkbox::make('close_bond')
                        ->label(__('funds.rosca_fund_payments.bulk_payment.fields.close_bond'))
                        ->default(false)
                        ->live()
                        ->columnSpan(['default' => 12, 'md' => 7])
                        ->extraAttributes(['class' => 'mt-2'])
                        ->afterStateUpdated(fn (callable $get) => $syncServerFingerprint($get)),
                ]),

            TextInput::make('preview_search')
                ->label(__('funds.rosca_fund_payments.bulk_payment.fields.preview_search'))
                ->placeholder(__('funds.rosca_fund_payments.bulk_payment.placeholders.preview_search'))
                ->prefixIcon('heroicon-o-magnifying-glass')
                ->live(debounce: 300)
                ->visible(fn (callable $get): bool => is_numeric($get('rosca_fund_id'))
                    && ! empty($get('month_keys'))
                    && $get('member_scope') === RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS)
                ->afterStateUpdated(fn (callable $set) => $set('preview_page', 1)),

            Hidden::make('excluded_member_ids')
                ->default([])
                ->live()
                ->afterStateUpdated(fn (callable $get) => $syncServerFingerprint($get)),

            Hidden::make('preview_page')
                ->default(1)
                ->live(),

            Placeholder::make('bulk_payment_preview')
                ->hiddenLabel()
                ->content(function (callable $get, Placeholder $component) use ($service, $resolvePreview): HtmlString {
                    $preview = $resolvePreview([
                        'rosca_fund_id' => $get('rosca_fund_id'),
                        'member_scope' => $get('member_scope'),
                        'member_id' => $get('member_id'),
                        'month_keys' => $get('month_keys'),
                        'payment_date' => $get('payment_date'),
                        'close_bond' => $get('close_bond'),
                        'excluded_member_ids' => $get('excluded_member_ids'),
                    ]);

                    $pagination = $preview !== null
                        ? $service->previewBuilder()->paginateMemberGroups(
                            memberGroups: $preview['member_groups'] ?? [],
                            search: (string) ($get('preview_search') ?? ''),
                            page: max(1, (int) ($get('preview_page') ?? 1)),
                            perPage: self::PREVIEW_PER_PAGE,
                        )
                        : null;

                    $containerPath = (string) ($component->getContainer()->getStatePath() ?? 'mountedActions.0.data');

                    return new HtmlString(
                        view('filament.rosca.bulk-payment-preview', [
                            'preview' => $preview,
                            'pagination' => $pagination,
                            'formStatePath' => $containerPath,
                        ])->render()
                    );
                }),
        ];
    }
}
