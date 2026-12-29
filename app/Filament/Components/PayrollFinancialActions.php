<?php

namespace App\Filament\Components;

use App\Enums\FinancialHandoverStatus;
use App\Enums\FinancialPaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\CashHandover;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollPayment;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\CashHandoverService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\EmployeeSalaryProfileService;
use App\Services\Payroll\PayrollCalculationService;
use App\Services\Payroll\PayrollCollectionHandoverService;
use App\Services\Payroll\PayrollDeductionSettlementService;
use App\Services\Payroll\PayrollDisbursementService;
use App\Services\Payroll\PayrollRecordFinancialService;
use App\Services\Printing\BarcodeService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PayrollFinancialActions
{
    public static function recalculateSaudiPolicy(): Action
    {
        return Action::make('recalculate_saudi_policy')
            ->label(__('finance.payroll_records.actions.recalculate_policy'))
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->modalWidth('lg')
            ->visible(fn (?PayrollRecord $record): bool => $record !== null
                && $record->isPayroll()
                && ! $record->hasFinancialImpact()
                && $record->employee !== null
                && EmployeeSalaryProfileService::isEligibleSaudiEmployee($record->employee)
                && (auth()->user()?->can('update', $record) ?? false))
            ->modalHeading(fn (PayrollRecord $record): string => __('finance.payroll_records.actions.recalculate_policy_heading', [
                'employee' => $record->employee?->user?->name ?? '—',
            ]))
            ->modalDescription(__('finance.payroll_records.actions.recalculate_policy_desc'))
            ->form(function (PayrollRecord $record): array {
                $monthStr = Carbon::parse($record->payroll_month)->format('Y-m');
                $preview = PayrollCalculationService::calculateEmployeeFinancials(
                    $record->employee_id,
                    $monthStr,
                    $record->id,
                    $record,
                    true
                );
                $currentNet = (float) $record->net_amount;
                $newNet = (float) ($preview['net_amount'] ?? $currentNet);
                $diff = round($newNet - $currentNet, 2);

                return [
                    TextEntry::make('current_summary')
                        ->hiddenLabel()
                        ->state(__('finance.payroll_records.actions.recalculate_current_net', [
                            'net' => number_format($currentNet, 2),
                            'deduction' => number_format((float) $record->absence_deduction, 2),
                        ])),
                    TextEntry::make('new_summary')
                        ->hiddenLabel()
                        ->state(__('finance.payroll_records.actions.recalculate_new_net', [
                            'net' => number_format($newNet, 2),
                            'deduction' => number_format((float) ($preview['absence_deduction'] ?? 0), 2),
                            'diff' => number_format($diff, 2),
                        ])),
                ];
            })
            ->action(function (PayrollRecord $record): void {
                PayrollCalculationService::recalculateExistingRecord($record);

                Notification::make()
                    ->title(__('finance.payroll_records.actions.recalculate_success'))
                    ->success()
                    ->send();
            });
    }

    public static function confirmCollectionReceipt(): Action
    {
        return Action::make('confirm_collection_receipt')
            ->label(__('invoices.actions.confirm_receipt'))
            ->icon('heroicon-o-check-badge')
            ->color('info')
            ->modalWidth('xl')
            ->visible(fn (?PayrollRecord $record): bool => $record !== null
                && $record->isCollection()
                && static::canPerform($record, 'confirm_service_receipt')
                && static::pendingCollectionReceipts($record)->isNotEmpty())
            ->form([
                static::pendingReceiptSelect(),

                Select::make('destination_type')
                    ->label(__('financial.fields.destination_type'))
                    ->options([
                        'company_bank' => __('financial.destinations.company_bank'),
                        'pos_terminal' => __('financial.destinations.pos_terminal'),
                    ])
                    ->required(),

                TextInput::make('destination_reference')
                    ->label(__('financial.fields.destination_reference'))
                    ->required(),

                TextInput::make('reference_number')
                    ->label(__('financial.fields.reference_number'))
                    ->required(),

                FileUpload::make('proof_path')
                    ->label(__('financial.fields.proof'))
                    ->disk('public')
                    ->directory('financial-receipts')
                    ->required(),
            ])
            ->action(function (PayrollRecord $record, array $data): void {
                $receipt = FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $record->id)
                    ->findOrFail((int) $data['receipt_id']);

                FinancialReceiptService::confirm($receipt, $data);

                Notification::make()
                    ->title(__('financial.notifications.receipt_confirmed', ['number' => $receipt->receipt_number]))
                    ->success()
                    ->send();
            });
    }

    public static function rejectCollectionBankTransfer(): Action
    {
        return Action::make('reject_collection_bank_transfer')
            ->label(__('financial.actions.reject_collection_bank'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->modalWidth('md')
            ->modalDescription(__('financial.actions.reject_collection_bank_hint'))
            ->modalSubmitActionLabel(__('financial.actions.reject_collection_bank'))
            ->visible(fn (?PayrollRecord $record): bool => $record?->isCollection() && $record->isManaged()
                && static::canPerform($record, 'confirm_service_receipt')
                && ($record->has_pending_bank_collection ?? static::pendingCollectionReceipts($record, bankOnly: true)->isNotEmpty()))
            ->form([
                static::pendingReceiptSelect(bankOnly: true),
                Textarea::make('reason')
                    ->label(__('financial.fields.rejection_reason'))
                    ->maxLength(1000)
                    ->required(),
            ])
            ->action(function (Action $action, PayrollRecord $record, array $data): void {
                static::runWithValidationNotification($action, function () use ($record, $data): void {
                    $receipt = FinancialReceiptService::rejectPayrollBankTransfer(
                        $record, (int) $data['receipt_id'], (string) $data['reason'],
                    );
                    Notification::make()
                        ->title(__('financial.notifications.collection_bank_rejected', ['receipt' => $receipt->receipt_number]))
                        ->success()->send();
                });
            });
    }

    public static function requestCollectionHandover(): Action
    {
        return Action::make('request_collection_handover')
            ->label(__('invoices.actions.request_handover'))
            ->icon('heroicon-o-inbox-arrow-down')
            ->color('warning')
            ->modalWidth('xl')
            ->visible(fn (?PayrollRecord $record): bool => $record !== null
                && $record->isCollection()
                && static::canPerform($record, 'request_cash_handover')
                && static::availableHandoverReceipts($record)->isNotEmpty())
            ->form([
                Hidden::make('request_key')->default(fn () => CashHandoverService::newRequestKey()),

                Select::make('custody_group')
                    ->label(fn (?PayrollRecord $record): string => __(static::managesPayrollCompany($record)
                        ? 'financial.fields.handover_custody_group'
                        : 'financial.fields.handover_custody_branch'))
                    ->options(fn (?PayrollRecord $record, Get $get): array => $record && auth()->user()
                        ? collect(PayrollCollectionHandoverService::formGroups($record, (string) $get('request_key'), auth()->user()))
                            ->mapWithKeys(fn (array $group, string $key): array => [$key => $group['label']])->all()
                        : [])
                    ->default(function (?PayrollRecord $record): ?string {
                        if (! $record) {
                            return null;
                        }

                        $groups = static::availableHandoverCollectorGroups($record);

                        return count($groups) === 1 ? array_key_first($groups) : null;
                    })
                    ->required()
                    ->live(),

                TextEntry::make('custody_info')
                    ->label(__('financial.fields.custody_available'))
                    ->state(function (?PayrollRecord $record, Get $get): string {
                        if (! $record) {
                            return '0.00 '.__('services_tracking.currency_sar');
                        }

                        $groups = auth()->user()
                            ? PayrollCollectionHandoverService::formGroups($record, (string) $get('request_key'), auth()->user())
                            : [];
                        $total = (float) ($groups[(string) $get('custody_group')]['total'] ?? 0);

                        return number_format((float) $total, 2).' '.__('services_tracking.currency_sar');
                    }),

                TextEntry::make('requester_info')
                    ->label(__('financial.fields.handover_requester'))
                    ->state(fn (): string => auth()->user()?->name ?? '—')
                    ->visible(fn (?PayrollRecord $record): bool => static::managesPayrollCompany($record)),

                Select::make('delivered_by_employee_id')
                    ->label(__('financial.fields.delivered_by_employee'))
                    ->options(fn (): array => auth()->user()
                        ? PayrollCollectionHandoverService::eligibleDelivererOptions(auth()->user())
                        : [])
                    ->visible(fn (?PayrollRecord $record): bool => static::managesPayrollCompany($record))
                    ->required(fn (?PayrollRecord $record): bool => static::managesPayrollCompany($record))
                    ->helperText(__('financial.fields.handover_delegated_hint')),

                Textarea::make('notes')
                    ->label(__('finance.payroll_records.fields.notes'))
                    ->rows(2),
            ])
            ->action(function (PayrollRecord $record, array $data, Action $action): void {
                static::runWithValidationNotification($action, function () use ($record, $data): void {
                    $handover = static::submitCollectionHandover($record, $data);

                    Notification::make()
                        ->title(__('financial.notifications.handover_requested', ['number' => $handover->handover_number]))
                        ->success()
                        ->send();
                });
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function submitCollectionHandover(PayrollRecord $record, array $data, ?User $user = null): CashHandover
    {
        return PayrollCollectionHandoverService::submitForRecord($record, $data, $user);
    }

    public static function handoverQr(): Action
    {
        return Action::make('collection_handover_qr')
            ->label(__('financial.actions.handover_receipts_qr'))
            ->icon('heroicon-o-qr-code')
            ->color('warning')
            ->visible(fn (?PayrollRecord $record): bool => $record !== null
                && $record->isCollection()
                && static::submittedHandovers($record)->isNotEmpty())
            ->modalWidth('2xl')
            ->modalHeading(__('financial.handover_qr.modal_title'))
            ->modalDescription(__('financial.handover_qr.modal_desc'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('services_tracking.custody.close'))
            ->modalContent(function (?PayrollRecord $record = null) {
                if (! $record) {
                    return '';
                }

                $cards = static::submittedHandovers($record)
                    ->map(fn (CashHandover $handover) => [
                        'handover' => $handover,
                        'qrSvg' => BarcodeService::generateQrSvg('HANDOVER:'.$handover->handover_number),
                        'signatureCode' => CashHandoverService::signatureCodeForDelivery($handover),
                    ])
                    ->all();

                return view('filament.modals.cash-handover-qr', ['cards' => $cards]);
            });
    }

    public static function reverseCollectionReceipt(): Action
    {
        return Action::make('reverse_collection_receipt')
            ->label(__('invoices.actions.reverse_receipt'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->modalWidth('lg')
            ->visible(fn (?PayrollRecord $record): bool => $record !== null
                && $record->isCollection()
                && static::canPerform($record, 'reverse_financial_transaction')
                && static::confirmedCollectionReceipts($record)->isNotEmpty())
            ->form([
                Select::make('receipt_id')
                    ->label(__('financial.fields.receipt'))
                    ->options(fn (?PayrollRecord $record): array => static::confirmedCollectionReceipts($record)
                        ->mapWithKeys(fn (FinancialReceipt $r) => [
                            $r->id => $r->receipt_number.' — '.number_format((float) $r->amount, 2).' '.__('services_tracking.currency_sar'),
                        ])
                        ->all())
                    ->required(),

                Textarea::make('reason')
                    ->label(__('financial.fields.reversal_reason'))
                    ->required()
                    ->rows(2),
            ])
            ->action(function (PayrollRecord $record, array $data, Action $action): void {
                static::runWithValidationNotification($action, function () use ($record, $data): void {
                    $receipt = FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $record->id)
                        ->findOrFail((int) $data['receipt_id']);

                    FinancialReceiptService::reverse($receipt, (string) $data['reason']);

                    Notification::make()
                        ->title(__('financial.notifications.receipt_reversed', ['number' => $receipt->receipt_number]))
                        ->success()
                        ->send();
                });
            });
    }

    public static function deductCollectionFromSalary(): Action
    {
        return Action::make('deduct_collection_from_salary')
            ->label(__('financial.payroll_actions.deduct_from_salary'))
            ->icon('heroicon-o-arrows-right-left')
            ->color('primary')
            ->modalWidth('lg')
            ->visible(fn (?PayrollRecord $record): bool => $record !== null
                && $record->isCollection()
                && static::canPerform($record, 'disburse_payroll_salary')
                && (float) PayrollRecordFinancialService::collectionSummary($record)['available_to_settle'] > 0
                && static::openPayrollOptions($record) !== [])
            ->form([
                Hidden::make('request_key')->default(fn () => 'ded:'.Str::uuid()->toString()),

                Select::make('payroll_record_id')
                    ->label(__('financial.payroll_actions.target_payroll_record'))
                    ->options(fn (?PayrollRecord $record): array => $record ? static::openPayrollOptions($record) : [])
                    ->required(),

                TextInput::make('amount')
                    ->label(__('financial.fields.amount'))
                    ->numeric()
                    ->minValue(0.01)
                    ->default(fn (?PayrollRecord $record): ?float => $record
                        ? (float) PayrollRecordFinancialService::collectionSummary($record)['available_to_settle']
                        : null)
                    ->required()
                    ->prefix(__('services_tracking.currency_sar')),
            ])
            ->action(function (PayrollRecord $record, array $data): void {
                $payroll = PayrollRecord::findOrFail((int) $data['payroll_record_id']);
                $requestKey = (string) ($data['request_key'] ?? ('ded:'.Str::uuid()->toString()));

                PayrollDeductionSettlementService::reserve(
                    collection: $record,
                    payroll: $payroll,
                    amount: (float) $data['amount'],
                    requestKey: $requestKey,
                );

                $freshPayroll = $payroll->refresh();
                $paySummary = PayrollRecordFinancialService::payrollSummary($freshPayroll);
                if ((float) $paySummary['available_for_disbursement'] <= 0) {
                    $reservedKeys = collect($freshPayroll->metadata['linked_collection_deductions'] ?? [])
                        ->where('status', 'reserved')
                        ->keys()
                        ->all();
                    if ($reservedKeys !== []) {
                        PayrollDeductionSettlementService::confirmBatch($freshPayroll, $reservedKeys, null, true);
                    }
                }

                Notification::make()
                    ->title(__('financial.payroll_actions.deduction_recorded'))
                    ->success()
                    ->send();
            });
    }

    public static function confirmPendingPayrollTransfer(): Action
    {
        return Action::make('confirm_pending_payroll_transfer')
            ->label(__('financial.payroll_actions.confirm_pending_transfer'))
            ->icon('heroicon-o-check-badge')
            ->color('info')
            ->modalWidth('xl')
            ->visible(fn (): bool => false)
            ->form([
                Select::make('request_key')
                    ->label(__('financial.payroll_actions.pending_transfer_request'))
                    ->options(function (?PayrollRecord $record): array {
                        if (! $record) {
                            return [];
                        }

                        return collect($record->metadata['pending_bank_transfers'] ?? [])
                            ->mapWithKeys(fn (array $req, string $key) => [
                                $key => number_format((float) ($req['amount'] ?? 0), 2).' '.__('services_tracking.currency_sar').' — '.($req['payment_date'] ?? ''),
                            ])
                            ->all();
                    })
                    ->required(),

                TextInput::make('destination_reference')
                    ->label(__('financial.fields.destination_reference')),

                TextInput::make('reference_number')
                    ->label(__('financial.fields.reference_number'))
                    ->required(),

                FileUpload::make('proof_path')
                    ->label(__('financial.fields.proof'))
                    ->disk('public')
                    ->directory('payroll-transfers')
                    ->required(),

                Textarea::make('notes')
                    ->label(__('finance.payroll_records.fields.notes'))
                    ->rows(2),
            ])
            ->action(function (PayrollRecord $record, array $data): void {
                $payment = PayrollDisbursementService::confirmPendingTransfer(
                    $record,
                    (string) $data['request_key'],
                    $data,
                );

                Notification::make()
                    ->title(__('financial.payroll_actions.transfer_confirmed', ['number' => $payment->payment_number]))
                    ->success()
                    ->send();
            });
    }

    public static function reversePayrollPayment(): Action
    {
        return Action::make('reverse_payroll_payment')
            ->label(__('financial.payroll_actions.reverse_payment'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->modalWidth('lg')
            ->visible(fn (?PayrollRecord $record): bool => $record !== null
                && $record->isPayroll()
                && $record->isManaged()
                && static::canPerform($record, 'reverse_financial_transaction')
                && static::activePayrollPayments($record)->isNotEmpty())
            ->form([
                Select::make('payment_id')
                    ->label(__('financial.payroll_actions.payment_label'))
                    ->options(fn (?PayrollRecord $record): array => static::activePayrollPayments($record)
                        ->mapWithKeys(fn (PayrollPayment $p) => [
                            $p->id => $p->payment_number.' — '.number_format((float) $p->amount, 2).' '.__('services_tracking.currency_sar'),
                        ])
                        ->all())
                    ->required(),

                Textarea::make('reason')
                    ->label(__('financial.fields.reversal_reason'))
                    ->required()
                    ->rows(2),
            ])
            ->action(function (PayrollRecord $record, array $data): void {
                $payment = PayrollPayment::where('payroll_record_id', $record->id)
                    ->findOrFail((int) $data['payment_id']);

                PayrollDisbursementService::reverse($payment, (string) $data['reason']);

                Notification::make()
                    ->title(__('financial.payroll_actions.payment_reversed'))
                    ->success()
                    ->send();
            });
    }

    public static function financialSummary(): Action
    {
        return Action::make('payroll_financial_summary')
            ->label(__('invoices.actions.financial_summary'))
            ->icon('heroicon-o-banknotes')
            ->color('gray')
            ->modalWidth('2xl')
            ->modalHeading(__('invoices.actions.financial_summary'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('services_tracking.custody.close'))
            ->visible(fn (?PayrollRecord $record): bool => $record !== null)
            ->modalContent(function (?PayrollRecord $record = null) {
                if (! $record) {
                    return '';
                }

                $currency = __('services_tracking.currency_sar');

                if ($record->isCollection()) {
                    $s = PayrollRecordFinancialService::collectionSummary($record);
                    $due = (float) $s['due'];
                    $settled = (float) $s['receipt_received'] + (float) $s['deduction_settled'];
                    $remaining = (float) $s['remaining'];
                    $percent = $due > 0 ? min(100, max(0, round(($settled / $due) * 100, 1))) : ($settled > 0 ? 100 : 0);

                    if ($due > 0 && $remaining <= 0) {
                        $status = __('financial.summary.status_fully_paid');
                        $statusTone = 'success';
                    } elseif ($settled > 0) {
                        $status = __('financial.summary.status_partial_paid');
                        $statusTone = 'warning';
                    } else {
                        $status = __('financial.summary.status_unpaid');
                        $statusTone = 'neutral';
                    }

                    return view('filament.modals.financial-summary', [
                        'progress' => [
                            'percent' => $percent,
                            'status' => $status,
                            'tone' => $statusTone,
                        ],
                        'groups' => [
                            [
                                'columns' => 3,
                                'items' => [
                                    [
                                        'label' => __('financial.payroll_actions.summary_labels.due'),
                                        'value' => number_format($due, 2),
                                        'currency' => $currency,
                                        'tone' => 'primary',
                                    ],
                                    [
                                        'label' => __('financial.payroll_actions.summary_labels.receipt_received'),
                                        'value' => number_format((float) $s['receipt_received'], 2),
                                        'currency' => $currency,
                                        'tone' => (float) $s['receipt_received'] > 0 ? 'success' : 'neutral',
                                    ],
                                    [
                                        'label' => __('financial.payroll_actions.summary_labels.deduction_settled'),
                                        'value' => number_format((float) $s['deduction_settled'], 2),
                                        'currency' => $currency,
                                        'tone' => (float) $s['deduction_settled'] > 0 ? 'info' : 'neutral',
                                    ],
                                    [
                                        'label' => __('financial.payroll_actions.summary_labels.deduction_reserved'),
                                        'value' => number_format((float) $s['deduction_reserved'], 2),
                                        'currency' => $currency,
                                        'tone' => (float) $s['deduction_reserved'] > 0 ? 'warning' : 'neutral',
                                    ],
                                    [
                                        'label' => __('financial.payroll_actions.summary_labels.custody'),
                                        'value' => number_format((float) $s['custody'], 2),
                                        'currency' => $currency,
                                        'tone' => (float) $s['custody'] > 0 ? 'warning' : 'neutral',
                                    ],
                                    [
                                        'label' => __('financial.payroll_actions.summary_labels.remaining'),
                                        'value' => number_format($remaining, 2),
                                        'currency' => $currency,
                                        'tone' => $remaining > 0 ? 'danger' : 'success',
                                    ],
                                ],
                            ],
                        ],
                        'footerNote' => __('financial.summary.description'),
                    ]);
                }

                $s = PayrollRecordFinancialService::payrollSummary($record);
                $effectiveNet = (float) $s['effective_net'];
                $paid = (float) $s['paid'];
                $remaining = (float) $s['remaining'];
                $percent = $effectiveNet > 0 ? min(100, max(0, round(($paid / $effectiveNet) * 100, 1))) : ($paid > 0 ? 100 : 0);

                if ($effectiveNet > 0 && $remaining <= 0) {
                    $status = __('financial.summary.status_fully_paid');
                    $statusTone = 'success';
                } elseif ($paid > 0) {
                    $status = __('financial.summary.status_partial_paid');
                    $statusTone = 'warning';
                } else {
                    $status = __('financial.summary.status_unpaid');
                    $statusTone = 'neutral';
                }

                return view('filament.modals.financial-summary', [
                    'progress' => [
                        'percent' => $percent,
                        'status' => $status,
                        'tone' => $statusTone,
                    ],
                    'groups' => [
                        [
                            'columns' => 3,
                            'items' => [
                                [
                                    'label' => __('financial.payroll_actions.summary_labels.gross_net'),
                                    'value' => number_format((float) $s['gross_net'], 2),
                                    'currency' => $currency,
                                    'tone' => 'primary',
                                ],
                                [
                                    'label' => __('financial.payroll_actions.summary_labels.deduction_confirmed'),
                                    'value' => number_format((float) $s['deduction_confirmed'], 2),
                                    'currency' => $currency,
                                    'tone' => (float) $s['deduction_confirmed'] > 0 ? 'warning' : 'neutral',
                                ],
                                [
                                    'label' => __('financial.payroll_actions.summary_labels.effective_net'),
                                    'value' => number_format($effectiveNet, 2),
                                    'currency' => $currency,
                                    'tone' => 'info',
                                ],
                                [
                                    'label' => __('financial.payroll_actions.summary_labels.paid'),
                                    'value' => number_format($paid, 2),
                                    'currency' => $currency,
                                    'tone' => $paid > 0 ? 'success' : 'neutral',
                                ],
                                [
                                    'label' => __('financial.payroll_actions.summary_labels.remaining'),
                                    'value' => number_format($remaining, 2),
                                    'currency' => $currency,
                                    'tone' => $remaining > 0 ? 'danger' : 'success',
                                ],
                            ],
                        ],
                    ],
                    'footerNote' => __('financial.summary.description'),
                ]);
            });
    }

    public static function deleteRecord(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (?PayrollRecord $record): bool => $record !== null && ! static::isDeletionBlocked($record))
            ->using(function (PayrollRecord $record, DeleteAction $action): bool {
                try {
                    return (bool) $record->delete();
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title($exception->validator->errors()->first() ?: __('financial.errors.cannot_delete_with_financial_records'))
                        ->danger()
                        ->send();

                    $action->cancel();
                } catch (AuthorizationException $exception) {
                    Notification::make()
                        ->title($exception->getMessage() ?: __('financial.errors.unauthorized_action'))
                        ->danger()
                        ->send();

                    $action->cancel();
                }

                return false;
            });
    }

    public static function deleteBulkRecords(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->using(function (DeleteBulkAction $action, iterable $records): void {
                foreach ($records as $record) {
                    if (! $record instanceof PayrollRecord) {
                        $action->reportBulkProcessingFailure();

                        continue;
                    }

                    try {
                        $record->delete() || $action->reportBulkProcessingFailure();
                    } catch (ValidationException $exception) {
                        $message = $exception->validator->errors()->first()
                            ?: __('financial.errors.cannot_delete_with_financial_records');

                        $action->reportBulkProcessingFailure('financial_protected', e($message));
                    } catch (AuthorizationException $exception) {
                        $message = $exception->getMessage() ?: __('financial.errors.unauthorized_action');

                        $action->reportBulkProcessingFailure('unauthorized', e($message));
                    }
                }
            });
    }

    public static function isDeletionBlocked(PayrollRecord $record): bool
    {
        $hasActiveApproval = array_key_exists('has_active_approval_request', $record->getAttributes())
            ? (bool) $record->getAttribute('has_active_approval_request')
            : $record->hasActiveApprovalRequest();

        if ($hasActiveApproval) {
            return true;
        }

        if (! $record->isManaged()) {
            return false;
        }

        if ($record->isCollection()) {
            $hasReceipts = array_key_exists('has_financial_receipts', $record->getAttributes())
                ? (bool) $record->getAttribute('has_financial_receipts')
                : $record->financialReceipts()->exists();

            return $hasReceipts || ! empty($record->metadata['linked_payroll_deductions']);
        }

        $hasPayments = array_key_exists('has_payroll_payments', $record->getAttributes())
            ? (bool) $record->getAttribute('has_payroll_payments')
            : $record->payments()->exists();

        return $hasPayments
            || ! empty($record->metadata['linked_collection_deductions'])
            || ! empty($record->metadata['disbursement_requests'])
            || ! empty($record->metadata['pending_bank_transfers']);
    }

    private static function runWithValidationNotification(Action $action, callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $exception) {
            Notification::make()
                ->title($exception->validator->errors()->first())
                ->danger()
                ->send();

            $action->halt();
        } catch (AuthorizationException $exception) {
            Notification::make()
                ->title($exception->getMessage() ?: __('financial.errors.unauthorized_action'))
                ->danger()
                ->send();

            $action->halt();
        }
    }

    private static function canPerform(?PayrollRecord $record, string $permission): bool
    {
        $user = auth()->user();

        return $record !== null
            && $user !== null
            && app(CompanyAuthorizationService::class)->can($user, $permission, $record);
    }

    private static function managesPayrollCompany(?PayrollRecord $record, ?User $user = null, bool $fresh = false): bool
    {
        return PayrollCollectionHandoverService::managesRecordCompany($record, $user, $fresh);
    }

    private static function pendingReceiptSelect(bool $bankOnly = false): Select
    {
        return Select::make('receipt_id')
            ->label(__('financial.fields.receipt'))
            ->options(fn (?PayrollRecord $record): array => static::pendingCollectionReceipts($record, $bankOnly)
                ->mapWithKeys(fn (FinancialReceipt $receipt) => [
                    $receipt->id => $receipt->receipt_number.' — '.number_format((float) $receipt->amount, 2).' '.__('services_tracking.currency_sar'),
                ])->all())
            ->required();
    }

    private static function pendingCollectionReceipts(?PayrollRecord $record, bool $bankOnly = false): Collection
    {
        if (! $record) {
            return collect();
        }

        $receipts = FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $record->id)
            ->pending()
            ->when($bankOnly, fn ($query) => $query->where('payment_method', FinancialPaymentMethod::BANK_TRANSFER->value)
                ->where('company_id', $record->company_id))
            ->orderByDesc('id')
            ->get();

        if (! $bankOnly) {
            return $receipts;
        }

        $user = auth()->user();
        if (! $user) {
            return collect();
        }

        $auth = app(CompanyAuthorizationService::class);

        return $receipts->filter(fn (FinancialReceipt $receipt): bool => $auth->can(
            $user,
            'confirm_service_receipt',
            (int) $receipt->company_id,
            branchId: $receipt->branch_id === null ? null : (int) $receipt->branch_id,
            requireBranch: true,
        ))->values();
    }

    private static function confirmedCollectionReceipts(?PayrollRecord $record)
    {
        if (! $record) {
            return collect();
        }

        return FinancialReceipt::forSource(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $record->id)
            ->confirmed()
            ->whereDoesntHave('handoverItems', fn ($query) => $query->whereHas('handover', fn ($handoverQuery) => $handoverQuery->whereIn('status', [
                FinancialHandoverStatus::SUBMITTED->value,
                FinancialHandoverStatus::CONFIRMED->value,
            ])))
            ->orderByDesc('id')
            ->get()
            ->reject(fn (FinancialReceipt $receipt): bool => $receipt->isAllocatedTreasuryCash())
            ->values();
    }

    /**
     * @return Collection<int, FinancialReceipt>
     */
    public static function availableHandoverReceipts(
        ?PayrollRecord $record,
        ?int $collectorEmployeeId = null,
        ?User $user = null,
    ): Collection {
        return PayrollCollectionHandoverService::availableReceipts($record, $collectorEmployeeId, $user);
    }

    /**
     * @return array<string, array{name: string, total: float, label: string, receipts: Collection<int, FinancialReceipt>}>
     */
    public static function availableHandoverCollectorGroups(PayrollRecord $record, ?User $user = null): array
    {
        return PayrollCollectionHandoverService::availableCollectorGroups($record, $user);
    }

    /**
     * @return Collection<int, CashHandover>
     */
    public static function submittedHandovers(PayrollRecord $record, ?User $user = null): Collection
    {
        return PayrollCollectionHandoverService::submittedHandovers($record, $user);
    }

    private static function activePayrollPayments(?PayrollRecord $record)
    {
        if (! $record) {
            return collect();
        }

        return $record->payments()
            ->orderByDesc('id')
            ->get()
            ->filter(fn (PayrollPayment $p) => empty($p->metadata['reversed_at']));
    }

    /**
     * @return array<int, string>
     */
    private static function openPayrollOptions(PayrollRecord $collection): array
    {
        return PayrollRecord::query()
            ->where('company_id', $collection->company_id)
            ->where('employee_id', $collection->employee_id)
            ->where('operation_type', 'payroll')
            ->where('payment_status', '!=', PaymentStatus::PAID->value)
            ->orderByDesc('payroll_month')
            ->get()
            ->mapWithKeys(fn (PayrollRecord $p) => [
                $p->id => $p->record_number.' ('.Carbon::parse($p->payroll_month)->format('Y-m').') — '.__('financial.payroll_actions.remaining_label', ['amount' => number_format((float) $p->remaining_amount, 2)]),
            ])
            ->all();
    }
}
