<?php

namespace App\Filament\Resources\ContractCategories\Pages;

use App\Filament\Resources\ContractCategories\ContractCategoryResource;
use Filament\Resources\Pages\ListRecords;

class ListContractCategories extends ListRecords
{
    protected static string $resource = ContractCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Re-enable with the standalone create route if that flow is restored.
            // \Filament\Actions\CreateAction::make()->label(__('contract_categories.actions.create')),
        ];
    }
}
