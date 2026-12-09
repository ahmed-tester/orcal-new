<?php

namespace App\Filament\Resources\InvoiceTypes\Tables;

use App\Enums\GeneralStatus;
use App\Services\Invoices\InvoiceTypeService;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class InvoiceTypesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('invoices.fields.invoice_type'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('code')
                    ->label(__('invoices.fields.code'))
                    ->badge()
                    ->color('gray')
                    ->placeholder('—'),

                TextColumn::make('company.trade_name')
                    ->label(__('invoices.fields.company'))
                    ->placeholder(__('invoices.placeholders.general_to_all'))
                    ->badge()
                    ->color('primary')
                    ->sortable(),

                TextColumn::make('invoices_count')
                    ->counts('invoices')
                    ->visible(fn (): bool => auth()->user()?->isSuperAdmin() ?? false)
                    ->label(__('invoices.fields.invoices_count'))
                    ->badge()
                    ->color('info'),

                TextColumn::make('status')
                    ->label(__('invoices.fields.status'))
                    ->badge(),
            ])
            ->filters([
                SelectFilter::make('company_id')
                    ->label(__('invoices.fields.company'))
                    ->options(fn (): array => InvoiceTypeService::companySelectOptions()),

                SelectFilter::make('status')
                    ->label(__('invoices.fields.status'))
                    ->options(GeneralStatus::class),
            ])
            ->recordActions([
                EditAction::make()->label(__('employees.actions.edit')),
            ]);
    }
}
