<?php

namespace App\Filament\Resources\ContractCategories;

use App\Filament\Resources\ContractCategories\Pages\ListContractCategories;
use App\Filament\Resources\ContractCategories\Schemas\ContractCategoryForm;
use App\Filament\Traits\HasCompanyScope;
use App\Models\ContractCategory;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ContractCategoryResource extends Resource
{
    use HasCompanyScope;

    protected static ?string $model = ContractCategory::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    public static function getModelLabel(): string
    {
        return __('contract_categories.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('contract_categories.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('navigation.contract_categories');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.contracts_group');
    }

    public static function form(Schema $schema): Schema
    {
        return ContractCategoryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('contract_categories.fields.name'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                IconColumn::make('is_active')
                    ->label(__('contract_categories.fields.is_active'))
                    ->boolean(),

                TextColumn::make('sort_order')
                    ->label(__('contract_categories.fields.sort_order'))
                    ->sortable(),
            ])
            ->recordActions([
                // Restore only if the standalone edit route is re-enabled.
                // \Filament\Actions\EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (ContractCategory $record): bool => ! $record->isProtectedQuotation() && $record->offers()->doesntExist()),
            ])
            ->defaultSort('sort_order', 'asc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContractCategories::route('/'),
            // Creation and editing run from the offer form with both permissions checked.
            // 'create' => Pages\CreateContractCategory::route('/create'),
            // 'edit' => Pages\EditContractCategory::route('/{record}/edit'),
        ];
    }
}
