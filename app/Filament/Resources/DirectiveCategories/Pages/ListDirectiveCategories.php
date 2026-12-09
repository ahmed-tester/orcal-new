<?php

namespace App\Filament\Resources\DirectiveCategories\Pages;

use App\Filament\Resources\DirectiveCategories\DirectiveCategoryResource;
use Filament\Resources\Pages\ListRecords;

class ListDirectiveCategories extends ListRecords
{
    protected static string $resource = DirectiveCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Re-enable with the standalone create route if that flow is restored.
            // \Filament\Actions\CreateAction::make(),
        ];
    }
}
