<?php

namespace App\Filament\Resources\InstallmentTypes\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\InstallmentTypes\InstallmentTypeResource;
use Filament\Resources\Pages\ListRecords;

class ListInstallmentTypes extends ListRecords
{
    protected static string $resource = InstallmentTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::installments('types'),
            // Re-enable with the standalone create route if that flow is restored.
            // \Filament\Actions\CreateAction::make(),
        ];
    }
}
