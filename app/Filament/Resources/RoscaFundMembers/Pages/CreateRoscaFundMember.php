<?php

namespace App\Filament\Resources\RoscaFundMembers\Pages;

use App\Filament\Components\RoscaPaymentActions;
use App\Filament\Resources\RoscaFundMembers\RoscaFundMemberResource;
use App\Services\Financial\Funds\RoscaFundService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateRoscaFundMember extends CreateRecord
{
    protected static string $resource = RoscaFundMemberResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return RoscaFundService::createMember($data);
        } catch (ValidationException $e) {
            RoscaPaymentActions::rethrowFormValidationException($e, __('funds.rosca_fund_members.notifications.save_failed_title'));
        }
    }

    protected function onValidationError(ValidationException $exception): void
    {
        RoscaPaymentActions::notifyFormValidationError($exception, __('funds.rosca_fund_members.notifications.save_failed_title'));
    }
}
