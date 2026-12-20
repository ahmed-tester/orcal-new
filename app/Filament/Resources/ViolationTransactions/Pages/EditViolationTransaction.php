<?php

namespace App\Filament\Resources\ViolationTransactions\Pages;

use App\Filament\Resources\ViolationTransactions\ViolationTransactionResource;
use App\Models\ViolationTransaction;
use App\Services\Violations\ViolationApprovalService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditViolationTransaction extends EditRecord
{
    protected static string $resource = ViolationTransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Delete action omitted to protect transaction audit trail
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['link_type'] = $this->record->link_type;

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var ViolationTransaction $record */
        $user = auth()->user();
        if (! $user) {
            abort(403);
        }

        return ViolationApprovalService::updateDescription(
            transaction: $record,
            newDescription: $data['description'] ?? null,
            actor: $user,
        );
    }
}
