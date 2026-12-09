<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Resources\Companies\CompanyResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

class CreateCompany extends CreateRecord
{
    protected static string $resource = CompanyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('viewCompanies')
                ->label(__('navigation.companies'))
                ->url(fn (): string => CompanyResource::getUrl('index'))
                ->visible(fn (): bool => CompanyResource::canViewAny()),
        ];
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return array_map(fn ($value) => $value === '' ? null : $value, $data);
    }
}
