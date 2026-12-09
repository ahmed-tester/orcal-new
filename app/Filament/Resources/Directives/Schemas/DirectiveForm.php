<?php

namespace App\Filament\Resources\Directives\Schemas;

use App\Filament\Resources\DirectiveCategories\Schemas\DirectiveCategoryForm;
use App\Models\Directives\Directive;
use App\Models\Directives\DirectiveCategory;
use App\Services\Directives\DirectiveCategoryService;
use App\Services\DirectiveService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class DirectiveForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('directives.sections.directive_details'))
                    ->description(__('directives.sections.directive_details_desc'))
                    ->icon('heroicon-o-megaphone')
                    ->columns(2)
                    ->schema([
                        TextInput::make('title')
                            ->label(__('directives.fields.title'))
                            ->required()
                            ->maxLength(255)
                            ->columnSpanFull(),

                        Select::make('category_id')
                            ->label(__('directives.fields.category'))
                            ->options(fn (?Directive $record): array => DirectiveCategory::options(
                                onlyActive: true,
                                includeId: $record?->category_id,
                            ))
                            ->searchable()
                            ->preload()
                            ->required()
                            ->native(false)
                            ->live()
                            ->createOptionAction(fn (Action $action): Action => $action
                                ->visible(fn (?Directive $record): bool => DirectiveCategoryService::canCreate($record))
                                ->authorize(fn (?Directive $record): bool => DirectiveCategoryService::canCreate($record))
                                ->modalHeading(__('directives.category_actions.create_heading'))
                                ->modalWidth('2xl'))
                            ->createOptionForm(fn (): array => DirectiveCategoryForm::quickManageFields())
                            ->createOptionUsing(function (array $data, ?Directive $record): ?int {
                                $category = DirectiveCategoryService::create($data, $record);
                                $isSelectable = (bool) $category->is_active;

                                Notification::make()
                                    ->title(__('directives.category_actions.created_notification'))
                                    ->body($isSelectable ? null : __('directives.category_actions.choose_active_category'))
                                    ->success()
                                    ->send();

                                return $isSelectable ? $category->id : null;
                            })
                            ->suffixAction(static::makeEditCategoryAction())
                            ->columnSpan(1),

                        Toggle::make('is_active')
                            ->label(__('directives.fields.is_active'))
                            ->default(true)
                            ->columnSpan(1)
                            ->inline(false),

                        Textarea::make('description')
                            ->label(__('directives.fields.description'))
                            ->required()
                            ->rows(5)
                            ->columnSpanFull(),
                    ]),

                Section::make(__('directives.sections.target_audience'))
                    ->icon('heroicon-o-users')
                    ->columns(1)
                    ->schema([
                        ToggleButtons::make('target_type')
                            ->label(__('directives.fields.target_type'))
                            ->options([
                                Directive::TARGET_ALL => __('directives.targets.all'),
                                Directive::TARGET_SELECTED => __('directives.targets.selected'),
                            ])
                            ->icons([
                                Directive::TARGET_ALL => 'heroicon-o-user-group',
                                Directive::TARGET_SELECTED => 'heroicon-o-users',
                            ])
                            ->colors([
                                Directive::TARGET_ALL => 'info',
                                Directive::TARGET_SELECTED => 'warning',
                            ])
                            ->default(Directive::TARGET_ALL)
                            ->required()
                            ->live()
                            ->helperText(fn ($state): string => match ($state) {
                                Directive::TARGET_ALL => __('directives.helpers.target_all'),
                                Directive::TARGET_SELECTED => __('directives.helpers.target_selected'),
                                default => '',
                            }),

                        Select::make('selected_employee_ids')
                            ->label(__('directives.fields.employees'))
                            ->options(fn (): array => DirectiveService::getEmployeeSelectOptions())
                            ->multiple()
                            ->searchable()
                            ->native(false)
                            ->visible(fn ($get): bool => $get('target_type') === Directive::TARGET_SELECTED)
                            ->required(fn ($get): bool => $get('target_type') === Directive::TARGET_SELECTED),
                    ]),
            ]);
    }

    /**
     * Quick-edit suffix action for the currently selected directive category.
     */
    private static function makeEditCategoryAction(): Action
    {
        return Action::make('edit_directive_category')
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('directives.category_actions.edit_tooltip'))
            ->visible(fn (Select $component, callable $get, ?Directive $record): bool => ! $component->isDisabled()
                && DirectiveCategoryService::findEditable($get('category_id'), $record) !== null)
            ->authorize(fn (Select $component, callable $get, ?Directive $record): bool => ! $component->isDisabled()
                && DirectiveCategoryService::findEditable($get('category_id'), $record) !== null)
            ->modalHeading(__('directives.category_actions.edit_heading'))
            ->modalWidth('2xl')
            ->fillForm(fn (callable $get, ?Directive $record): array => DirectiveCategoryService::formData(
                DirectiveCategoryService::findEditableOrFail($get('category_id'), $record)
            ))
            ->schema(fn (): array => DirectiveCategoryForm::quickManageFields())
            ->action(function (array $data, callable $get, callable $set, Select $component, ?Directive $record): void {
                $category = DirectiveCategoryService::update(
                    DirectiveCategoryService::findEditableOrFail($get('category_id'), $record),
                    $data,
                    $record,
                );
                $clearSelection = ! $category->is_active && $category->id !== $record?->category_id;

                if ($clearSelection) {
                    $set('category_id', null);
                }

                $component->refreshSelectedOptionLabel();

                Notification::make()
                    ->title(__('directives.category_actions.updated_notification'))
                    ->body($clearSelection ? __('directives.category_actions.choose_active_category') : null)
                    ->success()
                    ->send();
            });
    }
}
