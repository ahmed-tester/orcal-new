<?php

namespace App\Filament\Resources\Installments\Tables;

use App\Filament\Components\OrgSelect;
use App\Filament\Resources\Installments\InstallmentResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class InstallmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->heading(fn () => __('finance.installments.table_heading', [
                'count' => InstallmentResource::getEloquentQuery()->count(),
            ]))
            ->columns([
                TextColumn::make('installment_number')
                    ->label(__('finance.installments.fields.installment_number'))
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('primary'),

                TextColumn::make('transaction_type')
                    ->label(__('finance.installments.fields.transaction_type'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state === 'advance' ? __('finance.installments.badges.advance') : __('finance.installments.badges.installment'))
                    ->color(fn ($state) => $state === 'advance' ? 'success' : 'info')
                    ->sortable(),

                TextColumn::make('beneficiary_type')
                    ->label(__('finance.installments.fields.beneficiary_type'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state === 'external' ? __('finance.installments.badges.external') : __('finance.installments.badges.internal'))
                    ->color(fn ($state) => $state === 'external' ? 'warning' : 'gray')
                    ->sortable(),

                TextColumn::make('installment_date')
                    ->label(__('finance.installments.fields.installment_date'))
                    ->date('Y-m-d')
                    ->sortable(),

                TextColumn::make('beneficiary_name')
                    ->label(__('finance.installments.fields.beneficiary'))
                    ->searchable(query: function ($query, string $search) {
                        $query->where('external_name', 'like', "%{$search}%")
                            ->orWhere('external_national_id', 'like', "%{$search}%")
                            ->orWhere('external_phone', 'like', "%{$search}%")
                            ->orWhereHas('employee.user', fn ($q) => $q->where('name', 'like', "%{$search}%"));
                    })
                    ->weight('bold')
                    ->description(function ($record) {
                        if ($record->beneficiary_type === 'external') {
                            $idText = $record->external_national_id ? "{$record->external_national_id}" : '';
                            $phoneText = $record->external_phone ? "{$record->external_phone}" : '';

                            return trim("{$idText} | {$phoneText}", ' |');
                        }

                        return $record->employee?->employee_number ? $record->employee->employee_number : null;
                    }),

                OrgSelect::tableColumnCompany('company.trade_name', __('finance.installments.fields.company')),

                TextColumn::make('installmentType.name')
                    ->label(__('finance.installments.fields.installment_type'))
                    ->placeholder(__('finance.payment_collection_items.categories.other'))
                    ->searchable(),

                TextColumn::make('guarantor.name')
                    ->label(__('finance.installments.fields.guarantor'))
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('total_amount')
                    ->label(__('finance.installments.fields.total_amount'))
                    ->money('SAR')
                    ->sortable(),

                TextColumn::make('paid_amount')
                    ->label(__('finance.installments.fields.paid_amount'))
                    ->money('SAR')
                    ->sortable()
                    ->color('success'),

                TextColumn::make('remaining_amount')
                    ->label(__('finance.installments.fields.remaining_amount'))
                    ->money('SAR')
                    ->sortable()
                    ->weight('bold')
                    ->color('warning'),

                TextColumn::make('monthly_amount')
                    ->label(__('finance.installments.fields.monthly_amount'))
                    ->money('SAR')
                    ->toggleable(),

                TextColumn::make('status')
                    ->label(__('finance.installments.fields.status'))
                    ->badge(),
            ])
            ->filters([
                // Handled by top Filter Bar
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    DeleteAction::make()
                        ->visible(fn ($record): bool => $record->financial_approval_request_id === null
                            && $record->treasury_transaction_id === null
                            && ! $record->payments()->exists()
                            && ! $record->approvalRequests()->exists()),
                ])
                    ->icon('heroicon-m-ellipsis-vertical'),
            ])
            ->bulkActions([])
            ->defaultSort('id', 'desc');
    }
}
