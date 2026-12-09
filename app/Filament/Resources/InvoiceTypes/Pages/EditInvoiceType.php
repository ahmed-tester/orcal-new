<?php

namespace App\Filament\Resources\InvoiceTypes\Pages;

use App\Filament\Resources\InvoiceTypes\InvoiceTypeResource;
use App\Services\Invoices\InvoiceTypeService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditInvoiceType extends EditRecord
{
    protected static string $resource = InvoiceTypeResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return InvoiceTypeService::updateFromCatalog($record, $data);
    }
}
