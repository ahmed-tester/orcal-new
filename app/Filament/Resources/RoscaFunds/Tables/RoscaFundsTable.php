<?php

namespace App\Filament\Resources\RoscaFunds\Tables;

use App\Enums\RoscaInstallmentType;
use App\Filament\Pages\RoscaFundStatement;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Services\Financial\Funds\RoscaFundService;
use App\Services\Financial\Funds\RoscaFundStatementService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class RoscaFundsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('fund_number')
                    ->label(__('funds.rosca_funds.fields.fund_number'))
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('primary'),

                TextColumn::make('fund_name')
                    ->label(__('funds.rosca_funds.fields.fund_name'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('members_count')
                    ->label(__('funds.rosca_funds.fields.members_count'))
                    ->sortable(),

                TextColumn::make('installment_type')
                    ->label(__('funds.rosca_funds.fields.installment_type'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => match ($state) {
                        RoscaInstallmentType::FIXED, 'fixed' => __('funds.enums.installment_type.fixed'),
                        RoscaInstallmentType::VARIABLE, 'variable' => __('funds.enums.installment_type.variable'),
                        default => __('funds.enums.installment_type.untyped'),
                    })
                    ->color(fn ($state): string => match ($state) {
                        RoscaInstallmentType::FIXED, 'fixed' => 'info',
                        RoscaInstallmentType::VARIABLE, 'variable' => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('monthly_installment')
                    ->label(__('funds.rosca_funds.fields.monthly_installment'))
                    ->formatStateUsing(fn ($state, $record): string => $record->isVariable()
                        ? __('funds.enums.installment_type.variable')
                        : number_format((float) $state, 2).' '.__('funds.print.sar'))
                    ->sortable(),

                TextColumn::make('total_pool_amount')
                    ->label(__('funds.rosca_funds.fields.total_pool_amount'))
                    ->money('SAR')
                    ->sortable(),

                TextColumn::make('allocation_method')
                    ->label(__('funds.rosca_funds.fields.allocation_method'))
                    ->badge(),

                TextColumn::make('start_date')
                    ->label(__('funds.rosca_funds.fields.start_date'))
                    ->date('Y-m-d')
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('funds.rosca_funds.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'active' => __('funds.enums.general_status.active'),
                        'completed' => __('funds.enums.general_status.completed'),
                        'closed' => __('funds.enums.general_status.closed'),
                        default => $state,
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        'active' => 'success',
                        'completed' => 'info',
                        'closed' => 'gray',
                        default => 'warning',
                    }),
            ])
            ->actions([
                ActionGroup::make([
                    Action::make('openStatement')
                        ->label(__('funds.print.open_statement'))
                        ->icon('heroicon-o-chart-bar-square')
                        ->color('info')
                        ->url(fn ($record): string => RoscaFundStatement::getUrl(['fund_id' => $record->id]))
                        ->visible(fn (): bool => RoscaFundStatementService::canAccessStatement(auth()->user())),
                    Action::make('printMembers')
                        ->label(__('funds.print.print_members'))
                        ->icon('heroicon-o-printer')
                        ->url(fn ($record): string => route('rosca-funds.members.pdf', ['fund' => $record->id]))
                        ->openUrlInNewTab()
                        ->visible(fn (): bool => RoscaFundStatementService::canAccessStatement(auth()->user()) || (bool) auth()->user()?->can('viewAny', RoscaFundMember::class)),
                    Action::make('printVouchers')
                        ->label(__('funds.print.print_vouchers'))
                        ->icon('heroicon-o-document-arrow-down')
                        ->url(fn ($record): string => route('rosca-funds.vouchers.pdf', ['fund' => $record->id]))
                        ->openUrlInNewTab()
                        ->visible(fn (): bool => RoscaFundStatementService::canAccessStatement(auth()->user()) || (bool) auth()->user()?->can('viewAny', RoscaFundPayment::class)),
                    EditAction::make(),
                    DeleteAction::make()
                        ->action(function ($record): void {
                            try {
                                RoscaFundService::deleteFunds([$record]);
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
                                RoscaFundService::deleteFunds($records);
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
