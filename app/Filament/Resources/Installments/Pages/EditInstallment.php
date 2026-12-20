<?php

namespace App\Filament\Resources\Installments\Pages;

use App\Filament\Resources\Installments\InstallmentResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditInstallment extends EditRecord
{
    protected static string $resource = InstallmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (): bool => $this->record->financial_approval_request_id === null
                    && $this->record->treasury_transaction_id === null
                    && ! $this->record->payments()->exists()
                    && ! $this->record->approvalRequests()->exists()),
        ];
    }
}
