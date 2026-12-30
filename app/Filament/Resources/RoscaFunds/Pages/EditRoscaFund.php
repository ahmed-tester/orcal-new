<?php

namespace App\Filament\Resources\RoscaFunds\Pages;

use App\Enums\RoscaInstallmentType;
use App\Filament\Components\RoscaDeletionActions;
use App\Filament\Resources\RoscaFunds\RoscaFundResource;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class EditRoscaFund extends EditRecord
{
    protected static string $resource = RoscaFundResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('changeInstallmentType')
                ->label(__('funds.rosca_funds.actions.change_installment_type'))
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('warning')
                ->modalHeading(__('funds.rosca_funds.actions.change_installment_type_heading'))
                ->modalWidth(Width::FourExtraLarge)
                ->modalSubmitActionLabel(__('funds.rosca_funds.actions.confirm_apply'))
                ->visible(fn (): bool => RoscaFundService::canManageFundAndMembers(auth()->user(), $this->record))
                ->fillForm(fn (): array => [
                    'target_type' => $this->record->installment_type?->value ?? RoscaInstallmentType::FIXED->value,
                    'target_monthly_installment' => (float) $this->record->monthly_installment > 0
                        ? (float) $this->record->monthly_installment
                        : null,
                    'fingerprint' => RoscaFundCalculator::conversionPreview(
                        $this->record,
                        $this->record->installment_type ?? RoscaInstallmentType::FIXED,
                        (float) $this->record->monthly_installment,
                    )['fingerprint'],
                ])
                ->form([
                    Select::make('target_type')
                        ->label(__('funds.rosca_funds.fields.installment_type'))
                        ->options([
                            RoscaInstallmentType::FIXED->value => __('funds.enums.installment_type.fixed'),
                            RoscaInstallmentType::VARIABLE->value => __('funds.enums.installment_type.variable'),
                        ])
                        ->required()
                        ->live(),

                    TextInput::make('target_monthly_installment')
                        ->label(__('funds.rosca_funds.fields.monthly_installment'))
                        ->numeric()
                        ->prefix('SAR')
                        ->minValue(0.01)
                        ->required(fn (callable $get): bool => $get('target_type') === RoscaInstallmentType::FIXED->value)
                        ->visible(fn (callable $get): bool => $get('target_type') === RoscaInstallmentType::FIXED->value)
                        ->live(onBlur: true),

                    Hidden::make('fingerprint'),

                    Placeholder::make('conversion_preview')
                        ->hiddenLabel()
                        ->content(function (callable $get) {
                            $type = RoscaInstallmentType::tryFrom((string) $get('target_type')) ?? RoscaInstallmentType::FIXED;
                            $amount = $type === RoscaInstallmentType::FIXED ? (float) ($get('target_monthly_installment') ?? 0) : null;
                            $preview = RoscaFundCalculator::conversionPreview($this->record, $type, $amount);

                            return view('filament.rosca.conversion-preview', ['preview' => $preview]);
                        }),
                ])
                ->action(function (array $data): void {
                    $type = RoscaInstallmentType::from((string) $data['target_type']);
                    $amount = $type === RoscaInstallmentType::FIXED ? (float) ($data['target_monthly_installment'] ?? 0) : null;

                    try {
                        RoscaFundService::applyFundTypeOrInstallmentChange(
                            fund: $this->record,
                            targetType: $type,
                            targetMonthlyInstallment: $amount,
                            expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                            actor: auth()->user(),
                        );

                        $this->record->refresh();
                        $this->fillForm();

                        Notification::make()
                            ->title(__('funds.rosca_funds.notifications.type_updated'))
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
                    }
                }),

            Action::make('settleLegacyPayouts')
                ->label(__('funds.rosca_funds.actions.settle_legacy_payouts'))
                ->icon('heroicon-o-check-badge')
                ->color('info')
                ->modalHeading(__('funds.rosca_funds.actions.settle_legacy_payouts_heading'))
                ->modalWidth(Width::FourExtraLarge)
                ->modalSubmitActionLabel(__('funds.rosca_funds.actions.confirm_settlement'))
                ->visible(fn (): bool => RoscaFundService::canManageFundAndMembers(auth()->user(), $this->record)
                    && RoscaFundCalculator::fundSnapshot($this->record->id)['unsettled_legacy_payouts_count'] > 0)
                ->fillForm(fn (): array => [
                    'fingerprint' => RoscaFundCalculator::legacyPayoutPreview($this->record)['fingerprint'],
                    'confirmed' => false,
                ])
                ->form([
                    Hidden::make('fingerprint'),

                    Placeholder::make('legacy_preview')
                        ->hiddenLabel()
                        ->content(fn () => view('filament.rosca.legacy-payout-preview', [
                            'preview' => RoscaFundCalculator::legacyPayoutPreview($this->record),
                        ])),

                    TextInput::make('reason')
                        ->label(__('funds.rosca_funds.settlement.reason'))
                        ->maxLength(255),

                    Checkbox::make('confirmed')
                        ->label(__('funds.rosca_funds.settlement.confirm_checkbox'))
                        ->accepted()
                        ->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = RoscaFundService::confirmLegacyPayoutSettlement(
                            fund: $this->record,
                            expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                            reason: $data['reason'] ?? null,
                            actor: auth()->user(),
                        );

                        $this->record->refresh();

                        Notification::make()
                            ->title(__('funds.rosca_funds.notifications.legacy_settled', [
                                'settled' => $result['settled_count'],
                                'remaining' => $result['remaining_unsettled_count'],
                                'amount' => number_format((float) $result['total_settled_amount'], 2),
                                'balance' => number_format((float) $result['available_balance'], 2),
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
                    }
                }),

            DeleteAction::make()
                ->successRedirectUrl(fn (): string => RoscaFundResource::getUrl('index'))
                ->action(function (DeleteAction $action): void {
                    try {
                        RoscaFundService::deleteFunds([$this->record]);
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                            ->danger()
                            ->send();

                        $action->cancel();
                    }
                }),
            RoscaDeletionActions::clearFundPaymentsAction(fn () => $this->record->refresh()),
            RoscaDeletionActions::deleteFundForceAction(redirectToIndex: true),
        ];
    }
}
