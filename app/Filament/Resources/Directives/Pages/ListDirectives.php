<?php

namespace App\Filament\Resources\Directives\Pages;

use App\Filament\Resources\Directives\DirectiveResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDirectives extends ListRecords
{
    protected static string $resource = DirectiveResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            // Category management currently opens from the category field in the directive form.
            // \Filament\Actions\Action::make('manageDirectiveCategories')
            //     ->label(__('directives.actions.manage_categories'))
            //     ->icon('heroicon-o-tag')
            //     ->color('gray')
            //     ->url(fn (): string => \App\Filament\Resources\DirectiveCategories\DirectiveCategoryResource::getUrl('index'))
            //     ->visible(fn (): bool => \App\Filament\Resources\DirectiveCategories\DirectiveCategoryResource::canAccess()),
        ];
    }
}
