<?php

namespace App\Filament\Resources\PayrollRecords\Tables;

use App\Enums\FinancialPaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Filament\Components\OrgSelect;
use App\Filament\Components\PayrollCollectionNotification;
use App\Filament\Components\PayrollFinancialActions;
use App\Filament\Components\PayrollRecordDeletionActions;
use App\Filament\Resources\PayrollRecords\PayrollRecordResource;
use App\Models\FinancialReceipt;
use App\Models\Guarantor;
use App\Models\Payroll\PayrollRecord;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\PayrollCollectionResult;
use App\Services\Payroll\PayrollDisbursementService;
use App\Services\Payroll\PayrollRecordFinancialService;
use App\Services\Payroll\Sheet\PayrollSheetSubmissionService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

class PayrollRecordsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with([
                'employee.user',
                'employee.details.guarantor',
                'company',
                'financialReceipts' => fn ($receiptQuery) => $receiptQuery
                    ->select(['id', 'company_id', 'branch_id', 'source_type', 'source_id', 'payment_method', 'status', 'metadata'])
                    ->with('branch:id,company_id')
                    ->withExists('handoverItems as has_handover_items'),
            ])->withExists([
                'financialReceipts as has_pending_bank_collection' => function ($query): void {
                    $query->pending()
                        ->where('payment_method', FinancialPaymentMethod::BANK_TRANSFER->value)
                        ->whereColumn('financial_receipts.company_id', 'payroll_records.company_id');
                    if ($user = auth()->user()) {
                        app(CompanyAuthorizationService::class)->scopeForAbility($query, $user, 'confirm_service_receipt');
                    }
                },
                'payments as has_payroll_payments',
                'approvalRequestItems as has_active_approval_request' => function ($query): void {
                    $query->where('status', FinancialApprovalItemStatus::PENDING->value)
                        ->whereHas('request', fn ($requestQuery) => $requestQuery->whereIn('status', [
                            FinancialApprovalStatus::PENDING_TREASURY->value,
                            FinancialApprovalStatus::PENDING_MANAGER->value,
                        ]));
                },
            ]))
            ->heading(fn () => __('finance.payroll_records.table_heading', [
                'count' => PayrollRecordResource::getEloquentQuery()->count(),
            ]))
            ->columns([
                TextColumn::make('record_number')
                    ->label(__('finance.payroll_records.fields.record_number'))
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('primary'),

                TextColumn::make('payroll_month')
                    ->label(__('finance.payroll_records.fields.payroll_month'))
                    ->date('Y-m')
                    ->sortable(),

                TextColumn::make('operation_type')
                    ->label(__('finance.payroll_records.fields.operation_type'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state === 'collection' ? __('finance.payroll_records.fields.operation_types.collection') : __('finance.payroll_records.fields.operation_types.payroll'))
                    ->color(fn ($state) => $state === 'collection' ? 'purple' : 'success'),

                TextColumn::make('employee.user.name')
                    ->label(__('finance.payroll_records.fields.employee'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->description(fn ($record) => $record->employee?->employee_number ? '🆔 '.$record->employee->employee_number : null),

                TextColumn::make('employee.details.guarantor.name')
                    ->label(__('guarantors.single'))
                    ->placeholder('—')
                    ->toggleable(),

                OrgSelect::tableColumnCompany('company.trade_name', __('finance.payroll_records.fields.company')),

                TextColumn::make('basic_salary')
                    ->label(__('finance.payroll_records.fields.basic_salary'))
                    ->money('SAR')
                    ->sortable()
                    ->toggleable()
                    ->hidden(fn (HasTable $livewire): bool => static::activeOperationFilter($livewire) === 'collection'),

                TextColumn::make('additional_amount')
                    ->label(__('finance.payroll_records.fields.additional_amount'))
                    ->money('SAR')
                    ->sortable()
                    ->color('success')
                    ->toggleable()
                    ->hidden(fn (HasTable $livewire): bool => static::activeOperationFilter($livewire) === 'collection'),

                TextColumn::make('deduction_amount')
                    ->label(__('finance.payroll_records.fields.deduction_amount'))
                    ->money('SAR')
                    ->sortable()
                    ->color('danger')
                    ->toggleable()
                    ->hidden(fn (HasTable $livewire): bool => static::activeOperationFilter($livewire) === 'collection'),

                TextColumn::make('net_amount')
                    ->label(fn (HasTable $livewire): string => match (static::activeOperationFilter($livewire)) {
                        'collection' => __('finance.payroll_records.fields.collection_amount'),
                        'payroll' => __('finance.payroll_records.fields.net_amount'),
                        default => __('finance.payroll_records.fields.net_amount_neutral'),
                    })
                    ->money('SAR')
                    ->sortable()
                    ->weight('bold')
                    ->color('primary'),

                TextColumn::make('paid_amount')
                    ->label(fn (HasTable $livewire): string => match (static::activeOperationFilter($livewire)) {
                        'collection' => __('finance.payroll_records.fields.collected_amount'),
                        'payroll' => __('finance.payroll_records.fields.disbursed_amount'),
                        default => __('finance.payroll_records.fields.paid_amount_neutral'),
                    })
                    ->money('SAR')
                    ->sortable()
                    ->color('success'),

                TextColumn::make('remaining_amount')
                    ->label(fn (HasTable $livewire): string => match (static::activeOperationFilter($livewire)) {
                        'collection' => __('finance.payroll_records.fields.remaining_to_collect'),
                        'payroll' => __('finance.payroll_records.fields.remaining_amount'),
                        default => __('finance.payroll_records.fields.remaining_amount_neutral'),
                    })
                    ->money('SAR')
                    ->sortable()
                    ->color('warning'),

                TextColumn::make('payment_status')
                    ->label(__('finance.payroll_records.fields.payment_status'))
                    ->badge()
                    ->formatStateUsing(function ($state, PayrollRecord $record): string {
                        $status = $state instanceof PaymentStatus ? $state : PaymentStatus::tryFrom((string) $state);
                        if (! $status) {
                            return (string) $state;
                        }

                        $group = $record->isCollection() ? 'collection_statuses' : 'payroll_statuses';

                        return __('finance.payroll_records.fields.'.$group.'.'.$status->value);
                    }),
            ])
            ->filters([
                OrgSelect::tableFilterCompany('company_id', __('finance.payroll_records.fields.company')),
                SelectFilter::make('operation_type')
                    ->label(__('finance.payroll_records.fields.operation_type'))
                    ->options([
                        'payroll' => __('finance.payroll_records.fields.operation_types.payroll'),
                        'collection' => __('finance.payroll_records.fields.operation_types.collection'),
                    ]),
                SelectFilter::make('payment_status')
                    ->label(__('finance.payroll_records.fields.payment_status'))
                    ->options(PaymentStatus::class),
                SelectFilter::make('guarantor_id')
                    ->label(__('guarantors.filters.filter_by_guarantor'))
                    ->options(function () {
                        $companyIds = CompanyFormService::getAuthorizedCompanyIds();
                        $query = Guarantor::query()->where('status', 'active');
                        if (! empty($companyIds)) {
                            $query->whereIn('company_id', $companyIds);
                        }

                        return $query->pluck('name', 'id');
                    })
                    ->query(function ($query, array $data) {
                        if (! empty($data['value'])) {
                            $query->whereHas('employee.details', function ($q) use ($data) {
                                $q->where('guarantor_id', $data['value']);
                            });
                        }
                    })
                    ->searchable()
                    ->preload(),
                Filter::make('payroll_month')
                    ->label(__('finance.payroll_records.actions.filter_month'))
                    ->form([
                        TextInput::make('month')
                            ->label(__('finance.payroll_records.actions.filter_month_format'))
                            ->placeholder(now()->format('Y-m')),
                    ])
                    ->query(function ($query, array $data) {
                        if (! empty($data['month'])) {
                            try {
                                $c = Carbon::parse($data['month']);
                                $query->whereYear('payroll_month', $c->year)
                                    ->whereMonth('payroll_month', $c->month);
                            } catch (\Exception) {
                            }
                        }
                    }),
            ])
            ->recordActions([
                static::getPaySalaryAction(),
                ActionGroup::make([
                    PayrollFinancialActions::confirmCollectionReceipt(),
                    PayrollFinancialActions::rejectCollectionBankTransfer(),
                    PayrollFinancialActions::requestCollectionHandover(),
                    PayrollFinancialActions::handoverQr(),
                    PayrollFinancialActions::reverseCollectionReceipt(),
                    PayrollFinancialActions::deductCollectionFromSalary(),
                    PayrollFinancialActions::confirmPendingPayrollTransfer(),
                    PayrollFinancialActions::reversePayrollPayment(),
                    PayrollFinancialActions::financialSummary(),
                    Action::make('print')
                        ->label(__('finance.payroll_records.actions.print_record'))
                        ->icon('heroicon-o-printer')
                        ->color('info')
                        ->url(fn (PayrollRecord $record) => route('payroll-records.print', $record))
                        ->openUrlInNewTab(),
                    EditAction::make(),
                    PayrollFinancialActions::deleteRecord(),
                    PayrollRecordDeletionActions::makeSingleAction(),
                ])
                    ->icon('heroicon-m-ellipsis-vertical'),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    BulkAction::make('bulkPaySalary')
                        ->label(__('finance.payroll_records.actions.bulk_collect'))
                        ->icon('heroicon-o-banknotes')
                        ->color('success')
                        ->requiresConfirmation()
                        ->form([
                            DatePicker::make('payment_date')
                                ->label(__('finance.payroll_records.actions.payment_date'))
                                ->default(now())
                                ->required(),
                            Select::make('payment_method')
                                ->label(__('finance.payroll_records.actions.payment_method'))
                                ->options([
                                    'cash' => __('finance.payroll_records.actions.payment_methods.cash'),
                                    // Temporarily disabled until bank transfer confirmation is handled directly in Treasury.
                                    // 'bank_transfer' => __('finance.payroll_records.actions.payment_methods.bank_transfer'),
                                ])
                                ->default('cash')
                                ->required(),
                            Hidden::make('request_key')
                                ->default(fn () => PayrollDisbursementService::newRequestKey()),
                            Textarea::make('notes')
                                ->label(__('finance.payroll_records.actions.payment_notes'))
                                ->rows(2),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            PayrollCollectionNotification::summary(static::executeBulkCollection($records, $data));
                        })
                        ->deselectRecordsAfterCompletion(),
                    PayrollFinancialActions::deleteBulkRecords(),
                    PayrollRecordDeletionActions::makeBulkAction(),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    protected static function getPaySalaryAction(): Action
    {
        return Action::make('paySalary')
            ->label(fn (PayrollRecord $record) => $record->operation_type === 'collection' ? __('finance.payroll_records.actions.collect_amount') : __('finance.payroll_records.actions.pay_salary'))
            ->icon(fn (PayrollRecord $record) => $record->operation_type === 'collection' ? 'heroicon-o-arrow-down-tray' : 'heroicon-o-banknotes')
            ->color(fn (PayrollRecord $record) => $record->operation_type === 'collection' ? 'purple' : 'success')
            ->visible(fn (PayrollRecord $record) => $record->isCollection() && static::availableActionAmount($record) > 0 && $record->payment_status !== PaymentStatus::PAID)
            ->modalHeading(fn (PayrollRecord $record) => $record->operation_type === 'collection'
                ? __('finance.payroll_records.actions.collect_heading', ['employee' => $record->employee?->user?->name ?? "#{$record->employee_id}"])
                : __('finance.payroll_records.actions.pay_salary_heading', [
                    'employee' => $record->employee?->user?->name ?? "#{$record->employee_id}",
                ])
            )
            ->modalDescription(fn (PayrollRecord $record) => __(
                $record->isCollection()
                    ? 'finance.payroll_records.actions.collect_description'
                    : 'finance.payroll_records.actions.pay_salary_description',
                [
                    'month' => Carbon::parse($record->payroll_month)->format('Y-m'),
                    'net' => number_format((float) $record->net_amount, 2),
                    'remaining' => number_format(static::availableActionAmount($record), 2),
                ],
            ))
            ->form([
                Hidden::make('request_key')
                    ->default(fn (PayrollRecord $record) => $record->isCollection()
                        ? FinancialReceiptService::newRequestKey()
                        : PayrollDisbursementService::newRequestKey()),

                TextInput::make('amount')
                    ->label(__('finance.payroll_records.actions.amount_to_pay'))
                    ->numeric()
                    ->prefix('SAR')
                    ->default(fn (PayrollRecord $record) => static::availableActionAmount($record))
                    ->minValue(0.01)
                    ->maxValue(fn (PayrollRecord $record) => static::availableActionAmount($record))
                    ->required(),

                DatePicker::make('payment_date')
                    ->label(__('finance.payroll_records.actions.payment_date'))
                    ->default(now())
                    ->required(),

                Select::make('payment_method')
                    ->label(__('finance.payroll_records.actions.payment_method'))
                    ->options([
                        'cash' => __('finance.payroll_records.actions.payment_methods.cash'),
                        // Temporarily disabled until bank transfer confirmation is handled directly in Treasury.
                        // 'bank_transfer' => __('finance.payroll_records.actions.payment_methods.bank_transfer'),
                    ])
                    ->default('cash')
                    ->required(),

                Textarea::make('notes')
                    ->label(__('finance.payroll_records.actions.payment_notes'))
                    ->rows(2),
            ])
            ->action(function (PayrollRecord $record, array $data) {
                try {
                    if ($record->isCollection()) {
                        $receipt = FinancialReceiptService::recordFor(
                            FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
                            (int) $record->id,
                            [
                                'request_key' => $data['request_key'] ?? FinancialReceiptService::newRequestKey(),
                                'amount' => (float) $data['amount'],
                                'payment_method' => $data['payment_method'] ?? 'cash',
                                'notes' => $data['notes'] ?? null,
                            ],
                        );
                        PayrollCollectionNotification::receipt($receipt);

                        return;
                    }

                    PayrollDisbursementService::disburse($record, [
                        'request_key' => $data['request_key'] ?? PayrollDisbursementService::newRequestKey(),
                        'amount' => (float) $data['amount'],
                        'payment_date' => $data['payment_date'] ?? null,
                        'payment_method' => $data['payment_method'] ?? 'cash',
                        'notes' => $data['notes'] ?? null,
                        'confirm_reserved_deductions' => true,
                    ]);

                    Notification::make()
                        ->title(__('finance.payroll_records.notifications.disbursement_success_title'))
                        ->body(__('finance.payroll_records.notifications.disbursement_success_body'))
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    if ($record->isCollection()) {
                        Notification::make()
                            ->title(__('finance.payroll_records.notifications.collection_failed'))
                            ->body(PayrollCollectionResult::failureReason($e))
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('finance.payroll_records.notifications.disbursement_failed_title'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * @param  Collection<int, PayrollRecord>  $records
     * @param  array<string, mixed>  $data
     * @return array{succeeded: int, executed: int, pending: int, already_executed: int, failed: list<array{record_id: int, reason: string}>, skipped: int}
     */
    public static function executeBulkCollection(Collection $records, array $data): array
    {
        return PayrollSheetSubmissionService::collectRecords($records, $data);
    }

    protected static function activeOperationFilter(HasTable $livewire): ?string
    {
        $value = $livewire->getTableFilterState('operation_type')['value'] ?? null;

        return in_array($value, ['payroll', 'collection'], true) ? $value : null;
    }

    protected static function availableActionAmount(PayrollRecord $record): float
    {
        if ($record->isCollection()) {
            return $record->isManaged()
                ? (float) PayrollRecordFinancialService::collectionSummary($record)['available_to_settle']
                : (float) $record->remaining_amount;
        }

        return $record->isManaged()
            ? (float) PayrollRecordFinancialService::payrollSummary($record)['available_for_disbursement']
            : (float) $record->remaining_amount;
    }
}
