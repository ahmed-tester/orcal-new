<?php

namespace App\Filament\Resources\RoscaFundPayments\Pages;

use App\Filament\Components\RoscaPaymentActions;
use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Services\Financial\Funds\RoscaFundService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateRoscaFundPayment extends CreateRecord
{
    protected static string $resource = RoscaFundPaymentResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return RoscaFundService::savePayment($data);
        } catch (ValidationException $e) {
            RoscaPaymentActions::rethrowFormValidationException($e);
        }
    }
}
