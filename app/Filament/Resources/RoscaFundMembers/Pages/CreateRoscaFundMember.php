<?php

namespace App\Filament\Resources\RoscaFundMembers\Pages;

use App\Filament\Resources\RoscaFundMembers\RoscaFundMemberResource;
use App\Services\Financial\Funds\RoscaFundService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateRoscaFundMember extends CreateRecord
{
    protected static string $resource = RoscaFundMemberResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return RoscaFundService::createMember($data);
    }
}
