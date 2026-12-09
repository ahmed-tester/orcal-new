<?php

namespace App\Filament\Resources\InvoiceTypes\Pages;

use App\Filament\Resources\InvoiceTypes\InvoiceTypeResource;
use App\Services\Invoices\InvoiceTypeService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateInvoiceType extends CreateRecord
{
    protected static string $resource = InvoiceTypeResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return InvoiceTypeService::createFromCatalog($data);
    }
}
