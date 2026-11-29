<?php

namespace App\Filament\Resources\Invoices\Tables;

use App\Filament\Components\InvoiceFinancialActions;
use App\Models\Invoice;
use App\Services\Financial\InvoiceFinancialService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class InvoicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('invoice_number')
                    ->label(__('invoices.fields.invoice_number'))
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->badge()
                    ->color('primary')
                    ->icon('heroicon-m-document-text')
                    ->url(fn (Invoice $record) => route('invoices.print', $record))
                    ->openUrlInNewTab()
                    ->tooltip(__('invoices.actions.print_tooltip')),

                TextColumn::make('company.trade_name')
                    ->label(__('invoices.fields.company'))
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('customer.name')
                    ->label(__('invoices.fields.customer'))
                    ->placeholder(fn ($record) => $record->employee ? __('invoices.placeholders.employee_prefix', ['name' => $record->employee->user->name ?? '#'.$record->employee->id]) : '—')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('invoiceType.name')
                    ->label(__('invoices.fields.invoice_type'))
                    ->badge()
                    ->color('info')
                    ->placeholder(__('invoices.placeholders.general_services')),

                TextColumn::make('issue_date')
                    ->label(__('invoices.fields.issue_date'))
                    ->date('Y-m-d')
                    ->sortable(),

                TextColumn::make('total_amount')
                    ->label(__('invoices.fields.total_amount'))
                    ->money('SAR')
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('paid_amount')
                    ->label(__('invoices.fields.paid_amount'))
                    ->money('SAR')
                    ->sortable()
                    ->color('success'),

                TextColumn::make('remaining_amount')
                    ->label(__('invoices.fields.remaining_amount'))
                    ->money('SAR')
                    ->sortable()
                    ->color(fn ($state) => (float) $state > 0 ? 'danger' : 'gray'),

                TextColumn::make('payment_status')
                    ->label(__('invoices.fields.payment_status'))
                    ->badge(),

                IconColumn::make('is_paid_by_applicant')
                    ->label(__('invoices.fields.is_paid_by_applicant'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                // Handled by top Filter Bar
            ])
            ->recordActions([
                ActionGroup::make([
                    InvoiceFinancialActions::recordReceipt(),
                    InvoiceFinancialActions::confirmReceipt(),
                    InvoiceFinancialActions::requestHandover(),
                    InvoiceFinancialActions::handoverQr(),
                    InvoiceFinancialActions::reverseReceipt(),
                    InvoiceFinancialActions::financialSummary(),
                ]),
                Action::make('print')
                    ->label(__('invoices.actions.print'))
                    ->icon('heroicon-o-printer')
                    ->color('info')
                    ->url(fn (Invoice $record) => route('invoices.print', $record))
                    ->openUrlInNewTab(),
                EditAction::make()->label(__('employees.actions.edit')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label(__('employees.actions.delete_selected'))
                        ->before(function ($records): void {
                            foreach ($records as $record) {
                                InvoiceFinancialService::assertDeletable($record);
                            }
                        }),
                ]),
            ]);
    }
}
