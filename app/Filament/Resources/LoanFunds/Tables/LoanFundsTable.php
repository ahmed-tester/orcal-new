<?php

namespace App\Filament\Resources\LoanFunds\Tables;

use App\Filament\Pages\LoanFundStatement;
use App\Models\LoanFundMember;
use App\Services\Financial\Funds\LoanFundStatementService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class LoanFundsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('fund_number')
                    ->label(__('funds.loan_funds.fields.fund_number'))
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('primary'),

                TextColumn::make('fund_name')
                    ->label(__('funds.loan_funds.fields.fund_name'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('target_amount')
                    ->label(__('funds.loan_funds.fields.target_amount'))
                    ->money('SAR')
                    ->sortable(),

                TextColumn::make('max_loan_limit')
                    ->label(__('funds.loan_funds.fields.max_loan_limit'))
                    ->money('SAR')
                    ->sortable(),

                TextColumn::make('members_count')
                    ->label(__('funds.loan_fund_members.plural'))
                    ->counts('members')
                    ->badge()
                    ->color('info'),

                TextColumn::make('status')
                    ->label(__('funds.loan_funds.fields.status'))
                    ->badge(),
            ])
            ->actions([
                ActionGroup::make([
                    Action::make('openStatement')
                        ->label(__('funds.print.open_statement'))
                        ->icon('heroicon-o-chart-bar-square')
                        ->color('info')
                        ->url(fn ($record): string => LoanFundStatement::getUrl(['fund_id' => $record->id]))
                        ->visible(fn (): bool => LoanFundStatementService::canAccessStatement(auth()->user())),
                    Action::make('printMembers')
                        ->label(__('funds.print.print_members'))
                        ->icon('heroicon-o-printer')
                        ->url(fn ($record): string => route('loan-funds.members.pdf', ['fund' => $record->id]))
                        ->openUrlInNewTab()
                        ->visible(fn (): bool => LoanFundStatementService::canAccessStatement(auth()->user()) || (bool) auth()->user()?->can('viewAny', LoanFundMember::class)),
                    Action::make('printVouchers')
                        ->label(__('funds.print.print_vouchers'))
                        ->icon('heroicon-o-document-arrow-down')
                        ->url(fn ($record): string => route('loan-funds.vouchers.pdf', ['fund' => $record->id, 'type' => 'all']))
                        ->openUrlInNewTab()
                        ->visible(fn (): bool => LoanFundStatementService::canAccessStatement(auth()->user())),
                    EditAction::make(),
                    DeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
