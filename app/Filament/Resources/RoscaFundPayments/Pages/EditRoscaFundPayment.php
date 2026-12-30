<?php

namespace App\Filament\Resources\RoscaFundPayments\Pages;

use App\Enums\FundPaymentStatus;
use App\Filament\Components\RoscaDeletionActions;
use App\Filament\Components\RoscaPaymentActions;
use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Services\Financial\Funds\RoscaFundService;
use App\Services\Financial\Funds\RoscaPaymentBatchService;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditRoscaFundPayment extends EditRecord
{
    protected static string $resource = RoscaFundPaymentResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['payment_fingerprint'] = RoscaPaymentBatchService::confirmationFingerprint($this->record);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $data['payment_fingerprint'] ??= '';

        try {
            $updated = RoscaFundService::savePayment($data, $record);
        } catch (ValidationException $e) {
            RoscaPaymentActions::rethrowFormValidationException($e);
        }

        $record->setRawAttributes($updated->getAttributes(), true);

        return $record;
    }

    protected function afterSave(): void
    {
        $this->data['payment_fingerprint'] = RoscaPaymentBatchService::confirmationFingerprint($this->record);
        $this->data['payment_date'] = $this->record->payment_date?->toDateString();
        $this->data['payment_status'] = $this->record->payment_status instanceof FundPaymentStatus
            ? $this->record->payment_status->value
            : (string) $this->record->payment_status;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->successRedirectUrl(fn (): string => RoscaFundPaymentResource::getUrl('index'))
                ->action(function (DeleteAction $action): void {
                    try {
                        RoscaFundService::deletePayments([$this->record]);
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                            ->danger()
                            ->send();

                        $action->cancel();
                    }
                }),
            RoscaDeletionActions::deletePaymentForceAction(redirectToIndex: true),
        ];
    }
}
