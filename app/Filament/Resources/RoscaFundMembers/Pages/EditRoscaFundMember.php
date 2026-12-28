<?php

namespace App\Filament\Resources\RoscaFundMembers\Pages;

use App\Filament\Components\RoscaPaymentActions;
use App\Filament\Resources\RoscaFundMembers\RoscaFundMemberResource;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditRoscaFundMember extends EditRecord
{
    protected static string $resource = RoscaFundMemberResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $updated = RoscaFundService::updateMember($record, $data);
        } catch (ValidationException $e) {
            RoscaPaymentActions::rethrowFormValidationException($e, __('funds.rosca_fund_members.notifications.save_failed_title'));
        }

        $record->setRawAttributes($updated->getAttributes(), true);

        return $record;
    }

    protected function onValidationError(ValidationException $exception): void
    {
        RoscaPaymentActions::notifyFormValidationError($exception, __('funds.rosca_fund_members.notifications.save_failed_title'));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('confirmPayout')
                ->label(__('funds.rosca_fund_members.actions.confirm_payout'))
                ->icon('heroicon-o-banknotes')
                ->color('success')
                ->modalHeading(__('funds.rosca_fund_members.actions.confirm_payout_heading'))
                ->modalWidth(Width::TwoExtraLarge)
                ->modalSubmitActionLabel(__('funds.rosca_fund_members.actions.confirm_payout_submit'))
                ->visible(fn (): bool => ! $this->record->has_received_payout
                    && $this->record->status === 'active'
                    && $this->record->roscaFund?->status === 'active'
                    && ! $this->record->roscaFund?->isLegacyUntyped()
                    && (bool) auth()->user()?->can('update', $this->record))
                ->fillForm(fn (): array => [
                    'payout_date' => now()->toDateString(),
                    'fingerprint' => RoscaFundCalculator::payoutPreview($this->record)['fingerprint'],
                ])
                ->form([
                    Hidden::make('fingerprint'),

                    Placeholder::make('payout_preview')
                        ->hiddenLabel()
                        ->content(fn () => view('filament.rosca.payout-preview', [
                            'preview' => RoscaFundCalculator::payoutPreview($this->record),
                        ])),

                    DatePicker::make('payout_date')
                        ->label(__('funds.rosca_fund_members.fields.payout_date'))
                        ->default(now())
                        ->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        $updated = RoscaFundService::confirmMemberPayout(
                            member: $this->record,
                            payoutDate: $data['payout_date'] ?? null,
                            expectedFingerprint: (string) ($data['fingerprint'] ?? ''),
                            actor: auth()->user(),
                        );

                        $this->record = $updated;
                        $this->fillForm();

                        Notification::make()
                            ->title(__('funds.rosca_fund_members.notifications.payout_confirmed', [
                                'amount' => number_format((float) $updated->payout_amount, 2),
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
                ->action(function (): void {
                    try {
                        RoscaFundService::deleteMembers([$this->record]);

                        Notification::make()
                            ->title(__('filament-actions::delete.single.notifications.deleted.title'))
                            ->success()
                            ->send();

                        $this->redirect(RoscaFundMemberResource::getUrl('index'));
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}
