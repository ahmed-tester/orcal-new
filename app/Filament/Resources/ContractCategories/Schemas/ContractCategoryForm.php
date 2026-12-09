<?php

namespace App\Filament\Resources\ContractCategories\Schemas;

use App\Enums\OfferType;
use App\Models\ContractCategory;
use App\Models\Offer;
use App\Services\CompanyFormService;
use App\Services\ContractTemplateService;
use App\Services\Offers\ContractCategoryService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ContractCategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('contract_categories.single'))
                    ->description(__('contract_categories.sections.details_desc'))
                    ->icon('heroicon-o-tag')
                    ->columns(12)
                    ->schema(static::detailFields()),
            ]);
    }

    /**
     * Scoped contract category select with inline quick-create and quick-edit modals for the offer form.
     */
    public static function makeQuickManageSelect(): Select
    {
        return Select::make('contract_category_id')
            ->label(__('offers.fields.offer_type'))
            ->options(fn (callable $get, ?Offer $record): array => ContractCategoryService::optionsForCompany(
                companyId: $get('company_id'),
                onlyActive: true,
                includeId: static::resolveSavedCategoryId($get, $record),
            ))
            ->default(fn (callable $get): ?int => ContractCategoryService::defaultCategoryId(
                $get('company_id') ?? CompanyFormService::getDefaultCompanyId(),
            ))
            ->searchable()
            ->preload()
            ->required()
            ->live()
            ->rules([
                fn (callable $get, ?Offer $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record): void {
                    if (blank($value)) {
                        return;
                    }

                    $savedId = static::resolveSavedCategoryId($get, $record);

                    if (! ContractCategoryService::isValidSelectionForOffer($value, $get('company_id'), $savedId)) {
                        $fail(__('contract_categories.quick_actions.invalid_category_for_company'));
                    }
                },
            ])
            ->afterStateUpdated(function ($state, callable $get, callable $set, ?Offer $record): void {
                static::applyCategoryTemplateAndType(
                    $state,
                    $get,
                    $set,
                    $get('company_id'),
                    static::resolveSavedCategoryId($get, $record),
                );
            })
            ->createOptionAction(fn (Action $action): Action => $action
                ->visible(fn (?Offer $record): bool => ContractCategoryService::canCreate($record))
                ->authorize(fn (?Offer $record): bool => ContractCategoryService::canCreate($record))
                ->modalHeading(__('contract_categories.quick_actions.create_heading'))
                ->modalWidth('3xl'))
            ->createOptionForm(fn (callable $get): array => static::quickManageFields($get('company_id')))
            ->createOptionUsing(function (array $data, callable $get, ?Offer $record): ?int {
                $category = ContractCategoryService::create($data, $record);
                $isSelectable = ContractCategoryService::isSelectableForCompany($category, $get('company_id'));

                Notification::make()
                    ->title(__('contract_categories.quick_actions.created_notification'))
                    ->body($isSelectable ? null : __('contract_categories.quick_actions.not_selectable_for_offer'))
                    ->success()
                    ->send();

                return $isSelectable ? $category->id : null;
            })
            ->suffixAction(static::makeEditAction());
    }

    public static function clearSelection(callable $get, callable $set): void
    {
        static::replaceAutomaticTerms(null, $get, $set);
        $set('contract_category_id', null);
    }

    /**
     * Fields for quick create/edit modals opened from the offer form.
     *
     * @return array<int, Component>
     */
    public static function quickManageFields(mixed $defaultCompanyId = null, ?ContractCategory $category = null): array
    {
        $canManageGlobal = ContractCategoryService::canManageGlobal();
        $resolvedDefault = filled($defaultCompanyId) ? (int) $defaultCompanyId : CompanyFormService::getDefaultCompanyId();
        $isProtectedQuotation = $category?->isProtectedQuotation() ?? false;
        $lockGlobalQuotationCompany = $isProtectedQuotation && $category?->company_id === null;

        return [
            Grid::make(['default' => 1, 'md' => 12])
                ->schema([
                    Select::make('company_id')
                        ->label(__('contract_categories.fields.company'))
                        ->options(fn (): array => ContractCategoryService::companySelectOptions())
                        ->default($resolvedDefault)
                        ->searchable()
                        ->preload()
                        ->required(! $canManageGlobal)
                        ->disabled($lockGlobalQuotationCompany)
                        ->dehydrated()
                        ->placeholder($canManageGlobal
                            ? __('contract_categories.placeholders.general_to_all')
                            : __('contract_categories.quick_actions.select_company'))
                        ->columnSpan(['default' => 1, 'md' => 6]),

                    ...static::detailFields($isProtectedQuotation, modalLayout: true),
                ]),
        ];
    }

    private static function makeEditAction(): Action
    {
        return Action::make('edit_contract_category')
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('contract_categories.quick_actions.edit_tooltip'))
            ->visible(fn (callable $get, ?Offer $record): bool => ContractCategoryService::findEditable($get('contract_category_id'), $record) !== null)
            ->authorize(fn (callable $get, ?Offer $record): bool => ContractCategoryService::findEditable($get('contract_category_id'), $record) !== null)
            ->modalHeading(__('contract_categories.quick_actions.edit_heading'))
            ->modalWidth('3xl')
            ->fillForm(fn (callable $get, ?Offer $record): array => ContractCategoryService::formData(
                ContractCategoryService::findEditableOrFail($get('contract_category_id'), $record)
            ))
            ->schema(fn (callable $get, ?Offer $record): array => static::quickManageFields(
                $get('company_id'),
                ContractCategoryService::findEditable($get('contract_category_id'), $record),
            ))
            ->action(function (array $data, callable $get, callable $set, Select $component, ?Offer $record): void {
                $category = ContractCategoryService::update(
                    ContractCategoryService::findEditableOrFail($get('contract_category_id'), $record),
                    $data,
                    $record,
                );
                $savedId = static::resolveSavedCategoryId($get, $record);
                $clearSelection = ! ContractCategoryService::isSelectableForCompany($category, $get('company_id'), $savedId);

                if ($clearSelection) {
                    static::clearSelection($get, $set);
                }

                $component->refreshSelectedOptionLabel();

                Notification::make()
                    ->title(__('contract_categories.quick_actions.updated_notification'))
                    ->body($clearSelection ? __('contract_categories.quick_actions.not_selectable_for_offer') : null)
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<int, Component>
     */
    private static function detailFields(bool $isProtectedQuotation = false, bool $modalLayout = false): array
    {
        return [
            TextInput::make('name')
                ->label(__('contract_categories.fields.name'))
                ->placeholder(__('contract_categories.placeholders.name'))
                ->required()
                ->maxLength(255)
                ->columnSpan(['default' => $modalLayout ? 1 : 12, 'md' => 6]),

            TextInput::make('sort_order')
                ->label(__('contract_categories.fields.sort_order'))
                ->numeric()
                ->default(0)
                ->minValue(0)
                ->columnSpan(['default' => $modalLayout ? 1 : 6, 'md' => $modalLayout ? 6 : 3]),

            Toggle::make('is_active')
                ->label(__('contract_categories.fields.is_active'))
                ->default(true)
                ->inline(false)
                ->disabled($isProtectedQuotation)
                ->dehydrated()
                ->columnSpan(['default' => $modalLayout ? 1 : 6, 'md' => $modalLayout ? 6 : 3]),

            RichEditor::make('default_template')
                ->label(__('contract_categories.fields.default_template'))
                ->helperText(__('contract_categories.helpers.default_template'))
                ->toolbarButtons([
                    'bold',
                    'italic',
                    'underline',
                    'strike',
                    'h2',
                    'h3',
                    'bulletList',
                    'orderedList',
                    'table',
                    'undo',
                    'redo',
                ])
                ->columnSpanFull(),
        ];
    }

    private static function applyCategoryTemplateAndType(
        mixed $categoryId,
        callable $get,
        callable $set,
        mixed $companyId = null,
        ?int $savedId = null,
    ): void {
        if (blank($categoryId)) {
            static::replaceAutomaticTerms(null, $get, $set);

            return;
        }

        if (! ContractCategoryService::isValidSelectionForOffer($categoryId, $companyId, $savedId)) {
            return;
        }

        $category = ContractCategory::find((int) $categoryId);
        if (! $category) {
            return;
        }

        $template = $category->default_template ?: (filled($category->code)
            ? ContractTemplateService::getDefaultTemplate(strtolower($category->code))
            : null);
        static::replaceAutomaticTerms($template, $get, $set);

        $matchedType = ! empty($category->code) ? OfferType::tryFrom(strtolower($category->code)) : null;
        $set('offer_type', $matchedType?->value ?? OfferType::UNIFIED_CONTRACT->value);
    }

    private static function replaceAutomaticTerms(?string $template, callable $get, callable $set): void
    {
        $terms = $get('terms_and_conditions');
        $automaticTerms = $get('automatic_category_terms');

        if ($terms !== $automaticTerms && filled($terms) && $terms !== '<p></p>') {
            $set('automatic_category_terms', null);

            return;
        }

        $set('terms_and_conditions', $template);
        // Keep the editor's normalized value so an HTML template and its JSON document compare consistently.
        $set('automatic_category_terms', $get('terms_and_conditions'));
    }

    private static function resolveSavedCategoryId(callable $get, ?Offer $record): ?int
    {
        if ($record === null || $record->contract_category_id === null) {
            return null;
        }

        if ((int) $get('company_id') !== (int) $record->company_id) {
            return null;
        }

        return (int) $record->contract_category_id;
    }
}
