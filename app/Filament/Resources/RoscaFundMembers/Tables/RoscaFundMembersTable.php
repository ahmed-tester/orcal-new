<?php

namespace App\Filament\Resources\RoscaFundMembers\Tables;

use App\Services\Financial\Funds\RoscaFundService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class RoscaFundMembersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('turn_order')
                    ->label(__('funds.rosca_fund_members.fields.turn_order'))
                    ->sortable()
                    ->badge()
                    ->color('primary'),

                TextColumn::make('full_name')
                    ->label(__('funds.rosca_fund_members.fields.full_name'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->description(fn ($record) => $record->national_id ? "🆔 {$record->national_id}" : null),

                TextColumn::make('phone')
                    ->label(__('funds.rosca_fund_members.fields.phone'))
                    ->searchable(),

                TextColumn::make('roscaFund.fund_name')
                    ->label(__('funds.rosca_fund_members.fields.fund'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('monthly_installment')
                    ->label(__('funds.rosca_fund_members.fields.monthly_installment'))
                    ->money('SAR')
                    ->sortable(),

                TextColumn::make('total_final_amount')
                    ->label(__('funds.rosca_fund_members.fields.total_final_amount'))
                    ->money('SAR')
                    ->sortable(),

                TextColumn::make('paid_amount')
                    ->label(__('funds.rosca_fund_members.fields.paid_amount'))
                    ->money('SAR')
                    ->sortable(),

                IconColumn::make('has_received_payout')
                    ->label(__('funds.rosca_fund_members.fields.has_received_payout'))
                    ->boolean(),

                TextColumn::make('payout_amount')
                    ->label(__('funds.rosca_fund_members.fields.payout_amount'))
                    ->formatStateUsing(function ($state, $record): string {
                        if (! $record->has_received_payout) {
                            return '—';
                        }

                        return $state !== null
                            ? number_format((float) $state, 2).' '.__('funds.print.sar')
                            : __('funds.rosca_statement.labels.unsettled_legacy');
                    })
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('funds.rosca_fund_members.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'active' => __('funds.enums.general_status.active'),
                        'completed' => __('funds.enums.general_status.completed'),
                        'dropped' => __('funds.enums.general_status.dropped'),
                        default => $state,
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        'active' => 'success',
                        'completed' => 'info',
                        'dropped' => 'danger',
                        default => 'gray',
                    }),
            ])
            ->actions([
                ActionGroup::make([
                    Action::make('printMemberPdf')
                        ->label(__('funds.print.print_pdf'))
                        ->icon('heroicon-o-printer')
                        ->url(fn ($record): string => route('rosca-funds.members.pdf', ['fund' => $record->rosca_fund_id, 'member_id' => $record->id]))
                        ->openUrlInNewTab(),
                    Action::make('downloadMemberPdf')
                        ->label(__('funds.print.download_pdf'))
                        ->icon('heroicon-o-arrow-down-tray')
                        ->url(fn ($record): string => route('rosca-funds.members.pdf', ['fund' => $record->rosca_fund_id, 'member_id' => $record->id, 'download' => 1])),
                    EditAction::make(),
                    DeleteAction::make()
                        ->action(function ($record): void {
                            try {
                                RoscaFundService::deleteMembers([$record]);
                                Notification::make()
                                    ->title(__('filament-actions::delete.single.notifications.deleted.title'))
                                    ->success()
                                    ->send();
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->title(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        }),
                ]),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->action(function (Collection $records): void {
                            try {
                                RoscaFundService::deleteMembers($records);
                                Notification::make()
                                    ->title(__('filament-actions::delete.multiple.notifications.deleted.title'))
                                    ->success()
                                    ->send();
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->title(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        }),
                ]),
            ]);
    }
}
