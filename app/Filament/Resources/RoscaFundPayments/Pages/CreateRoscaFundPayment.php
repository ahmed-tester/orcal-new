<?php

namespace App\Filament\Resources\RoscaFundPayments\Pages;

use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Services\Financial\Funds\RoscaFundService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateRoscaFundPayment extends CreateRecord
{
    protected static string $resource = RoscaFundPaymentResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return RoscaFundService::savePayment($data);
    }
}
