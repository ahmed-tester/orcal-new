<?php

namespace App\Filament\Resources\Invoices\Schemas;

use App\Enums\FinancialPaymentMethod;
use App\Enums\PaymentStatus;
use App\Filament\Resources\Customers\Schemas\CustomerForm;
use App\Filament\Resources\InvoiceTypes\Schemas\InvoiceTypeForm;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Financial\InvoiceEmployeeScopeService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class InvoiceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                static::makeInvoiceInfoSection(),
                static::makeItemsSection(),
                static::makePaymentInfoSection(),
            ]);
    }

    private static function makeInvoiceInfoSection(): Section
    {
        return Section::make(__('invoices.sections.invoice_info'))
            ->description(__('invoices.sections.invoice_info_desc'))
            ->icon('heroicon-o-document-text')
            ->columns(3)
            ->schema([
                TextInput::make('invoice_number')
                    ->label(__('invoices.fields.invoice_number'))
                    ->placeholder(__('invoices.placeholders.auto_generated'))
                    ->disabled()
                    ->dehydrated(),

                CompanyFormService::makeCompanySelect('company_id', __('invoices.fields.company'))
                    ->relationship(
                        name: 'company',
                        titleAttribute: 'trade_name',
                        modifyQueryUsing: fn (Builder $query, ?Invoice $record) => static::scopeCompanyOptions($query, $record),
                    ),
                CompanyFormService::makeBranchSelect('branch_id', __('invoices.fields.branch'))->live(),

                InvoiceTypeForm::makeQuickManageSelect(),

                CustomerForm::makeSelect(__('invoices.fields.customer'), Invoice::class),

                Select::make('employee_id')
                    ->label(__('invoices.fields.employee'))
                    ->options(fn (callable $get, ?Invoice $record): array => static::getEmployeeOptions(
                        is_numeric($get('company_id')) ? (int) $get('company_id') : null,
                        is_numeric($get('branch_id')) ? (int) $get('branch_id') : null,
                        $record,
                    ))
                    ->searchable()
                    ->preload(),

                DatePicker::make('issue_date')
                    ->label(__('invoices.fields.issue_date'))
                    ->default(now())
                    ->native(false)
                    ->required(),

                DatePicker::make('due_date')
                    ->label(__('invoices.fields.due_date'))
                    ->native(false),

                Select::make('created_by')
                    ->label(__('invoices.fields.created_by'))
                    ->options(fn (callable $get, ?Invoice $record): array => static::getCreatorOptions(
                        is_numeric($get('company_id')) ? (int) $get('company_id') : null,
                        is_numeric($get('branch_id')) ? (int) $get('branch_id') : null,
                        $record,
                    ))
                    ->default(fn () => auth()->user()?->employee ? auth()->id() : null)
                    ->searchable()
                    ->preload(),

                Hidden::make('creation_request_key')
                    ->default(fn () => FinancialReceiptService::newRequestKey())
                    ->dehydrated(false),

                Hidden::make('creation_received_amount_manually_edited')
                    ->default(false)
                    ->dehydrated(false),

                Toggle::make('is_paid_by_applicant')
                    ->label(__('invoices.fields.is_paid_by_applicant'))
                    ->default(false)
                    ->live()
                    ->inline(false)
                    ->disabled(fn (string $operation): bool => $operation !== 'create')
                    ->afterStateUpdated(function ($state, callable $set, callable $get, string $operation): void {
                        $set('creation_received_amount_manually_edited', false);

                        if ($state) {
                            $total = round((float) ($get('total_amount') ?: 0), 2);
                            $set('creation_received_amount', $total > 0 ? $total : null);
                        } else {
                            $set('creation_received_amount', null);
                        }

                        if ($operation === 'create') {
                            static::syncCreationPaymentPreview($set, $get);
                        }
                    }),

                TextInput::make('creation_received_amount')
                    ->label(__('invoices.fields.received_amount'))
                    ->numeric()
                    ->minValue(0.01)
                    ->prefix(__('services_tracking.currency_sar'))
                    ->live(debounce: 350)
                    ->afterStateUpdated(function ($state, callable $set, callable $get, string $operation): void {
                        $set('creation_received_amount_manually_edited', filled($state));

                        if ($operation === 'create') {
                            static::syncCreationPaymentPreview($set, $get);
                        }
                    })
                    ->visible(fn (callable $get, string $operation): bool => $operation === 'create' && (bool) $get('is_paid_by_applicant'))
                    ->required(fn (callable $get, string $operation): bool => $operation === 'create' && (bool) $get('is_paid_by_applicant'))
                    ->dehydrated(false),

                Select::make('creation_payment_method')
                    ->label(__('financial.fields.payment_method'))
                    ->options(FinancialPaymentMethod::class)
                    ->default(FinancialPaymentMethod::CASH->value)
                    ->live()
                    ->afterStateUpdated(function (callable $set, callable $get, string $operation): void {
                        if ($operation === 'create') {
                            static::syncCreationPaymentPreview($set, $get);
                        }
                    })
                    ->visible(fn (callable $get, string $operation): bool => $operation === 'create' && (bool) $get('is_paid_by_applicant'))
                    ->required(fn (callable $get, string $operation): bool => $operation === 'create' && (bool) $get('is_paid_by_applicant'))
                    ->dehydrated(false),
            ]);
    }

    private static function makeItemsSection(): Section
    {
        return Section::make(__('invoices.sections.items'))
            ->description(__('invoices.sections.items_desc'))
            ->icon('heroicon-o-list-bullet')
            ->schema([
                Repeater::make('items')
                    ->relationship('items')
                    ->label(__('invoices.sections.items'))
                    ->addActionLabel(__('invoices.fields.add_item'))
                    ->disabled(fn ($record): bool => $record !== null && ($record->isServiceMirror() || $record->hasFinancialImpact()))
                    ->live()
                    ->afterStateUpdated(function (?array $state, callable $set, callable $get): void {
                        static::syncInvoiceTotals($state ?? [], $set, $get);
                    })
                    ->columns(6)
                    ->schema([
                        Select::make('service_id')
                            ->label(__('invoices.fields.service'))
                            ->options(fn (callable $get, ?string $state) => CompanyFormService::getAvailableServiceOptions($get('../../company_id'), $state))
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set, callable $get): void {
                                if ($service = Service::find($state)) {
                                    $set('item_name', $service->name);
                                    $set('unit_price', $service->price);
                                    static::recalculateItemRow($set, $get, unitPrice: (float) $service->price);
                                }
                            })
                            ->columnSpan(2),

                        TextInput::make('item_name')
                            ->label(__('invoices.fields.item_name'))
                            ->required()
                            ->columnSpan(2),

                        TextInput::make('quantity')
                            ->label(__('invoices.fields.quantity'))
                            ->numeric()
                            ->default(1)
                            ->minValue(0.01)
                            ->live(debounce: 350)
                            ->afterStateUpdated(function ($state, callable $set, callable $get): void {
                                static::recalculateItemRow($set, $get, quantity: (float) ($state ?: 0));
                            })
                            ->required()
                            ->columnSpan(1),

                        TextInput::make('unit_price')
                            ->label(__('invoices.fields.unit_price'))
                            ->numeric()
                            ->default(0)
                            ->minValue(0)
                            ->live(debounce: 350)
                            ->afterStateUpdated(function ($state, callable $set, callable $get): void {
                                static::recalculateItemRow($set, $get, unitPrice: (float) ($state ?: 0));
                            })
                            ->required()
                            ->columnSpan(1),

                        TextInput::make('tax_rate')
                            ->label(__('invoices.fields.tax_rate'))
                            ->numeric()
                            ->default(0)
                            ->suffix('%')
                            ->live(debounce: 350)
                            ->afterStateUpdated(function ($state, callable $set, callable $get): void {
                                static::recalculateItemRow($set, $get, taxRate: (float) ($state ?: 0));
                            })
                            ->columnSpan(1),

                        TextInput::make('tax_amount')
                            ->label(__('invoices.fields.tax_amount'))
                            ->numeric()
                            ->default(0)
                            ->readOnly()
                            ->columnSpan(1),

                        TextInput::make('total_amount')
                            ->label(__('invoices.fields.item_total'))
                            ->numeric()
                            ->default(0)
                            ->readOnly()
                            ->columnSpan(1),

                        TextInput::make('notes')
                            ->label(__('invoices.fields.notes'))
                            ->placeholder(__('invoices.placeholders.item_notes'))
                            ->columnSpan(3),
                    ])
                    ->collapsible()
                    ->columnSpanFull(),
            ]);
    }

    private static function makePaymentInfoSection(): Section
    {
        return Section::make(__('invoices.sections.payment_info'))
            ->description(__('invoices.sections.payment_info_desc'))
            ->icon('heroicon-o-banknotes')
            ->columns(4)
            ->schema([
                TextInput::make('total_amount')
                    ->label(__('invoices.fields.total_amount'))
                    ->numeric()
                    ->prefix('SAR')
                    ->default(0)
                    ->minValue(0)
                    ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                    ->live()
                    ->afterStateUpdated(function ($state, callable $set, callable $get, string $operation): void {
                        if ($operation === 'create') {
                            static::syncCreationPaymentPreview($set, $get);

                            return;
                        }

                        $total = (float) ($state ?: 0);
                        $paid = (float) ($get('paid_amount') ?: 0);
                        $remaining = max(0, $total - $paid);
                        $set('remaining_amount', $remaining);

                        if ($paid >= $total && $total > 0) {
                            $set('payment_status', PaymentStatus::PAID);
                        } elseif ($paid > 0) {
                            $set('payment_status', PaymentStatus::PARTIALLY_PAID);
                        } else {
                            $set('payment_status', PaymentStatus::UNPAID);
                        }
                    })
                    ->required(),

                TextInput::make('paid_amount')
                    ->label(__('invoices.fields.paid_amount'))
                    ->numeric()
                    ->prefix('SAR')
                    ->default(0)
                    ->disabled()
                    ->dehydrated(false)
                    ->helperText(__('invoices.notices.receipt_derived')),

                TextInput::make('remaining_amount')
                    ->label(__('invoices.fields.remaining_amount'))
                    ->numeric()
                    ->prefix('SAR')
                    ->default(0)
                    ->disabled()
                    ->dehydrated(false),

                Select::make('payment_status')
                    ->label(__('invoices.fields.payment_status'))
                    ->options(PaymentStatus::class)
                    ->default(PaymentStatus::UNPAID)
                    ->disabled()
                    ->dehydrated(false),

                Textarea::make('notes')
                    ->label(__('invoices.fields.notes'))
                    ->rows(2)
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Recalculate a single repeater row's tax and total and propagate to invoice totals.
     */
    private static function recalculateItemRow(
        callable $set,
        callable $get,
        ?float $quantity = null,
        ?float $unitPrice = null,
        ?float $taxRate = null,
    ): void {
        $qty = $quantity ?? (float) ($get('quantity') ?: 0);
        $price = $unitPrice ?? (float) ($get('unit_price') ?: 0);
        $rate = $taxRate ?? (float) ($get('tax_rate') ?: 0);

        $amounts = InvoiceItem::calculateAmounts($qty, $price, $rate);

        $set('subtotal', $amounts['subtotal']);
        $set('tax_amount', $amounts['tax_amount']);
        $set('total_amount', $amounts['total_amount']);

        static::syncInvoiceTotals($get('../../items') ?? [], $set, $get, '../../');
    }

    /**
     * Sum all repeater items and update invoice-level total_amount and remaining_amount.
     */
    private static function syncInvoiceTotals(array $items, callable $set, callable $get, string $prefix = ''): void
    {
        $itemsTotal = 0.0;
        foreach ($items as $item) {
            $qty = (float) ($item['quantity'] ?? 0);
            $price = (float) ($item['unit_price'] ?? 0);
            $rate = (float) ($item['tax_rate'] ?? 0);
            $itemsTotal += InvoiceItem::calculateAmounts($qty, $price, $rate)['total_amount'];
        }

        $itemsTotal = round($itemsTotal, 2);
        $set($prefix.'total_amount', $itemsTotal);

        if ((bool) $get($prefix.'is_paid_by_applicant') && ! (bool) $get($prefix.'creation_received_amount_manually_edited')) {
            $set($prefix.'creation_received_amount', $itemsTotal > 0 ? $itemsTotal : null);
        }

        if ($get($prefix.'creation_request_key') !== null) {
            static::syncCreationPaymentPreview($set, $get, $prefix);

            return;
        }

        $paid = (float) ($get($prefix.'paid_amount') ?: 0);
        $set($prefix.'remaining_amount', max(0, $itemsTotal - $paid));
    }

    private static function syncCreationPaymentPreview(callable $set, callable $get, string $prefix = ''): void
    {
        $total = round(max(0, (float) ($get($prefix.'total_amount') ?: 0)), 2);
        $isPaid = (bool) $get($prefix.'is_paid_by_applicant');
        $rawMethod = $get($prefix.'creation_payment_method');
        $method = $rawMethod instanceof FinancialPaymentMethod ? $rawMethod->value : (string) $rawMethod;
        $isCash = $method === FinancialPaymentMethod::CASH->value;

        $paid = ($isPaid && $isCash)
            ? round(min($total, max(0, (float) ($get($prefix.'creation_received_amount') ?: 0))), 2)
            : 0.0;

        $remaining = round(max(0, $total - $paid), 2);
        $status = match (true) {
            $paid >= $total && $total > 0 => PaymentStatus::PAID,
            $paid > 0 => PaymentStatus::PARTIALLY_PAID,
            default => PaymentStatus::UNPAID,
        };

        $set($prefix.'paid_amount', $paid);
        $set($prefix.'remaining_amount', $remaining);
        $set($prefix.'payment_status', $status);
    }

    public static function scopeCompanyOptions(Builder $query, ?Invoice $record = null): Builder
    {
        $user = auth()->user();
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        $ability = $record !== null ? 'update_invoice' : 'create_invoice';

        return app(CompanyAuthorizationService::class)->scopeForAbility(
            $query,
            $user,
            $ability,
            'companies.id',
            null,
            null,
            delegatedByPolicy: true,
        );
    }

    /**
     * @return array<int, string>
     */
    public static function getEmployeeOptions(?int $companyId, ?int $branchId = null, ?Invoice $record = null): array
    {
        return InvoiceEmployeeScopeService::getEmployeeOptions($companyId, $branchId, $record);
    }

    /**
     * @return array<int, string>
     */
    public static function getCreatorOptions(?int $companyId, ?int $branchId = null, ?Invoice $record = null): array
    {
        return InvoiceEmployeeScopeService::getCreatorOptions($companyId, $branchId, $record);
    }

    public static function assertEmployeeBelongsToScope(
        ?int $employeeId,
        ?int $companyId,
        ?int $branchId,
        User $user,
    ): void {
        InvoiceEmployeeScopeService::assertEmployeeBelongsToScope($employeeId, $companyId, $branchId, $user);
    }
}
