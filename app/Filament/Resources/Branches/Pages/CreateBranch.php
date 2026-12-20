<?php

namespace App\Filament\Resources\Branches\Pages;

use App\Filament\Resources\Branches\BranchResource;
use App\Services\CompanyAuthorizationService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Auth\Access\AuthorizationException;

class CreateBranch extends CreateRecord
{
    protected static string $resource = BranchResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user() ?? throw new AuthorizationException;
        $companyId = is_numeric($data['company_id'] ?? null) ? (int) $data['company_id'] : null;

        app(CompanyAuthorizationService::class)->authorize(
            $user,
            'create_branch',
            $companyId,
            delegatedByPolicy: true,
        );

        return $data;
    }
}
