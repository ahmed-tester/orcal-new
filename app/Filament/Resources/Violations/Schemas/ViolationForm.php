<?php

namespace App\Filament\Resources\Violations\Schemas;

use App\Enums\ViolationPaymentStatus;
use App\Enums\ViolationStage;
use App\Filament\Resources\ViolationCategories\Schemas\ViolationCategoryForm;
use App\Filament\Resources\ViolationTypes\Schemas\ViolationTypeForm;
use App\Models\Company;
use App\Models\Violation;
use App\Services\CompanyFormService;
use App\Services\Violations\ViolationClassificationService;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ViolationForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                // 1. Company Information Section
                Section::make(__('violations.violations.sections.company_info'))
                    ->description(__('violations.violations.sections.company_info_desc'))
                    ->columns(4)
                    ->schema([
                        CompanyFormService::makeCompanySelect('company_id', __('violations.violations.fields.company'), true),

                        Placeholder::make('company_cr')
                            ->label(__('violations.violations.fields.commercial_registration'))
                            ->content(function (callable $get) {
                                $companyId = $get('company_id');
                                if (! $companyId) {
                                    return '-';
                                }
                                $company = Company::find($companyId);

                                return $company?->commercial_registration_number ?? '-';
                            }),

                        Placeholder::make('company_phone_display')
                            ->label(__('violations.violations.fields.company_phone'))
                            ->content(function (callable $get) {
                                $companyId = $get('company_id');
                                if (! $companyId) {
                                    return '-';
                                }
                                $company = Company::find($companyId);

                                return $company?->phone ?? '-';
                            }),

                        Placeholder::make('company_address_display')
                            ->label(__('violations.violations.fields.company_address'))
                            ->content(function (callable $get) {
                                $companyId = $get('company_id');
                                if (! $companyId) {
                                    return '-';
                                }
                                $company = Company::find($companyId);

                                return $company?->address ?? '-';
                            }),
                    ]),

                // 2. Violation Details Section
                Section::make(__('violations.violations.sections.violation_info'))
                    ->description(__('violations.violations.sections.violation_info_desc'))
                    ->columns(3)
                    ->schema([
                        Select::make('violation_category_id')
                            ->label(__('violations.violations.fields.category'))
                            ->options(fn (?Violation $record): array => ViolationClassificationService::categoryOptions(
                                onlyActive: true,
                                includeId: $record?->violation_category_id,
                            ))
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function ($state, callable $get, callable $set): void {
                                if (! ViolationClassificationService::typeBelongsToCategory($get('violation_type_id'), $state)) {
                                    $set('violation_type_id', null);
                                }
                            })
                            ->createOptionAction(fn (Action $action): Action => $action
                                ->visible(fn (?Violation $record): bool => ViolationClassificationService::canCreateCategory($record))
                                ->authorize(fn (?Violation $record): bool => ViolationClassificationService::canCreateCategory($record))
                                ->modalHeading(__('violations.quick_actions.create_category_heading'))
                                ->modalWidth('2xl'))
                            ->createOptionForm(fn (): array => ViolationCategoryForm::quickManageFields())
                            ->createOptionUsing(function (array $data, callable $set, ?Violation $record): ?int {
                                $category = ViolationClassificationService::createCategory($data, $record);
                                $isSelectable = (bool) $category->is_active;

                                if ($isSelectable) {
                                    $set('violation_type_id', null);
                                }

                                Notification::make()
                                    ->title(__('violations.quick_actions.category_created_notification'))
                                    ->body($isSelectable ? null : __('violations.quick_actions.choose_active_category'))
                                    ->success()
                                    ->send();

                                return $isSelectable ? $category->id : null;
                            })
                            ->suffixAction(static::makeEditCategoryAction())
                            ->required(),

                        Select::make('violation_type_id')
                            ->label(__('violations.violations.fields.type'))
                            ->options(function (callable $get, ?Violation $record): array {
                                $categoryId = $get('violation_category_id');
                                $includeTypeId = ($record !== null && (int) $categoryId === (int) $record->violation_category_id)
                                    ? $record->violation_type_id
                                    : null;

                                return ViolationClassificationService::typeOptions(
                                    categoryId: $categoryId,
                                    onlyActive: true,
                                    includeId: $includeTypeId,
                                );
                            })
                            ->searchable()
                            ->preload()
                            ->live()
                            ->rules([
                                fn (callable $get): Closure => function (string $attribute, $value, Closure $fail) use ($get): void {
                                    if (blank($value)) {
                                        return;
                                    }

                                    if (! ViolationClassificationService::typeBelongsToCategory($value, $get('violation_category_id'))) {
                                        $fail(__('violations.quick_actions.type_category_mismatch'));
                                    }
                                },
                            ])
                            ->createOptionAction(fn (Action $action): Action => $action
                                ->visible(fn (callable $get, ?Violation $record): bool => ViolationClassificationService::canCreateTypeForCategory($get('violation_category_id'), $record))
                                ->authorize(fn (callable $get, ?Violation $record): bool => ViolationClassificationService::canCreateTypeForCategory($get('violation_category_id'), $record))
                                ->modalHeading(__('violations.quick_actions.create_type_heading'))
                                ->modalWidth('2xl'))
                            ->createOptionForm(fn (): array => ViolationTypeForm::quickManageFields())
                            ->createOptionUsing(function (array $data, callable $get, ?Violation $record): ?int {
                                $type = ViolationClassificationService::createType($get('violation_category_id'), $data, $record);
                                $isSelectable = (bool) $type->is_active;

                                Notification::make()
                                    ->title(__('violations.quick_actions.type_created_notification'))
                                    ->body($isSelectable ? null : __('violations.quick_actions.choose_active_type'))
                                    ->success()
                                    ->send();

                                return $isSelectable ? $type->id : null;
                            })
                            ->suffixAction(static::makeEditTypeAction())
                            ->required(),

                        TextInput::make('external_violation_number')
                            ->label(__('violations.violations.fields.external_violation_number'))
                            ->placeholder(__('violations.violations.placeholders.external_number')),

                        DatePicker::make('violation_date')
                            ->label(__('violations.violations.fields.violation_date'))
                            ->default(now())
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set) {
                                if ($state) {
                                    $date = Carbon::parse($state);
                                    $set('correction_deadline', $date->copy()->addDays(14)->format('Y-m-d'));
                                    $set('objection_deadline', $date->copy()->addDays(60)->format('Y-m-d'));
                                    $set('grace_deadline', $date->copy()->addDays(90)->format('Y-m-d'));
                                }
                            }),

                        TextInput::make('issuing_authority')
                            ->label(__('violations.violations.fields.issuing_authority'))
                            ->placeholder(__('violations.violations.placeholders.issuing_authority'))
                            ->required(),

                        TextInput::make('violation_amount')
                            ->label(__('violations.violations.fields.violation_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, callable $get, callable $set) {
                                $paid = (float) ($get('paid_amount') ?? 0);
                                $total = (float) ($state ?? 0);
                                $set('remaining_amount', max(0, $total - $paid));
                            }),

                        Textarea::make('description')
                            ->label(__('violations.violations.fields.description'))
                            ->placeholder(__('violations.violations.placeholders.description'))
                            ->columnSpanFull()
                            ->rows(3),

                        FileUpload::make('attachment')
                            ->label(__('violations.violations.fields.attachment'))
                            ->disk('public')
                            ->directory('violations')
                            ->columnSpanFull(),
                    ]),

                // 3. Stages and Deadlines Section
                Section::make(__('violations.violations.sections.stages'))
                    ->description(__('violations.violations.sections.stages_desc'))
                    ->columns(3)
                    ->schema([
                        Select::make('stage')
                            ->label(__('violations.violations.fields.stage'))
                            ->options(ViolationStage::class)
                            ->default(ViolationStage::CORRECTION->value)
                            ->required(),

                        DatePicker::make('correction_deadline')
                            ->label(__('violations.violations.fields.correction_deadline'))
                            ->helperText(__('violations.violations.helpers.correction_deadline')),

                        DatePicker::make('objection_deadline')
                            ->label(__('violations.violations.fields.objection_deadline'))
                            ->helperText(__('violations.violations.helpers.objection_deadline')),

                        DatePicker::make('grace_deadline')
                            ->label(__('violations.violations.fields.grace_deadline'))
                            ->helperText(__('violations.violations.helpers.grace_deadline')),

                        DatePicker::make('legal_deadline')
                            ->label(__('violations.violations.fields.legal_deadline'))
                            ->helperText(__('violations.violations.helpers.legal_deadline')),

                        DatePicker::make('admin_execution_date')
                            ->label(__('violations.violations.fields.admin_execution_date')),
                    ]),

                // 4. Payment Status Section
                Section::make(__('violations.violations.sections.payment'))
                    ->description(__('violations.violations.sections.payment_desc'))
                    ->columns(3)
                    ->schema([
                        Select::make('payment_status')
                            ->label(__('violations.violations.fields.payment_status'))
                            ->options(ViolationPaymentStatus::class)
                            ->default(ViolationPaymentStatus::PENDING->value)
                            ->required(),

                        TextInput::make('paid_amount')
                            ->label(__('violations.violations.fields.paid_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->live()
                            ->afterStateUpdated(function ($state, callable $get, callable $set) {
                                $total = (float) ($get('violation_amount') ?? 0);
                                $paid = (float) ($state ?? 0);
                                $remaining = max(0, $total - $paid);
                                $set('remaining_amount', $remaining);

                                if ($remaining <= 0 && $total > 0) {
                                    $set('payment_status', ViolationPaymentStatus::PAID->value);
                                    $set('closure_date', now()->format('Y-m-d'));
                                } elseif ($paid > 0) {
                                    $set('payment_status', ViolationPaymentStatus::PARTIAL->value);
                                } else {
                                    $set('payment_status', ViolationPaymentStatus::PENDING->value);
                                }
                            }),

                        TextInput::make('remaining_amount')
                            ->label(__('violations.violations.fields.remaining_amount'))
                            ->numeric()
                            ->prefix('SAR')
                            ->default(0)
                            ->disabled()
                            ->dehydrated()
                            ->dehydrateStateUsing(fn ($state) => (float) ($state ?? 0))
                            ->helperText(__('violations.violations.helpers.remaining_amount')),

                        DatePicker::make('closure_date')
                            ->label(__('violations.violations.fields.closure_date')),

                        Textarea::make('notes')
                            ->label(__('violations.violations.fields.notes'))
                            ->placeholder(__('violations.violations.placeholders.notes'))
                            ->columnSpan(2)
                            ->rows(2),
                    ]),
            ]);
    }

    /**
     * Quick-edit suffix action for the currently selected violation category.
     */
    private static function makeEditCategoryAction(): Action
    {
        return Action::make('edit_violation_category')
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('violations.quick_actions.edit_category_tooltip'))
            ->visible(fn (callable $get, ?Violation $record): bool => ViolationClassificationService::findEditableCategory($get('violation_category_id'), $record) !== null)
            ->authorize(fn (callable $get, ?Violation $record): bool => ViolationClassificationService::findEditableCategory($get('violation_category_id'), $record) !== null)
            ->modalHeading(__('violations.quick_actions.edit_category_heading'))
            ->modalWidth('2xl')
            ->fillForm(fn (callable $get, ?Violation $record): array => ViolationClassificationService::categoryFormData(
                ViolationClassificationService::findEditableCategoryOrFail($get('violation_category_id'), $record)
            ))
            ->schema(fn (): array => ViolationCategoryForm::quickManageFields())
            ->action(function (array $data, callable $get, callable $set, Select $component, ?Violation $record): void {
                $category = ViolationClassificationService::updateCategory(
                    ViolationClassificationService::findEditableCategoryOrFail($get('violation_category_id'), $record),
                    $data,
                    $record,
                );
                $clearSelection = ! $category->is_active && $category->id !== $record?->violation_category_id;

                if ($clearSelection) {
                    $set('violation_category_id', null);
                    $set('violation_type_id', null);
                }

                $component->refreshSelectedOptionLabel();

                Notification::make()
                    ->title(__('violations.quick_actions.category_updated_notification'))
                    ->body($clearSelection ? __('violations.quick_actions.choose_active_category') : null)
                    ->success()
                    ->send();
            });
    }

    /**
     * Quick-edit suffix action for the currently selected violation type.
     */
    private static function makeEditTypeAction(): Action
    {
        return Action::make('edit_violation_type')
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('violations.quick_actions.edit_type_tooltip'))
            ->visible(fn (callable $get, ?Violation $record): bool => ViolationClassificationService::findEditableType(
                $get('violation_type_id'),
                $get('violation_category_id'),
                $record,
            ) !== null)
            ->authorize(fn (callable $get, ?Violation $record): bool => ViolationClassificationService::findEditableType(
                $get('violation_type_id'),
                $get('violation_category_id'),
                $record,
            ) !== null)
            ->modalHeading(__('violations.quick_actions.edit_type_heading'))
            ->modalWidth('2xl')
            ->fillForm(fn (callable $get, ?Violation $record): array => ViolationClassificationService::typeFormData(
                ViolationClassificationService::findEditableTypeOrFail(
                    $get('violation_type_id'),
                    $get('violation_category_id'),
                    $record,
                )
            ))
            ->schema(fn (): array => ViolationTypeForm::quickManageFields())
            ->action(function (array $data, callable $get, callable $set, Select $component, ?Violation $record): void {
                $type = ViolationClassificationService::updateType(
                    ViolationClassificationService::findEditableTypeOrFail(
                        $get('violation_type_id'),
                        $get('violation_category_id'),
                        $record,
                    ),
                    $data,
                    $record,
                );
                $clearSelection = ! $type->is_active && $type->id !== $record?->violation_type_id;

                if ($clearSelection) {
                    $set('violation_type_id', null);
                }

                $component->refreshSelectedOptionLabel();

                Notification::make()
                    ->title(__('violations.quick_actions.type_updated_notification'))
                    ->body($clearSelection ? __('violations.quick_actions.choose_active_type') : null)
                    ->success()
                    ->send();
            });
    }
}
