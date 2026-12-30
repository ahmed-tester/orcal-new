<?php

namespace App\Filament\Components;

use App\Filament\Resources\RoscaFundMembers\RoscaFundMemberResource;
use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Filament\Resources\RoscaFunds\RoscaFundResource;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Services\Financial\Funds\Deletion\RoscaDeletionService;
use App\Services\Financial\Funds\FundFilterOptions;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Reusable Filament Actions for active Super Admin permanent deletion across ROSCA resources.
 */
class RoscaDeletionActions
{
    public static function canUse(): bool
    {
        return RoscaDeletionService::canForceDelete(auth()->user());
    }

    public static function deleteFundForceAction(bool $redirectToIndex = false): Action
    {
        return Action::make('forceDeleteFund')
            ->label(__('funds.force_deletion.actions.delete_fund'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (): bool => self::canUse())
            ->modalHeading(__('funds.force_deletion.headings.delete_fund'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.force_deletion.actions.confirm_submit'))
            ->modalCancelActionLabel(__('funds.force_deletion.actions.cancel'))
            ->modalSubmitAction(fn (Action $action, RoscaFund $record): Action => self::toggleSubmitByPreview(
                $action,
                self::safePreview(fn () => RoscaDeletionService::previewFunds([(int) $record->id])),
            ))
            ->fillForm(fn (RoscaFund $record): array => self::defaultConfirmationFill(
                self::safePreview(fn () => RoscaDeletionService::previewFunds([(int) $record->id])),
            ))
            ->form(fn (RoscaFund $record): array => self::confirmationSchema(
                fn () => self::safePreview(fn () => RoscaDeletionService::previewFunds([(int) $record->id])),
            ))
            ->action(function (RoscaFund $record, array $data, Action $action) use ($redirectToIndex) {
                $result = self::runOrHalt(
                    fn () => RoscaDeletionService::deleteFunds(
                        fundIds: [(int) $record->id],
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        confirmed: (bool) ($data['confirm_permanent_deletion'] ?? false),
                    ),
                    $action,
                );

                self::notifySuccess(__('funds.force_deletion.notifications.deleted_funds', [
                    'funds' => $result['counts']['funds_count'],
                    'members' => $result['counts']['members_count'],
                    'payments' => $result['counts']['payments_count'],
                ]));

                if ($redirectToIndex) {
                    return redirect()->to(RoscaFundResource::getUrl('index'));
                }
            });
    }

    public static function deleteFundsForceBulkAction(): BulkAction
    {
        return BulkAction::make('forceDeleteFundsBulk')
            ->label(__('funds.force_deletion.actions.delete_funds_bulk'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (): bool => self::canUse())
            ->modalHeading(__('funds.force_deletion.headings.delete_funds_bulk'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.force_deletion.actions.confirm_submit'))
            ->modalCancelActionLabel(__('funds.force_deletion.actions.cancel'))
            ->deselectRecordsAfterCompletion()
            ->modalSubmitAction(fn (Action $action, Collection $records): Action => self::toggleSubmitByPreview(
                $action,
                $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewFunds($records->pluck('id')->all())),
            ))
            ->fillForm(fn (Collection $records): array => self::defaultConfirmationFill(
                $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewFunds($records->pluck('id')->all())),
            ))
            ->form(fn (Collection $records): array => self::confirmationSchema(
                fn () => $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewFunds($records->pluck('id')->all())),
            ))
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                if ($records->isEmpty()) {
                    return;
                }

                $result = self::runOrHalt(
                    fn () => RoscaDeletionService::deleteFunds(
                        fundIds: $records->pluck('id')->all(),
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        confirmed: (bool) ($data['confirm_permanent_deletion'] ?? false),
                    ),
                    $action,
                );

                self::notifySuccess(__('funds.force_deletion.notifications.deleted_funds', [
                    'funds' => $result['counts']['funds_count'],
                    'members' => $result['counts']['members_count'],
                    'payments' => $result['counts']['payments_count'],
                ]));
            });
    }

    public static function clearFundPaymentsAction(?callable $afterDeleted = null): Action
    {
        $previewCache = [];
        $resolvePreview = static function (int $fundId, bool $resetPayouts) use (&$previewCache): ?array {
            $key = $fundId.':'.($resetPayouts ? '1' : '0');
            if (! array_key_exists($key, $previewCache)) {
                $previewCache[$key] = self::safePreview(fn () => RoscaDeletionService::previewFundPayments($fundId, $resetPayouts));
            }

            return $previewCache[$key];
        };

        return Action::make('forceClearFundPayments')
            ->label(__('funds.force_deletion.actions.clear_fund_payments'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (): bool => self::canUse())
            ->modalHeading(__('funds.force_deletion.headings.clear_fund_payments'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.force_deletion.actions.confirm_submit'))
            ->modalCancelActionLabel(__('funds.force_deletion.actions.cancel'))
            ->modalSubmitAction(function (Action $action, RoscaFund $record, mixed $livewire) use ($resolvePreview): Action {
                $formData = self::currentMountedActionData($livewire);
                $resetPayouts = (bool) ($formData['reset_payouts'] ?? false);

                return self::toggleSubmitByPreview($action, $resolvePreview((int) $record->id, $resetPayouts));
            })
            ->fillForm(fn (RoscaFund $record): array => array_merge(
                ['reset_payouts' => false],
                self::defaultConfirmationFill($resolvePreview((int) $record->id, false)),
            ))
            ->form(fn (RoscaFund $record): array => self::clearFundPaymentsSchema(
                resolveFundId: static fn (): int => (int) $record->id,
                resolvePreview: $resolvePreview,
                includeFundSelector: false,
            ))
            ->action(function (RoscaFund $record, array $data, Action $action) use ($afterDeleted, &$previewCache): void {
                $previewCache = [];
                $result = self::runOrHalt(
                    fn () => RoscaDeletionService::deleteFundPayments(
                        fundId: (int) $record->id,
                        resetPayouts: (bool) ($data['reset_payouts'] ?? false),
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        confirmed: (bool) ($data['confirm_permanent_deletion'] ?? false),
                    ),
                    $action,
                );

                if ($afterDeleted !== null) {
                    $afterDeleted();
                }

                self::notifySuccess(__('funds.force_deletion.notifications.cleared_fund_payments', [
                    'payments' => $result['counts']['payments_count'],
                ]));
            });
    }

    /**
     * @param  callable(): array<int, mixed>  $resolveSelectedFundIds
     * @param  callable(): void  $afterDeleted
     */
    public static function clearFundPaymentsFromListAction(
        callable $resolveSelectedFundIds,
        callable $afterDeleted,
    ): Action {
        $previewCache = [];
        $resolvePreview = static function (int $fundId, bool $resetPayouts) use (&$previewCache): ?array {
            $key = $fundId.':'.($resetPayouts ? '1' : '0');
            if (! array_key_exists($key, $previewCache)) {
                $previewCache[$key] = self::safePreview(fn () => RoscaDeletionService::previewFundPayments($fundId, $resetPayouts));
            }

            return $previewCache[$key];
        };

        return Action::make('forceClearFundPaymentsFromList')
            ->label(__('funds.force_deletion.actions.clear_fund_payments'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (): bool => self::canUse())
            ->modalHeading(__('funds.force_deletion.headings.clear_fund_payments'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.force_deletion.actions.confirm_submit'))
            ->modalCancelActionLabel(__('funds.force_deletion.actions.cancel'))
            ->modalSubmitAction(function (Action $action, mixed $livewire) use ($resolvePreview): Action {
                $formData = self::currentMountedActionData($livewire);
                $fundId = $formData['rosca_fund_id'] ?? null;
                $resetPayouts = (bool) ($formData['reset_payouts'] ?? false);
                $preview = is_numeric($fundId) ? $resolvePreview((int) $fundId, $resetPayouts) : null;

                return self::toggleSubmitByPreview($action, $preview);
            })
            ->fillForm(function () use ($resolveSelectedFundIds, $resolvePreview): array {
                $selected = array_values(array_filter($resolveSelectedFundIds(), 'is_numeric'));
                $defaultFundId = count($selected) === 1 ? (int) $selected[0] : null;
                $preview = $defaultFundId !== null ? $resolvePreview($defaultFundId, false) : null;

                return array_merge(
                    [
                        'rosca_fund_id' => $defaultFundId,
                        'reset_payouts' => false,
                    ],
                    self::defaultConfirmationFill($preview),
                );
            })
            ->form(self::clearFundPaymentsSchema(
                resolveFundId: static fn (callable $get): ?int => is_numeric($get('rosca_fund_id')) ? (int) $get('rosca_fund_id') : null,
                resolvePreview: $resolvePreview,
                includeFundSelector: true,
            ))
            ->action(function (array $data, Action $action) use ($afterDeleted, &$previewCache): void {
                $previewCache = [];
                $fundId = $data['rosca_fund_id'] ?? null;
                if (! is_numeric($fundId)) {
                    self::notifyDanger(__('funds.rosca_fund_members.validation.fund_required'));
                    $action->halt();
                }

                $result = self::runOrHalt(
                    fn () => RoscaDeletionService::deleteFundPayments(
                        fundId: (int) $fundId,
                        resetPayouts: (bool) ($data['reset_payouts'] ?? false),
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        confirmed: (bool) ($data['confirm_permanent_deletion'] ?? false),
                    ),
                    $action,
                );

                $afterDeleted();

                self::notifySuccess(__('funds.force_deletion.notifications.cleared_fund_payments', [
                    'payments' => $result['counts']['payments_count'],
                ]));
            });
    }

    public static function deleteMemberForceAction(bool $redirectToIndex = false): Action
    {
        return Action::make('forceDeleteMember')
            ->label(__('funds.force_deletion.actions.delete_member'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (): bool => self::canUse())
            ->modalHeading(__('funds.force_deletion.headings.delete_member'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.force_deletion.actions.confirm_submit'))
            ->modalCancelActionLabel(__('funds.force_deletion.actions.cancel'))
            ->modalSubmitAction(fn (Action $action, RoscaFundMember $record): Action => self::toggleSubmitByPreview(
                $action,
                self::safePreview(fn () => RoscaDeletionService::previewMembers([(int) $record->id])),
            ))
            ->fillForm(fn (RoscaFundMember $record): array => self::defaultConfirmationFill(
                self::safePreview(fn () => RoscaDeletionService::previewMembers([(int) $record->id])),
            ))
            ->form(fn (RoscaFundMember $record): array => self::confirmationSchema(
                fn () => self::safePreview(fn () => RoscaDeletionService::previewMembers([(int) $record->id])),
            ))
            ->action(function (RoscaFundMember $record, array $data, Action $action) use ($redirectToIndex) {
                $result = self::runOrHalt(
                    fn () => RoscaDeletionService::deleteMembers(
                        memberIds: [(int) $record->id],
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        confirmed: (bool) ($data['confirm_permanent_deletion'] ?? false),
                    ),
                    $action,
                );

                self::notifySuccess(__('funds.force_deletion.notifications.deleted_members', [
                    'members' => $result['counts']['members_count'],
                    'payments' => $result['counts']['payments_count'],
                ]));

                if ($redirectToIndex) {
                    return redirect()->to(RoscaFundMemberResource::getUrl('index'));
                }
            });
    }

    public static function deleteMembersForceBulkAction(): BulkAction
    {
        return BulkAction::make('forceDeleteMembersBulk')
            ->label(__('funds.force_deletion.actions.delete_members_bulk'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (): bool => self::canUse())
            ->modalHeading(__('funds.force_deletion.headings.delete_members_bulk'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.force_deletion.actions.confirm_submit'))
            ->modalCancelActionLabel(__('funds.force_deletion.actions.cancel'))
            ->deselectRecordsAfterCompletion()
            ->modalSubmitAction(fn (Action $action, Collection $records): Action => self::toggleSubmitByPreview(
                $action,
                $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewMembers($records->pluck('id')->all())),
            ))
            ->fillForm(fn (Collection $records): array => self::defaultConfirmationFill(
                $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewMembers($records->pluck('id')->all())),
            ))
            ->form(fn (Collection $records): array => self::confirmationSchema(
                fn () => $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewMembers($records->pluck('id')->all())),
            ))
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                if ($records->isEmpty()) {
                    return;
                }

                $result = self::runOrHalt(
                    fn () => RoscaDeletionService::deleteMembers(
                        memberIds: $records->pluck('id')->all(),
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        confirmed: (bool) ($data['confirm_permanent_deletion'] ?? false),
                    ),
                    $action,
                );

                self::notifySuccess(__('funds.force_deletion.notifications.deleted_members', [
                    'members' => $result['counts']['members_count'],
                    'payments' => $result['counts']['payments_count'],
                ]));
            });
    }

    public static function deletePaymentForceAction(bool $redirectToIndex = false): Action
    {
        return Action::make('forceDeletePayment')
            ->label(__('funds.force_deletion.actions.delete_payment'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (): bool => self::canUse())
            ->modalHeading(__('funds.force_deletion.headings.delete_payment'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.force_deletion.actions.confirm_submit'))
            ->modalCancelActionLabel(__('funds.force_deletion.actions.cancel'))
            ->modalSubmitAction(fn (Action $action, RoscaFundPayment $record): Action => self::toggleSubmitByPreview(
                $action,
                self::safePreview(fn () => RoscaDeletionService::previewPayments([(int) $record->id])),
            ))
            ->fillForm(fn (RoscaFundPayment $record): array => self::defaultConfirmationFill(
                self::safePreview(fn () => RoscaDeletionService::previewPayments([(int) $record->id])),
            ))
            ->form(fn (RoscaFundPayment $record): array => self::confirmationSchema(
                fn () => self::safePreview(fn () => RoscaDeletionService::previewPayments([(int) $record->id])),
            ))
            ->action(function (RoscaFundPayment $record, array $data, Action $action) use ($redirectToIndex) {
                $result = self::runOrHalt(
                    fn () => RoscaDeletionService::deletePayments(
                        paymentIds: [(int) $record->id],
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        confirmed: (bool) ($data['confirm_permanent_deletion'] ?? false),
                    ),
                    $action,
                );

                self::notifySuccess(__('funds.force_deletion.notifications.deleted_payments', [
                    'payments' => $result['counts']['payments_count'],
                ]));

                if ($redirectToIndex) {
                    return redirect()->to(RoscaFundPaymentResource::getUrl('index'));
                }
            });
    }

    public static function deletePaymentsForceBulkAction(): BulkAction
    {
        return BulkAction::make('forceDeletePaymentsBulk')
            ->label(__('funds.force_deletion.actions.delete_payments_bulk'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (): bool => self::canUse())
            ->modalHeading(__('funds.force_deletion.headings.delete_payments_bulk'))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(__('funds.force_deletion.actions.confirm_submit'))
            ->modalCancelActionLabel(__('funds.force_deletion.actions.cancel'))
            ->deselectRecordsAfterCompletion()
            ->modalSubmitAction(fn (Action $action, Collection $records): Action => self::toggleSubmitByPreview(
                $action,
                $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewPayments($records->pluck('id')->all())),
            ))
            ->fillForm(fn (Collection $records): array => self::defaultConfirmationFill(
                $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewPayments($records->pluck('id')->all())),
            ))
            ->form(fn (Collection $records): array => self::confirmationSchema(
                fn () => $records->isEmpty() ? null : self::safePreview(fn () => RoscaDeletionService::previewPayments($records->pluck('id')->all())),
            ))
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                if ($records->isEmpty()) {
                    return;
                }

                $result = self::runOrHalt(
                    fn () => RoscaDeletionService::deletePayments(
                        paymentIds: $records->pluck('id')->all(),
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                        confirmed: (bool) ($data['confirm_permanent_deletion'] ?? false),
                    ),
                    $action,
                );

                self::notifySuccess(__('funds.force_deletion.notifications.deleted_payments', [
                    'payments' => $result['counts']['payments_count'],
                ]));
            });
    }

    /**
     * @param  callable(int, bool): ?array<string, mixed>  $resolvePreview
     * @return array<int, mixed>
     */
    private static function clearFundPaymentsSchema(
        callable $resolveFundId,
        callable $resolvePreview,
        bool $includeFundSelector,
    ): array {
        $schema = [];

        if ($includeFundSelector) {
            $schema[] = Select::make('rosca_fund_id')
                ->label(__('funds.force_deletion.fields.fund'))
                ->options(fn (): array => FundFilterOptions::roscaFunds())
                ->searchable()
                ->required()
                ->live()
                ->afterStateUpdated(function ($state, callable $set) use ($resolvePreview): void {
                    $set('reset_payouts', false);
                    $set('confirm_permanent_deletion', false);
                    $preview = is_numeric($state) ? $resolvePreview((int) $state, false) : null;
                    $set('fingerprint', (string) ($preview['fingerprint'] ?? ''));
                });
        }

        $schema[] = Checkbox::make('reset_payouts')
            ->label(__('funds.force_deletion.fields.reset_payouts'))
            ->helperText(__('funds.force_deletion.fields.reset_payouts_helper'))
            ->default(false)
            ->live()
            ->visible(function (callable $get) use ($resolveFundId, $resolvePreview): bool {
                $fundId = $resolveFundId($get);
                if ($fundId === null) {
                    return false;
                }

                $preview = $resolvePreview($fundId, false);

                return (int) ($preview['counts']['payments_count'] ?? 0) > 0
                    && (int) ($preview['counts']['fund_payout_members_count'] ?? 0) > 0;
            })
            ->afterStateUpdated(function ($state, callable $get, callable $set) use ($resolveFundId, $resolvePreview): void {
                $set('confirm_permanent_deletion', false);
                $fundId = $resolveFundId($get);
                $preview = $fundId !== null ? $resolvePreview($fundId, (bool) $state) : null;
                $set('fingerprint', (string) ($preview['fingerprint'] ?? ''));
            });

        return array_merge($schema, self::confirmationSchema(
            function (callable $get) use ($resolveFundId, $resolvePreview): ?array {
                $fundId = $resolveFundId($get);
                if ($fundId === null) {
                    return null;
                }

                return $resolvePreview($fundId, (bool) ($get('reset_payouts') ?? false));
            },
        ));
    }

    /**
     * @return array<int, mixed>
     */
    private static function confirmationSchema(callable $resolvePreview): array
    {
        return [
            Hidden::make('fingerprint'),

            Placeholder::make('force_deletion_preview')
                ->hiddenLabel()
                ->content(fn (callable $get) => view('filament.rosca.force-deletion-preview', [
                    'preview' => $resolvePreview($get),
                ])),

            Textarea::make('deletion_reason')
                ->label(__('funds.force_deletion.fields.reason'))
                ->placeholder(__('funds.force_deletion.fields.reason_placeholder'))
                ->required()
                ->rows(3),

            Checkbox::make('confirm_permanent_deletion')
                ->label(__('funds.force_deletion.fields.confirm_checkbox'))
                ->accepted()
                ->required(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $preview
     * @return array<string, mixed>
     */
    private static function defaultConfirmationFill(?array $preview): array
    {
        return [
            'fingerprint' => (string) ($preview['fingerprint'] ?? ''),
            'deletion_reason' => '',
            'confirm_permanent_deletion' => false,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $preview
     */
    private static function toggleSubmitByPreview(Action $action, ?array $preview): Action
    {
        return $action->disabled(! (bool) ($preview['can_execute'] ?? false));
    }

    /**
     * @return array<string, mixed>
     */
    private static function currentMountedActionData(mixed $livewire): array
    {
        $mounted = is_array($livewire->mountedActions ?? null) ? end($livewire->mountedActions) : null;

        return is_array($mounted['data'] ?? null) ? $mounted['data'] : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function safePreview(callable $callback): ?array
    {
        try {
            return $callback();
        } catch (AuthorizationException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function runOrHalt(callable $callback, Action|BulkAction $action): array
    {
        try {
            return $callback();
        } catch (ValidationException|AuthorizationException $e) {
            $message = $e instanceof ValidationException
                ? (collect($e->errors())->flatten()->first() ?? $e->getMessage())
                : $e->getMessage();

            self::notifyDanger($message);
            $action->halt();

            return [];
        }
    }

    private static function notifySuccess(string $title): void
    {
        Notification::make()->title($title)->success()->send();
    }

    private static function notifyDanger(string $title): void
    {
        Notification::make()->title($title)->danger()->send();
    }
}
