<?php

namespace App\Filament\Resources\RoscaFundPayments\Tables;

use App\Enums\FundPaymentStatus;
use App\Filament\Components\RoscaBulkPaymentAction;
use App\Filament\Components\RoscaDeletionActions;
use App\Filament\Components\RoscaPaymentActions;
use App\Models\RoscaFundPayment;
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
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class RoscaFundPaymentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('member.full_name')
                    ->label(__('funds.rosca_fund_payments.fields.member'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('roscaFund.fund_name')
                    ->label(__('funds.rosca_fund_payments.fields.fund'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('period_month')
                    ->label(__('funds.rosca_fund_payments.fields.period_month'))
                    ->date('Y-m-d')
                    ->sortable(),

                TextColumn::make('installment_order')
                    ->label(__('funds.rosca_fund_payments.fields.installment_order'))
                    ->sortable(),

                TextColumn::make('scheduled_amount')
                    ->label(__('funds.rosca_fund_payments.fields.scheduled_amount'))
                    ->money('SAR')
                    ->sortable(),

                TextColumn::make('paid_amount')
                    ->label(__('funds.rosca_fund_payments.fields.paid_amount'))
                    ->money('SAR')
                    ->sortable(),

                TextColumn::make('payment_status')
                    ->label(__('funds.rosca_fund_payments.fields.payment_status'))
                    ->badge(),

                ViewColumn::make('confirm_payment')
                    ->label(__('funds.rosca_fund_payments.actions.confirm_payment'))
                    ->view('filament.rosca.confirm-payment-action-column')
                    ->action(RoscaPaymentActions::confirmPaymentAction())
                    ->disabledClick()
                    ->alignCenter(),

                IconColumn::make('is_bond_closed')
                    ->label(__('funds.rosca_fund_payments.fields.is_bond_closed'))
                    ->boolean(),
            ])
            ->headerActions([
                RoscaBulkPaymentAction::make(),
            ])
            ->actions([
                ActionGroup::make([
                    Action::make('printVoucher')
                        ->label(__('funds.print.print_voucher'))
                        ->icon('heroicon-o-printer')
                        ->url(fn ($record): string => route('rosca-funds.vouchers.pdf', ['fund' => $record->rosca_fund_id, 'voucher_id' => $record->id]))
                        ->openUrlInNewTab(),
                    Action::make('downloadVoucherPdf')
                        ->label(__('funds.print.download_voucher_pdf'))
                        ->icon('heroicon-o-arrow-down-tray')
                        ->url(fn ($record): string => route('rosca-funds.vouchers.pdf', ['fund' => $record->rosca_fund_id, 'voucher_id' => $record->id, 'download' => 1])),
                    EditAction::make()
                        ->visible(fn (RoscaFundPayment $record): bool => $record->payment_status !== FundPaymentStatus::PAID),
                    DeleteAction::make()
                        ->action(function ($record, DeleteAction $action): void {
                            try {
                                RoscaFundService::deletePayments([$record]);
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->title(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                                    ->danger()
                                    ->send();

                                $action->cancel();
                            }
                        }),
                    RoscaDeletionActions::deletePaymentForceAction(),
                ]),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->action(function (Collection $records, DeleteBulkAction $action): void {
                            try {
                                RoscaFundService::deletePayments($records);
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->title(collect($e->errors())->flatten()->first() ?? $e->getMessage())
                                    ->danger()
                                    ->send();

                                $action->cancel();
                            }
                        }),
                    RoscaDeletionActions::deletePaymentsForceBulkAction(),
                ]),
            ]);
    }
}
