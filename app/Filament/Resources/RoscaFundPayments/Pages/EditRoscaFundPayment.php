<?php

namespace App\Filament\Resources\RoscaFundPayments\Pages;

use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Services\Financial\Funds\RoscaFundService;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditRoscaFundPayment extends EditRecord
{
    protected static string $resource = RoscaFundPaymentResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return RoscaFundService::savePayment($data, $record);
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->action(function (): void {
                    try {
                        RoscaFundService::deletePayments([$this->record]);

                        Notification::make()
                            ->title(__('filament-actions::delete.single.notifications.deleted.title'))
                            ->success()
                            ->send();

                        $this->redirect(RoscaFundPaymentResource::getUrl('index'));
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
