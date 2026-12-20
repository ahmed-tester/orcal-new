<?php

namespace App\Filament\Resources\Branches\Pages;

use App\Filament\Resources\Branches\BranchResource;
use App\Services\CompanyAuthorizationService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;

class EditBranch extends EditRecord
{
    protected static string $resource = BranchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = auth()->user() ?? throw new AuthorizationException;
        $auth = app(CompanyAuthorizationService::class);
        $auth->authorize($user, 'update_branch', $this->record, delegatedByPolicy: true);

        $currentCompanyId = (int) ($this->record->fresh()?->company_id ?? $this->record->company_id);
        $targetCompanyId = is_numeric($data['company_id'] ?? null)
            ? (int) $data['company_id']
            : $currentCompanyId;

        if ($targetCompanyId !== $currentCompanyId) {
            $auth->authorize($user, 'update_branch', $targetCompanyId, delegatedByPolicy: true);
        }

        return $data;
    }
}
