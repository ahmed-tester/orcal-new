<?php

namespace App\Filament\Resources\InvoiceTypes\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\InvoiceTypes\InvoiceTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListInvoiceTypes extends ListRecords
{
    protected static string $resource = InvoiceTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::invoices('types'),
            CreateAction::make(),
        ];
    }
}
