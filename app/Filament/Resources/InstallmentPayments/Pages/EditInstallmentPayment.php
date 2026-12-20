<?php

namespace App\Filament\Resources\InstallmentPayments\Pages;

use App\Filament\Resources\InstallmentPayments\InstallmentPaymentResource;
use App\Services\Installments\InstallmentApprovalService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditInstallmentPayment extends EditRecord
{
    protected static string $resource = InstallmentPaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print_voucher')
                ->label(__('finance.installment_payments.actions.print_voucher'))
                ->icon('heroicon-o-printer')
                ->color('warning')
                ->url(fn () => route('system.print', ['type' => 'installment-payment', 'id' => $this->record->id]))
                ->openUrlInNewTab(),
            DeleteAction::make()
                ->visible(fn (): bool => $this->record->financial_approval_request_id === null
                    && $this->record->financial_receipt_id === null
                    && $this->record->treasury_transaction_id === null),
        ];
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            $this->getCancelFormAction(),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $user = auth()->user();
        if (! $user) {
            abort(403);
        }

        try {
            return InstallmentApprovalService::updatePaymentDescription(
                payment: $record,
                newDescription: $data['description'] ?? null,
                actor: $user,
            );
        } catch (\Throwable $e) {
            Notification::make()
                ->title(__('financial.approval.notifications.action_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            throw $e;
        }
    }
}
