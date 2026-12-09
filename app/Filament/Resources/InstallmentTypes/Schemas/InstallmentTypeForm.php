<?php

namespace App\Filament\Resources\InstallmentTypes\Schemas;

use App\Enums\GeneralStatus;
use App\Enums\InstallmentCategory;
use App\Filament\Components\OrgSelect;
use App\Models\Installment;
use App\Services\CompanyFormService;
use App\Services\Installments\InstallmentTypeService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class InstallmentTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('finance.installment_types.sections.type_info'))
                    ->description(__('finance.installment_types.sections.type_info_desc'))
                    ->icon('heroicon-o-tag')
                    ->columns(2)
                    ->schema([
                        OrgSelect::company('company_id', __('finance.installment_types.fields.company'))
                            ->nullable(),

                        ...static::detailFields(InstallmentCategory::ADVANCES->value),
                    ]),
            ]);
    }

    /**
     * Scoped installment/advance type select with inline quick-create and quick-edit modals.
     */
    public static function makeQuickManageSelect(bool $isRequired = true): Select
    {
        return Select::make('installment_type_id')
            ->label(fn (callable $get): string => ($get('transaction_type') ?? 'installment') === 'advance'
                ? __('finance.installments.fields.advance_type')
                : __('finance.installments.fields.installment_type_only'))
            ->options(function (callable $get, ?Installment $record): array {
                $transactionType = (string) ($get('transaction_type') ?? 'installment');
                $companyId = ($get('beneficiary_type') ?? 'internal') === 'internal'
                    ? $get('company_id')
                    : null;

                return InstallmentTypeService::optionsForTransaction(
                    transactionType: $transactionType,
                    companyId: $companyId,
                    onlyActive: true,
                    includeId: static::resolveSavedTypeId($get, $record),
                );
            })
            ->searchable()
            ->preload()
            ->live()
            ->required($isRequired)
            ->rules([
                fn (callable $get, ?Installment $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record): void {
                    if (blank($value)) {
                        return;
                    }

                    $transactionType = (string) ($get('transaction_type') ?? 'installment');
                    $companyId = ($get('beneficiary_type') ?? 'internal') === 'internal'
                        ? $get('company_id')
                        : null;
                    $savedId = static::resolveSavedTypeId($get, $record);

                    if (! InstallmentTypeService::isValidSelectionForInstallment($value, $transactionType, $companyId, $savedId)) {
                        $fail(__('finance.installment_types.quick_actions.invalid_type_for_transaction'));
                    }
                },
            ])
            ->createOptionAction(fn (Action $action): Action => $action
                ->visible(fn (?Installment $record): bool => InstallmentTypeService::canCreate($record))
                ->authorize(fn (?Installment $record): bool => InstallmentTypeService::canCreate($record))
                ->modalHeading(__('finance.installment_types.quick_actions.create_heading'))
                ->modalWidth('2xl'))
            ->createOptionForm(fn (callable $get): array => static::quickManageFields(
                defaultCompanyId: ($get('beneficiary_type') ?? 'internal') === 'internal' ? $get('company_id') : null,
                defaultCategory: ($get('transaction_type') ?? 'installment') === 'advance'
                    ? InstallmentCategory::ADVANCES->value
                    : InstallmentCategory::OTHERS->value,
            ))
            ->createOptionUsing(function (array $data, callable $get, ?Installment $record): ?int {
                $type = InstallmentTypeService::create($data, $record);
                $transactionType = (string) ($get('transaction_type') ?? 'installment');
                $companyId = ($get('beneficiary_type') ?? 'internal') === 'internal'
                    ? $get('company_id')
                    : null;
                $isSelectable = InstallmentTypeService::isSelectableForTransaction($type, $transactionType, $companyId);

                Notification::make()
                    ->title(__('finance.installment_types.quick_actions.created_notification'))
                    ->body($isSelectable ? null : __('finance.installment_types.quick_actions.not_selectable_for_record'))
                    ->success()
                    ->send();

                return $isSelectable ? $type->id : null;
            })
            ->suffixAction(static::makeEditAction());
    }

    /**
     * Fields for quick create/edit modals opened from the installment form.
     *
     * @return array<int, Component>
     */
    public static function quickManageFields(
        mixed $defaultCompanyId = null,
        string $defaultCategory = InstallmentCategory::ADVANCES->value,
    ): array {
        $canManageGlobal = InstallmentTypeService::canManageGlobal();
        $resolvedDefault = filled($defaultCompanyId) ? (int) $defaultCompanyId : CompanyFormService::getDefaultCompanyId();

        return [
            Grid::make(['default' => 1, 'md' => 2])
                ->schema([
                    Select::make('company_id')
                        ->label(__('finance.installment_types.fields.company'))
                        ->options(fn (): array => InstallmentTypeService::companySelectOptions())
                        ->default($resolvedDefault)
                        ->searchable()
                        ->preload()
                        ->required(! $canManageGlobal)
                        ->placeholder($canManageGlobal
                            ? __('finance.installment_types.general_to_all')
                            : __('finance.installment_types.quick_actions.select_company')),

                    ...static::detailFields($defaultCategory),
                ]),
        ];
    }

    private static function makeEditAction(): Action
    {
        return Action::make('edit_installment_type')
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('finance.installment_types.quick_actions.edit_tooltip'))
            ->visible(fn (callable $get, ?Installment $record): bool => InstallmentTypeService::findEditable($get('installment_type_id'), $record) !== null)
            ->authorize(fn (callable $get, ?Installment $record): bool => InstallmentTypeService::findEditable($get('installment_type_id'), $record) !== null)
            ->modalHeading(__('finance.installment_types.quick_actions.edit_heading'))
            ->modalWidth('2xl')
            ->fillForm(fn (callable $get, ?Installment $record): array => InstallmentTypeService::formData(
                InstallmentTypeService::findEditableOrFail($get('installment_type_id'), $record)
            ))
            ->schema(fn (callable $get): array => static::quickManageFields(
                defaultCompanyId: ($get('beneficiary_type') ?? 'internal') === 'internal' ? $get('company_id') : null,
                defaultCategory: ($get('transaction_type') ?? 'installment') === 'advance'
                    ? InstallmentCategory::ADVANCES->value
                    : InstallmentCategory::OTHERS->value,
            ))
            ->action(function (array $data, callable $get, callable $set, Select $component, ?Installment $record): void {
                $type = InstallmentTypeService::update(
                    InstallmentTypeService::findEditableOrFail($get('installment_type_id'), $record),
                    $data,
                    $record,
                );
                $transactionType = (string) ($get('transaction_type') ?? 'installment');
                $companyId = ($get('beneficiary_type') ?? 'internal') === 'internal'
                    ? $get('company_id')
                    : null;
                $savedId = static::resolveSavedTypeId($get, $record);
                $clearSelection = ! InstallmentTypeService::isSelectableForTransaction($type, $transactionType, $companyId, $savedId);

                if ($clearSelection) {
                    $set('installment_type_id', null);
                }

                $component->refreshSelectedOptionLabel();

                Notification::make()
                    ->title(__('finance.installment_types.quick_actions.updated_notification'))
                    ->body($clearSelection ? __('finance.installment_types.quick_actions.not_selectable_for_record') : null)
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<int, Component>
     */
    private static function detailFields(string $defaultCategory): array
    {
        return [
            Select::make('category')
                ->label(__('finance.installment_types.fields.category'))
                ->options(InstallmentCategory::class)
                ->default($defaultCategory)
                ->required(),

            TextInput::make('name')
                ->label(__('finance.installment_types.fields.name'))
                ->placeholder(__('finance.installment_types.placeholders.name'))
                ->required()
                ->maxLength(255),

            Select::make('status')
                ->label(__('finance.installment_types.fields.status'))
                ->options(GeneralStatus::class)
                ->default(GeneralStatus::ACTIVE->value)
                ->required(),
        ];
    }

    /**
     * Retain the record's previously saved type only while transaction type, beneficiary type, and company remain unchanged.
     */
    private static function resolveSavedTypeId(callable $get, ?Installment $record): ?int
    {
        if ($record === null || $record->installment_type_id === null) {
            return null;
        }

        $transactionType = (string) ($get('transaction_type') ?? 'installment');
        $beneficiaryType = (string) ($get('beneficiary_type') ?? 'internal');
        $recordTransactionType = (string) ($record->transaction_type ?? 'installment');
        $recordBeneficiaryType = (string) ($record->beneficiary_type ?? 'internal');

        if ($transactionType !== $recordTransactionType || $beneficiaryType !== $recordBeneficiaryType) {
            return null;
        }

        if ($beneficiaryType === 'internal' && (int) $get('company_id') !== (int) $record->company_id) {
            return null;
        }

        return (int) $record->installment_type_id;
    }
}
