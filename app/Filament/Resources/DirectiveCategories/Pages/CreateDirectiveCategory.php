<?php

namespace App\Filament\Resources\DirectiveCategories\Pages;

use App\Filament\Resources\DirectiveCategories\DirectiveCategoryResource;
use Filament\Resources\Pages\CreateRecord;

// Kept for possible reactivation. The standalone route is disabled in DirectiveCategoryResource.
class CreateDirectiveCategory extends CreateRecord
{
    protected static string $resource = DirectiveCategoryResource::class;
}
