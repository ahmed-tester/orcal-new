<?php

namespace App\Filament\Resources\SaudiEmployees\Schemas;

use App\Enums\DepartmentScope;
use App\Models\Department;
use App\Services\Departments\DepartmentHierarchyService;
use App\Services\Employees\SaudiEmployeeDepartmentQuickAddService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class SaudiEmployeeDepartmentQuickAddActions
{
    public static function attachAdministrationQuickAdd(Select $select): Select
    {
        return $select
            ->createOptionAction(fn (Action $action): Action => $action
                ->visible(fn (): bool => SaudiEmployeeDepartmentQuickAddService::canQuickCreateAdministration())
                ->authorize(fn (): bool => SaudiEmployeeDepartmentQuickAddService::canQuickCreateAdministration())
                ->modalHeading(__('employees.role_access.quick_add_administration'))
                ->modalWidth('2xl'))
            ->createOptionForm(fn (): array => self::administrationQuickAddSchema())
            ->createOptionUsing(fn (array $data): int => self::executeQuickDepartmentCreate(
                fn (): Department => SaudiEmployeeDepartmentQuickAddService::quickCreateAdministration($data)
            ));
    }

    public static function attachMainDepartmentQuickAdd(Select $select): Select
    {
        return $select
            ->createOptionAction(fn (Action $action): Action => $action
                ->visible(fn (): bool => SaudiEmployeeDepartmentQuickAddService::canQuickCreateMainDepartment())
                ->authorize(fn (): bool => SaudiEmployeeDepartmentQuickAddService::canQuickCreateMainDepartment())
                ->modalHeading(__('employees.role_access.quick_add_main_department_only'))
                ->modalWidth('2xl'))
            ->createOptionForm(fn (callable $get): array => self::mainDepartmentQuickAddSchema($get))
            ->createOptionUsing(fn (array $data, callable $get): int => self::executeQuickDepartmentCreate(
                fn (): Department => SaudiEmployeeDepartmentQuickAddService::quickCreateLayer2MainDepartment(
                    $data,
                    $get('administration_id'),
                )
            ));
    }

    public static function attachSubDepartmentQuickAdd(Select $select): Select
    {
        return $select
            ->createOptionAction(fn (Action $action): Action => $action
                ->visible(fn (): bool => SaudiEmployeeDepartmentQuickAddService::canQuickCreateSubDepartment())
                ->authorize(fn (): bool => SaudiEmployeeDepartmentQuickAddService::canQuickCreateSubDepartment())
                ->disabled(fn (callable $get): bool => self::resolveSubDepartmentContextId($get) === null)
                ->tooltip(fn (callable $get): ?string => self::resolveSubDepartmentContextId($get) === null
                    ? __('employees.role_access.quick_add_sub_disabled_tooltip')
                    : null)
                ->modalHeading(__('employees.role_access.quick_add_sub_department'))
                ->modalWidth('2xl')
                ->modalSubmitAction(function (Action $action, callable $get): Action|false {
                    return SaudiEmployeeDepartmentQuickAddService::canSubmitQuickSubDepartment(self::resolveSubDepartmentContextId($get))
                        ? $action
                        : false;
                }))
            ->createOptionForm(fn (callable $get): array => self::subDepartmentQuickAddSchema($get))
            ->createOptionUsing(fn (array $data, callable $get): int => self::executeQuickDepartmentCreate(
                fn (): Department => SaudiEmployeeDepartmentQuickAddService::quickCreateSubDepartment(
                    $data,
                    self::resolveSubDepartmentContextId($get),
                )
            ));
    }

    private static function resolveSubDepartmentContextId(callable $get): ?int
    {
        if (filled($get('main_department_id'))) {
            return (int) $get('main_department_id');
        }

        if (filled($get('administration_id'))) {
            return (int) $get('administration_id');
        }

        return null;
    }

    /**
     * @return array<int, Component>
     */
    private static function administrationQuickAddSchema(): array
    {
        return [
            Grid::make(['default' => 1, 'sm' => 2])
                ->schema([
                    TextInput::make('name')
                        ->label(__('employees.role_access.quick_add_main_name_level1'))
                        ->required()
                        ->maxLength(255),

                    Textarea::make('description')
                        ->label(__('employees.role_access.quick_add_department_description'))
                        ->rows(1),

                    self::immediateEffectNotice(),
                ]),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private static function mainDepartmentQuickAddSchema(callable $get): array
    {
        $adminId = filled($get('administration_id')) ? (int) $get('administration_id') : null;
        $admin = SaudiEmployeeDepartmentQuickAddService::findActiveAdministration($adminId);

        return [
            Grid::make(['default' => 1, 'sm' => 2])
                ->schema([
                    $admin
                        ? self::fixedParentBadgePlaceholder(
                            'selected_administration_display',
                            __('employees.role_access.quick_add_sub_selected_admin'),
                            $admin->name,
                        )
                        : Select::make('parent_id')
                            ->label(__('employees.role_access.quick_add_main_parent'))
                            ->placeholder(__('employees.role_access.quick_add_main_parent_placeholder'))
                            ->options(fn (): array => SaudiEmployeeDepartmentQuickAddService::getAdministrationOptions())
                            ->searchable()
                            ->preload()
                            ->required(),

                    TextInput::make('name')
                        ->label(__('employees.role_access.quick_add_main_name_level2'))
                        ->required()
                        ->maxLength(255),

                    Textarea::make('description')
                        ->label(__('employees.role_access.quick_add_department_description'))
                        ->rows(1)
                        ->columnSpanFull(),

                    self::immediateEffectNotice(),
                ]),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private static function subDepartmentQuickAddSchema(callable $get): array
    {
        $mainId = self::resolveSubDepartmentContextId($get);
        $context = SaudiEmployeeDepartmentQuickAddService::resolveQuickSubDepartmentContext($mainId);

        if (! $context['valid']) {
            return [self::noticePlaceholder('sub_department_requires_main', __('employees.role_access.quick_add_sub_requires_main'), 'warning')];
        }

        if ($context['level'] === 1 && $context['layer2_options'] === []) {
            return [
                self::fixedParentBadgePlaceholder('selected_administration_display', __('employees.role_access.quick_add_sub_selected_admin'), $context['main_department']->name),
                self::noticePlaceholder('sub_department_no_main_children', __('employees.role_access.quick_add_sub_no_main_children'), 'warning'),
            ];
        }

        $formCompanyId = $get('company_id');
        $fixedParentId = $context['level'] === 2 ? (int) $context['main_department']->id : null;
        $fallbackParentId = (int) $context['main_department']->id;

        $fields = $context['level'] === 2
            ? [
                ...self::buildSubParentComponents($context, $formCompanyId, $fallbackParentId),
                TextInput::make('name')
                    ->label(__('employees.role_access.quick_add_sub_department_name'))
                    ->required()
                    ->maxLength(255),
                ...self::subDepartmentScopeFields($formCompanyId, $fixedParentId, $fallbackParentId),
                Textarea::make('description')
                    ->label(__('employees.role_access.quick_add_department_description'))
                    ->rows(1),
                self::immediateEffectNotice(),
            ]
            : [
                ...self::buildSubParentComponents($context, $formCompanyId, $fallbackParentId),
                ...self::subDepartmentScopeFields($formCompanyId, $fixedParentId, $fallbackParentId, [
                    TextInput::make('name')
                        ->label(__('employees.role_access.quick_add_sub_department_name'))
                        ->required()
                        ->maxLength(255),
                ]),
                Textarea::make('description')
                    ->label(__('employees.role_access.quick_add_department_description'))
                    ->rows(1)
                    ->columnSpanFull(),
                self::immediateEffectNotice(),
            ];

        return [
            Grid::make(['default' => 1, 'sm' => 2])->schema($fields),
        ];
    }

    /**
     * @param  array{valid: bool, main_department: ?Department, level: ?int, layer2_options: array<int, string>}  $context
     * @return array<int, Component>
     */
    private static function buildSubParentComponents(array $context, mixed $formCompanyId, int $fallbackParentId): array
    {
        if ($context['level'] === 2) {
            return [
                self::fixedParentBadgePlaceholder(
                    'fixed_parent_display',
                    __('employees.role_access.quick_add_sub_selected_main'),
                    $context['main_department']->name,
                ),
            ];
        }

        return [
            self::fixedParentBadgePlaceholder(
                'selected_administration_display',
                __('employees.role_access.quick_add_sub_selected_admin'),
                $context['main_department']->name,
            ),
            Select::make('parent_id')
                ->label(__('employees.role_access.quick_add_sub_parent'))
                ->placeholder(__('employees.role_access.quick_add_sub_parent_placeholder'))
                ->options($context['layer2_options'])
                ->searchable()
                ->preload()
                ->live()
                ->required()
                ->afterStateUpdated(fn ($state, callable $get, callable $set) => self::syncCompaniesForSelectedParent(
                    filled($state) ? (int) $state : $fallbackParentId,
                    $formCompanyId,
                    $get,
                    $set,
                )),
        ];
    }

    /**
     * @param  array<int, Component>  $leadingFieldsAfterScope
     * @return array<int, Component>
     */
    private static function subDepartmentScopeFields(
        mixed $formCompanyId,
        ?int $fixedParentId,
        int $fallbackParentId,
        array $leadingFieldsAfterScope = [],
    ): array {
        $defaultCompanyId = SaudiEmployeeDepartmentQuickAddService::resolveDefaultCompanyIdForQuickDepartment(
            $formCompanyId,
            parentId: $fixedParentId ?? $fallbackParentId,
        );

        $resolveCompanyOptions = function (callable $get) use ($fixedParentId, $fallbackParentId): array {
            $parentId = $fixedParentId ?? (filled($get('parent_id')) ? (int) $get('parent_id') : $fallbackParentId);

            return SaudiEmployeeDepartmentQuickAddService::getAuthorizedCompanyOptions(parentId: $parentId);
        };

        return [
            Radio::make('department_scope')
                ->label(__('organization.departments.scope.label'))
                ->options([
                    DepartmentScope::SINGLE->value => __('organization.departments.scope.single'),
                    DepartmentScope::SHARED->value => __('organization.departments.scope.shared'),
                ])
                ->default(DepartmentScope::SINGLE->value)
                ->inline()
                ->live()
                ->required()
                ->columnSpanFull()
                ->afterStateUpdated(function ($state, callable $set): void {
                    if (DepartmentScope::isShared($state)) {
                        $set('company_id', null);
                    } else {
                        $set('companies', []);
                    }
                }),

            ...$leadingFieldsAfterScope,

            Select::make('company_id')
                ->label(__('organization.departments.fields.company'))
                ->options($resolveCompanyOptions)
                ->default($defaultCompanyId)
                ->searchable()
                ->preload()
                ->visible(fn (callable $get): bool => DepartmentScope::isSingle($get('department_scope')))
                ->required(fn (callable $get): bool => DepartmentScope::isSingle($get('department_scope'))),

            Select::make('companies')
                ->label(__('organization.departments.fields.companies'))
                ->helperText(__('organization.departments.fields.companies_helper'))
                ->options($resolveCompanyOptions)
                ->multiple()
                ->searchable()
                ->preload()
                ->visible(fn (callable $get): bool => DepartmentScope::isShared($get('department_scope')))
                ->required(fn (callable $get): bool => DepartmentScope::isShared($get('department_scope'))),
        ];
    }

    private static function syncCompaniesForSelectedParent(int $parentId, mixed $formCompanyId, callable $get, callable $set): void
    {
        $allowedOptions = SaudiEmployeeDepartmentQuickAddService::getAuthorizedCompanyOptions(parentId: $parentId);

        $currentCompanyId = $get('company_id');
        if (! filled($currentCompanyId) || ! array_key_exists((int) $currentCompanyId, $allowedOptions)) {
            $set('company_id', SaudiEmployeeDepartmentQuickAddService::resolveDefaultCompanyIdForQuickDepartment(
                $formCompanyId,
                parentId: $parentId,
            ));
        }

        $currentCompanies = $get('companies');
        if (is_array($currentCompanies)) {
            $set('companies', array_values(array_intersect(
                array_map('intval', $currentCompanies),
                array_keys($allowedOptions),
            )));
        }
    }

    private static function executeQuickDepartmentCreate(Closure $creator): int
    {
        try {
            $department = $creator();
        } catch (ValidationException $exception) {
            Notification::make()
                ->title(collect($exception->errors())->flatten()->first() ?? __('employees.role_access.quick_add_department_failed'))
                ->danger()
                ->send();

            throw new Halt;
        }

        Notification::make()
            ->title(__('employees.role_access.quick_add_department_created', [
                'type' => DepartmentHierarchyService::levelLabel($department),
            ]))
            ->success()
            ->send();

        return (int) $department->id;
    }

    private static function immediateEffectNotice(): Placeholder
    {
        return self::noticePlaceholder(
            'immediate_effect_notice',
            __('employees.role_access.quick_add_immediate_effect_notice'),
            'info',
        )->columnSpanFull();
    }

    private static function fixedParentBadgePlaceholder(string $name, string $label, string $parentName): Placeholder
    {
        return Placeholder::make($name)
            ->label($label)
            ->content(fn (): HtmlString => new HtmlString(
                '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.75rem;border-radius:9999px;background:#eef4ff;color:#1e40af;font-size:0.85rem;font-weight:600;">'
                .e($parentName)
                .'</span>'
            ));
    }

    private static function noticePlaceholder(string $name, string $message, string $tone): Placeholder
    {
        $style = $tone === 'warning'
            ? 'background:#fff4e0;color:#7a5200;border:1px solid #ffd58a;'
            : 'background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe;';

        return Placeholder::make($name)
            ->hiddenLabel()
            ->content(fn (): HtmlString => new HtmlString(
                '<div style="'.$style.'padding:0.45rem 0.75rem;border-radius:0.5rem;font-size:0.8rem;font-weight:600;">'
                .e($message)
                .'</div>'
            ));
    }
}
