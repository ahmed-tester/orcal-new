<?php

namespace App\Filament\Resources\JobTitles\Schemas;

use App\Enums\GeneralStatus;
use App\Enums\JobTitleScope;
use App\Models\JobTitle;
use App\Services\CompanyFormService;
use App\Services\Employees\JobTitleService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

class JobTitleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('organization.job_titles.sections.info'))
                    ->columns(3)
                    ->schema([
                        Radio::make('title_scope')
                            ->label(__('organization.job_titles.fields.scope'))
                            ->options(JobTitleScope::class)
                            ->default(JobTitleScope::COMPANY->value)
                            ->inline()
                            ->live()
                            ->dehydrated(false)
                            ->afterStateHydrated(function ($component, $record): void {
                                $component->state($record?->isGlobal() ? JobTitleScope::GLOBAL->value : JobTitleScope::COMPANY->value);
                            })
                            ->afterStateUpdated(function ($state, callable $set): void {
                                $isGlobal = JobTitleScope::isGlobalValue($state);
                                $set('is_global', $isGlobal);
                                if ($isGlobal) {
                                    $set('company_id', null);
                                    $set('department_id', null);
                                    $set('parent_id', null);
                                }
                            })
                            ->columnSpanFull(),

                        Hidden::make('is_global')
                            ->default(false)
                            ->dehydrated(true),

                        CompanyFormService::makeCompanySelect('company_id', __('organization.job_titles.fields.company'))
                            ->visible(fn (callable $get): bool => ! JobTitleScope::isGlobalValue($get('title_scope')))
                            ->required(fn (callable $get): bool => ! JobTitleScope::isGlobalValue($get('title_scope'))),

                        CompanyFormService::makeDepartmentSelect('department_id', __('organization.job_titles.fields.department'))
                            ->visible(fn (callable $get): bool => ! JobTitleScope::isGlobalValue($get('title_scope')))
                            ->nullable(),

                        ...static::detailFields(),
                    ]),
            ]);
    }

    /**
     * Scoped job title select with inline quick-create and quick-edit modals for employee forms.
     *
     * @param  class-string<Model>  $employeeModel
     */
    public static function makeQuickManageSelect(
        string $employeeModel,
        ?string $label = null,
        ?Closure $extraCanManage = null,
        string $companyFieldName = 'company_id',
    ): Select {
        $canCreate = fn (?Model $record): bool => ($extraCanManage === null || (bool) $extraCanManage())
            && JobTitleService::canCreate($employeeModel, $record);

        return Select::make('job_title_id')
            ->label($label ?? __('employees.fields.job_title'))
            ->options(fn (callable $get, ?Model $record): array => JobTitleService::optionsForCompany(
                companyId: $get($companyFieldName),
                onlyActive: true,
                includeId: static::resolveSavedJobTitleId($get, $record, $companyFieldName),
            ))
            ->searchable()
            ->preload()
            ->live()
            ->rules([
                fn (callable $get, ?Model $record): Closure => function (string $attribute, $value, Closure $fail) use ($get, $record, $companyFieldName): void {
                    if (blank($value)) {
                        return;
                    }

                    $savedId = static::resolveSavedJobTitleId($get, $record, $companyFieldName);

                    if (! JobTitleService::isValidSelectionForEmployee($value, $get($companyFieldName), $savedId)) {
                        $fail(__('organization.job_titles.quick_actions.invalid_for_company'));
                    }
                },
            ])
            ->createOptionAction(fn (Action $action): Action => $action
                ->visible($canCreate)
                ->authorize($canCreate)
                ->modalHeading(__('organization.job_titles.quick_actions.create_heading'))
                ->modalWidth('3xl'))
            ->createOptionForm(fn (callable $get): array => static::quickManageFields($get($companyFieldName)))
            ->createOptionUsing(function (array $data, callable $get, ?Model $record) use ($employeeModel, $extraCanManage, $companyFieldName): ?int {
                if ($extraCanManage !== null && ! (bool) $extraCanManage()) {
                    abort(403);
                }

                $jobTitle = JobTitleService::create($data, $employeeModel, $record);
                $isSelectable = JobTitleService::isSelectableForCompany($jobTitle, $get($companyFieldName));

                Notification::make()
                    ->title(__('organization.job_titles.quick_actions.created_notification'))
                    ->body($isSelectable ? null : __('organization.job_titles.quick_actions.not_selectable_for_employee'))
                    ->success()
                    ->send();

                return $isSelectable ? $jobTitle->id : null;
            })
            ->suffixAction(static::makeEditAction($employeeModel, $extraCanManage, $companyFieldName));
    }

    /**
     * Compact modal fields for quick create/edit actions opened from employee forms.
     *
     * @return array<int, Component>
     */
    public static function quickManageFields(mixed $defaultCompanyId = null, ?JobTitle $jobTitle = null): array
    {
        $canManageGlobal = JobTitleService::canManageGlobal();
        $resolvedCompanyId = filled($defaultCompanyId) ? (int) $defaultCompanyId : CompanyFormService::getDefaultCompanyId();
        $defaultScope = $jobTitle?->isGlobal() ? JobTitleScope::GLOBAL->value : JobTitleScope::COMPANY->value;

        return [
            Grid::make(['default' => 1, 'md' => 3])
                ->schema([
                    Radio::make('title_scope')
                        ->label(__('organization.job_titles.fields.scope'))
                        ->options(JobTitleScope::class)
                        ->default($defaultScope)
                        ->inline()
                        ->live()
                        ->visible($canManageGlobal)
                        ->afterStateUpdated(function ($state, callable $set): void {
                            $isGlobal = JobTitleScope::isGlobalValue($state);
                            $set('is_global', $isGlobal);
                            if ($isGlobal) {
                                $set('company_id', null);
                                $set('department_id', null);
                                $set('parent_id', null);
                            }
                        })
                        ->columnSpanFull(),

                    Hidden::make('is_global')
                        ->default($jobTitle?->isGlobal() ?? false)
                        ->dehydrated(true),

                    Select::make('company_id')
                        ->label(__('organization.job_titles.fields.company'))
                        ->options(fn (): array => JobTitleService::companySelectOptions())
                        ->default($jobTitle !== null ? $jobTitle->company_id : $resolvedCompanyId)
                        ->searchable()
                        ->preload()
                        ->live()
                        ->visible(fn (callable $get): bool => ! $canManageGlobal || ! JobTitleScope::isGlobalValue($get('title_scope')))
                        ->required(fn (callable $get): bool => ! $canManageGlobal || ! JobTitleScope::isGlobalValue($get('title_scope')))
                        ->afterStateUpdated(function (callable $set): void {
                            $set('department_id', null);
                            $set('parent_id', null);
                        }),

                    Select::make('department_id')
                        ->label(__('organization.job_titles.fields.department'))
                        ->options(fn (callable $get): array => JobTitleService::departmentSelectOptions($get('company_id')))
                        ->searchable()
                        ->preload()
                        ->visible(fn (callable $get): bool => ! $canManageGlobal || ! JobTitleScope::isGlobalValue($get('title_scope')))
                        ->nullable(),

                    ...static::detailFields($jobTitle),
                ]),
        ];
    }

    /**
     * @param  class-string<Model>  $employeeModel
     */
    private static function makeEditAction(
        string $employeeModel,
        ?Closure $extraCanManage,
        string $companyFieldName,
    ): Action {
        $canEdit = fn (callable $get, ?Model $record): bool => ($extraCanManage === null || (bool) $extraCanManage())
            && JobTitleService::findEditable($get('job_title_id'), $employeeModel, $record) !== null;

        return Action::make('edit_job_title')
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('organization.job_titles.quick_actions.edit_tooltip'))
            ->visible($canEdit)
            ->authorize($canEdit)
            ->modalHeading(__('organization.job_titles.quick_actions.edit_heading'))
            ->modalWidth('3xl')
            ->fillForm(fn (callable $get, ?Model $record): array => JobTitleService::formData(
                JobTitleService::findEditableOrFail($get('job_title_id'), $employeeModel, $record)
            ))
            ->schema(fn (callable $get, ?Model $record): array => static::quickManageFields(
                $get($companyFieldName),
                JobTitleService::findEditable($get('job_title_id'), $employeeModel, $record),
            ))
            ->action(function (array $data, callable $get, callable $set, Select $component, ?Model $record) use ($employeeModel, $extraCanManage, $companyFieldName): void {
                if ($extraCanManage !== null && ! (bool) $extraCanManage()) {
                    abort(403);
                }

                $jobTitle = JobTitleService::update(
                    JobTitleService::findEditableOrFail($get('job_title_id'), $employeeModel, $record),
                    $data,
                    $employeeModel,
                    $record,
                );
                $savedId = static::resolveSavedJobTitleId($get, $record, $companyFieldName);
                $clearSelection = ! JobTitleService::isSelectableForCompany($jobTitle, $get($companyFieldName), $savedId);

                if ($clearSelection) {
                    $set('job_title_id', null);
                }

                $component->refreshSelectedOptionLabel();

                Notification::make()
                    ->title(__('organization.job_titles.quick_actions.updated_notification'))
                    ->body($clearSelection ? __('organization.job_titles.quick_actions.not_selectable_for_employee') : null)
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<int, Component>
     */
    private static function detailFields(?JobTitle $jobTitle = null): array
    {
        return [
            TextInput::make('name')
                ->label(__('organization.job_titles.fields.name'))
                ->placeholder(__('organization.job_titles.placeholders.name'))
                ->required()
                ->maxLength(255),

            TextInput::make('job_code')
                ->label(__('organization.job_titles.fields.job_code'))
                ->placeholder(__('organization.job_titles.placeholders.job_code'))
                ->nullable()
                ->maxLength(50)
                ->dehydrateStateUsing(fn ($state) => filled($state) ? trim((string) $state) : null),

            Select::make('parent_id')
                ->label(__('organization.job_titles.fields.parent'))
                ->options(fn (callable $get, ?Model $record) => app(JobTitleService::class)->getParentTitleOptions(
                    filled($get('company_id')) ? (int) $get('company_id') : null,
                    $jobTitle?->id ?? ($record instanceof JobTitle ? $record->id : null),
                    auth()->user(),
                    JobTitleScope::isGlobalValue($get('title_scope')),
                ))
                ->searchable()
                ->preload()
                ->nullable(),

            TextInput::make('sort_order')
                ->label(__('organization.job_titles.fields.sort_order'))
                ->numeric()
                ->default(0)
                ->dehydrateStateUsing(fn ($state) => (int) ($state ?? 0)),

            Select::make('status')
                ->label(__('organization.job_titles.fields.status'))
                ->options(GeneralStatus::class)
                ->default(GeneralStatus::ACTIVE->value)
                ->required(),

            Textarea::make('job_description')
                ->label(__('organization.job_titles.fields.job_description'))
                ->rows(2)
                ->columnSpanFull(),
        ];
    }

    private static function resolveSavedJobTitleId(callable $get, ?Model $record, string $companyFieldName): ?int
    {
        if ($record === null || empty($record->job_title_id)) {
            return null;
        }

        if ((int) $get($companyFieldName) !== (int) $record->company_id) {
            return null;
        }

        return (int) $record->job_title_id;
    }
}
