<?php

namespace App\Filament\Resources\InvoiceTypes\Schemas;

use App\Enums\GeneralStatus;
use App\Models\Invoice;
use App\Services\CompanyFormService;
use App\Services\Invoices\InvoiceTypeService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InvoiceTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('invoices.types_single'))
                    ->icon('heroicon-o-folder')
                    ->columns(2)
                    ->schema([
                        CompanyFormService::makeCompanySelect('company_id', __('invoices.fields.company'), false)
                            ->placeholder(__('invoices.placeholders.general_to_all')),

                        ...static::detailFields(),
                    ]),
            ]);
    }

    /**
     * Scoped invoice type select with inline quick-create and quick-edit modals for the invoice form.
     */
    public static function makeQuickManageSelect(): Select
    {
        return Select::make('invoice_type_id')
            ->label(__('invoices.fields.invoice_type'))
            ->options(function (callable $get, ?Invoice $record): array {
                $companyId = $get('company_id');
                $includeTypeId = ($record !== null && (int) $companyId === (int) $record->company_id)
                    ? $record->invoice_type_id
                    : null;

                return InvoiceTypeService::optionsForCompany(
                    companyId: $companyId,
                    onlyActive: true,
                    includeId: $includeTypeId,
                );
            })
            ->searchable()
            ->preload()
            ->live()
            ->rules([
                fn (callable $get, ?Invoice $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record): void {
                    if (blank($value)) {
                        return;
                    }

                    $companyId = $get('company_id');
                    $savedId = ($record !== null && (int) $companyId === (int) $record->company_id)
                        ? $record->invoice_type_id
                        : null;

                    if (! InvoiceTypeService::isValidSelectionForInvoice($value, $companyId, $savedId)) {
                        $fail(__('invoices.type_actions.invalid_type_for_company'));
                    }
                },
            ])
            ->createOptionAction(fn (Action $action): Action => $action
                ->visible(fn (?Invoice $record): bool => InvoiceTypeService::canCreate($record))
                ->authorize(fn (?Invoice $record): bool => InvoiceTypeService::canCreate($record))
                ->modalHeading(__('invoices.type_actions.create_heading'))
                ->modalWidth('2xl'))
            ->createOptionForm(fn (callable $get): array => static::quickManageFields($get('company_id')))
            ->createOptionUsing(function (array $data, callable $get, ?Invoice $record): ?int {
                $invoiceType = InvoiceTypeService::create($data, $record);
                $isSelectable = InvoiceTypeService::isSelectableForCompany($invoiceType, $get('company_id'));

                Notification::make()
                    ->title(__('invoices.type_actions.created_notification'))
                    ->body($isSelectable ? null : __('invoices.type_actions.not_selectable_for_invoice'))
                    ->success()
                    ->send();

                return $isSelectable ? $invoiceType->id : null;
            })
            ->suffixAction(static::makeEditAction());
    }

    /**
     * Fields for quick create/edit modals opened from the invoice form.
     *
     * @return array<int, Component>
     */
    public static function quickManageFields(mixed $defaultCompanyId = null): array
    {
        $canManageGlobal = InvoiceTypeService::canManageGlobal();
        $resolvedDefault = filled($defaultCompanyId) ? (int) $defaultCompanyId : CompanyFormService::getDefaultCompanyId();

        return [
            Grid::make(['default' => 1, 'md' => 2])
                ->schema([
                    Select::make('company_id')
                        ->label(__('invoices.fields.company'))
                        ->options(fn (): array => InvoiceTypeService::companySelectOptions())
                        ->default($resolvedDefault)
                        ->searchable()
                        ->preload()
                        ->required(! $canManageGlobal)
                        ->placeholder($canManageGlobal
                            ? __('invoices.placeholders.general_to_all')
                            : __('invoices.type_actions.select_company')),

                    ...static::detailFields(),
                ]),
        ];
    }

    private static function makeEditAction(): Action
    {
        return Action::make('edit_invoice_type')
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('invoices.type_actions.edit_tooltip'))
            ->visible(fn (callable $get, ?Invoice $record): bool => InvoiceTypeService::findEditable($get('invoice_type_id'), $record) !== null)
            ->authorize(fn (callable $get, ?Invoice $record): bool => InvoiceTypeService::findEditable($get('invoice_type_id'), $record) !== null)
            ->modalHeading(__('invoices.type_actions.edit_heading'))
            ->modalWidth('2xl')
            ->fillForm(fn (callable $get, ?Invoice $record): array => InvoiceTypeService::formData(
                InvoiceTypeService::findEditableOrFail($get('invoice_type_id'), $record)
            ))
            ->schema(fn (callable $get): array => static::quickManageFields($get('company_id')))
            ->action(function (array $data, callable $get, callable $set, Select $component, ?Invoice $record): void {
                $invoiceType = InvoiceTypeService::update(
                    InvoiceTypeService::findEditableOrFail($get('invoice_type_id'), $record),
                    $data,
                    $record,
                );
                $savedId = ($record !== null && (int) $get('company_id') === (int) $record->company_id)
                    ? $record->invoice_type_id
                    : null;
                $clearSelection = ! InvoiceTypeService::isSelectableForCompany($invoiceType, $get('company_id'), $savedId);

                if ($clearSelection) {
                    $set('invoice_type_id', null);
                }

                $component->refreshSelectedOptionLabel();

                Notification::make()
                    ->title(__('invoices.type_actions.updated_notification'))
                    ->body($clearSelection ? __('invoices.type_actions.not_selectable_for_invoice') : null)
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<int, Component>
     */
    private static function detailFields(): array
    {
        return [
            TextInput::make('name')
                ->label(__('invoices.fields.invoice_type'))
                ->placeholder(__('invoices.placeholders.type_name_example'))
                ->required()
                ->maxLength(255),

            TextInput::make('code')
                ->label(__('invoices.fields.code'))
                ->maxLength(50),

            Select::make('status')
                ->label(__('invoices.fields.status'))
                ->options(GeneralStatus::class)
                ->default(GeneralStatus::ACTIVE->value)
                ->required(),

            Textarea::make('description')
                ->label(__('invoices.fields.description'))
                ->rows(3)
                ->columnSpanFull(),
        ];
    }
}
