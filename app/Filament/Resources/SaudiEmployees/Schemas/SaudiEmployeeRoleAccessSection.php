<?php

namespace App\Filament\Resources\SaudiEmployees\Schemas;

use App\Models\Department;
use App\Models\JobTitle;
use App\Services\CompanyFormService;
use App\Services\Employees\SaudiEmployeeRoleAccessService;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Illuminate\Support\HtmlString;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class SaudiEmployeeRoleAccessSection
{
    public static function make(): Section
    {
        $canManage = fn (): bool => SaudiEmployeeRoleAccessService::canManageRolesAndPermissions(auth()->user());
        $permissionCards = self::buildPermissionCards($canManage);

        return Section::make(__('employees.role_access.section_title'))
            ->description(__('employees.role_access.section_desc'))
            ->icon('heroicon-o-shield-check')
            ->columns(1)
            ->headerActions([
                Action::make('reset_role_defaults')
                    ->label(__('employees.role_access.reset_to_role_defaults'))
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->size('sm')
                    ->visible($canManage)
                    ->action(function (callable $get, callable $set): void {
                        $roles = $get('roles');
                        $roles = is_array($roles) ? $roles : [];

                        if ($roles === []) {
                            Notification::make()
                                ->title(__('employees.role_access.reset_no_role'))
                                ->danger()
                                ->send();

                            return;
                        }

                        self::applyRolePermissionsToForm($roles, $set);

                        Notification::make()
                            ->title(__('employees.role_access.reset_done'))
                            ->success()
                            ->send();
                    }),
            ])
            ->schema([
                Placeholder::make('role_access_lock_notice')
                    ->hiddenLabel()
                    ->visible(fn (): bool => ! $canManage())
                    ->content(fn (): HtmlString => new HtmlString(
                        '<div style="background:#fff4e0;color:#7a5200;border:1px solid #ffd58a;padding:0.65rem 0.9rem;border-radius:0.5rem;font-size:0.875rem;font-weight:600;">'
                        .e(__('employees.role_access.lock_notice'))
                        .'</div>'
                    )),

                Grid::make(['default' => 1, 'md' => 3])
                    ->schema([
                        Select::make('roles')
                            ->label(__('employees.fields.job_title'))
                            ->options(fn (): array => SaudiEmployeeRoleAccessService::getEditableRoleOptions())
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->live()
                            ->placeholder(__('employees.role_access.job_title_placeholder'))
                            ->disabled(fn (): bool => ! $canManage())
                            ->afterStateUpdated(function ($state, callable $set): void {
                                self::applyRolePermissionsToForm(is_array($state) ? $state : [], $set);
                            })
                            ->createOptionForm(fn (): array => $canManage() ? [
                                TextInput::make('name')
                                    ->label(__('employees.role_access.quick_add_role_name'))
                                    ->helperText(__('employees.role_access.quick_add_role_helper'))
                                    ->required()
                                    ->maxLength(255)
                                    ->unique(Role::class, 'name', ignoreRecord: false),
                            ] : [])
                            ->createOptionUsing(function (array $data, callable $get, $livewire): string {
                                $role = Role::create([
                                    'name' => trim((string) $data['name']),
                                    'guard_name' => 'web',
                                ]);

                                $livewireData = is_array($livewire->data ?? null) ? $livewire->data : [];
                                $selectedPerms = [];
                                foreach (array_keys(SaudiEmployeeRoleAccessService::getPermissionGroups()) as $groupKey) {
                                    $vals = $livewireData["perm_group_{$groupKey}"] ?? $get("perm_group_{$groupKey}");
                                    if (is_array($vals)) {
                                        foreach ($vals as $perm) {
                                            $selectedPerms[$perm] = true;
                                        }
                                    }
                                }

                                if ($selectedPerms !== []) {
                                    $valid = Permission::query()
                                        ->whereIn('name', array_keys($selectedPerms))
                                        ->pluck('name')
                                        ->all();
                                    $role->syncPermissions($valid);
                                }

                                return $role->name;
                            })
                            ->suffixAction(self::makeEditRoleAction()),

                        SaudiEmployeeDepartmentQuickAddActions::attachAdministrationQuickAdd(
                            Select::make('administration_id')
                                ->label(__('employees.role_access.administration'))
                                ->placeholder(__('employees.role_access.administration_placeholder'))
                                ->options(fn (): array => SaudiEmployeeRoleAccessService::getAdministrationOptions())
                                ->searchable()
                                ->preload()
                                ->live()
                                ->dehydrated(false)
                                ->disabled(fn (): bool => ! $canManage())
                                ->afterStateUpdated(function (callable $set): void {
                                    $set('main_department_id', null);
                                    $set('department_id', null);
                                }),
                        ),

                        SaudiEmployeeDepartmentQuickAddActions::attachMainDepartmentQuickAdd(
                            Select::make('main_department_id')
                                ->label(__('employees.role_access.main_department'))
                                ->placeholder(fn (callable $get): string => $get('administration_id')
                                    ? __('employees.role_access.main_department_choose')
                                    : __('employees.role_access.main_department_placeholder'))
                                ->options(fn (callable $get): array => SaudiEmployeeRoleAccessService::getLayer2MainDepartmentOptions(
                                    filled($get('administration_id')) ? (int) $get('administration_id') : null
                                ))
                                ->searchable()
                                ->preload()
                                ->live()
                                ->dehydrated(false)
                                ->disabled(fn (): bool => ! $canManage())
                                ->afterStateUpdated(function ($state, callable $get, callable $set): void {
                                    if (filled($state) && blank($get('administration_id'))) {
                                        $parentId = Department::whereKey((int) $state)->value('parent_id');
                                        if ($parentId) {
                                            $set('administration_id', (int) $parentId);
                                        }
                                    }

                                    $set('department_id', null);
                                }),
                        ),

                        SaudiEmployeeDepartmentQuickAddActions::attachSubDepartmentQuickAdd(
                            Select::make('department_id')
                                ->label(__('employees.role_access.sub_department'))
                                ->placeholder(fn (callable $get): string => ($get('main_department_id') || $get('administration_id'))
                                    ? __('employees.role_access.sub_department_choose')
                                    : __('employees.role_access.sub_department_placeholder'))
                                ->options(fn (callable $get): array => SaudiEmployeeRoleAccessService::getSubDepartmentOptions(
                                    filled($get('main_department_id')) ? (int) $get('main_department_id') : null,
                                    filled($get('administration_id')) ? (int) $get('administration_id') : null,
                                ))
                                ->getOptionLabelUsing(fn ($value): ?string => $value ? Department::whereKey($value)->value('name') : null)
                                ->searchable()
                                ->preload()
                                ->live()
                                ->disabled(fn (): bool => ! $canManage())
                                ->afterStateUpdated(function ($state, callable $get, callable $set): void {
                                    if (! filled($state)) {
                                        return;
                                    }

                                    $hierarchy = SaudiEmployeeRoleAccessService::resolveHierarchySelection((int) $state);
                                    if (! $hierarchy['main_department_id']) {
                                        return;
                                    }

                                    if ($hierarchy['administration_id'] && blank($get('administration_id'))) {
                                        $set('administration_id', $hierarchy['administration_id']);
                                    }
                                    if (blank($get('main_department_id'))) {
                                        $set('main_department_id', $hierarchy['main_department_id']);
                                    }
                                }),
                        ),

                        CompanyFormService::makeJobTitleSelect(label: __('employees.role_access.role_system'))
                            ->placeholder(__('employees.role_access.role_placeholder'))
                            ->live()
                            ->disabled(fn (): bool => ! $canManage())
                            ->createOptionForm(fn (): array => $canManage() ? [
                                TextInput::make('name')
                                    ->label(__('employees.role_access.quick_add_job_title_name'))
                                    ->required()
                                    ->maxLength(255),
                            ] : [])
                            ->createOptionUsing(function (array $data, callable $get): int {
                                $companyId = $get('company_id');
                                $jobTitle = JobTitle::create([
                                    'name' => trim((string) $data['name']),
                                    'company_id' => $companyId ?: null,
                                    'is_global' => empty($companyId),
                                    'status' => 'active',
                                ]);

                                return $jobTitle->id;
                            }),

                        TextInput::make('user_password')
                            ->label(__('employees.fields.password_login'))
                            ->password()
                            ->revealable()
                            ->placeholder(__('employees.fields.password_login_placeholder'))
                            ->disabled(fn (): bool => ! $canManage()),
                    ]),

                Placeholder::make('department_companies_preview')
                    ->label(__('employees.role_access.department_companies_title'))
                    ->content(fn (callable $get): HtmlString => self::formatDepartmentCompaniesPreview($get('department_id'))),

                Section::make(__('employees.role_access.permissions_title'))
                    ->compact()
                    ->schema($permissionCards),

                Placeholder::make('role_access_summary')
                    ->label(__('employees.role_access.summary_title'))
                    ->content(fn (callable $get): HtmlString => self::formatRoleAccessSummary($get)),
            ]);
    }

    private static function makeEditRoleAction(): Action
    {
        $canEditRole = fn (): bool => SaudiEmployeeRoleAccessService::canUpdateSystemRole(auth()->user());

        return Action::make('edit_role')
            ->label(__('employees.role_access.quick_edit_role'))
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('employees.role_access.quick_edit_role'))
            ->color('gray')
            ->visible($canEditRole)
            ->authorize($canEditRole)
            ->modalHeading(__('employees.role_access.quick_edit_role'))
            ->modalWidth('4xl')
            ->fillForm(fn (callable $get): array => self::fillEditRoleFormState($get('roles')))
            ->schema([
                Grid::make(['default' => 1, 'md' => 2])
                    ->schema([
                        Select::make('target_role')
                            ->label(__('employees.role_access.quick_edit_role_target'))
                            ->placeholder(__('employees.role_access.quick_edit_role_target_placeholder'))
                            ->options(fn (): array => SaudiEmployeeRoleAccessService::getEditableRoleOptions())
                            ->searchable()
                            ->preload()
                            ->live()
                            ->required()
                            ->afterStateUpdated(function ($state, callable $set): void {
                                $roleName = is_string($state) ? $state : '';
                                $set('name', $roleName !== '' ? $roleName : null);
                                self::applyRolePermissionsToForm(
                                    $roleName !== '' ? [$roleName] : [],
                                    $set,
                                    'edit_perm_group_'
                                );
                            }),

                        TextInput::make('name')
                            ->label(__('employees.role_access.quick_add_role_name'))
                            ->required()
                            ->maxLength(255),
                    ]),

                Section::make(__('employees.role_access.quick_edit_role_permissions'))
                    ->compact()
                    ->schema(self::buildPermissionCards($canEditRole, 'edit_perm_group_', true)),
            ])
            ->action(fn (array $data, callable $get, callable $set) => self::handleEditRoleSubmit($data, $get, $set));
    }

    /**
     * @return array<string, mixed>
     */
    private static function fillEditRoleFormState(mixed $selectedRoles): array
    {
        $firstRole = is_array($selectedRoles)
            ? collect($selectedRoles)->first(fn ($r): bool => is_string($r) && $r !== '' && $r !== 'Super Admin')
            : null;

        $state = [
            'target_role' => $firstRole,
            'name' => $firstRole,
        ];

        if (! is_string($firstRole) || $firstRole === '') {
            return $state;
        }

        return [
            ...$state,
            ...self::mapRolePermissionsToGroupState([$firstRole], 'edit_perm_group_'),
        ];
    }

    private static function handleEditRoleSubmit(array $data, callable $get, callable $set): void
    {
        $targetRole = (string) ($data['target_role'] ?? '');
        $newName = (string) ($data['name'] ?? '');
        $selectedPerms = SaudiEmployeeRoleAccessService::collectSelectedPermissionsFromState($data, 'edit_perm_group_');

        $role = SaudiEmployeeRoleAccessService::updateRoleFromQuickEdit($targetRole, $newName, $selectedPerms);

        $currentRoles = $get('roles');
        if (is_array($currentRoles) && in_array($targetRole, $currentRoles, true)) {
            $updatedRoles = array_values(array_unique(array_map(
                fn ($r) => $r === $targetRole ? $role->name : $r,
                $currentRoles
            )));
            $set('roles', $updatedRoles);
            self::applyRolePermissionsToForm($updatedRoles, $set);
        }

        Notification::make()
            ->title(__('employees.role_access.quick_edit_role_updated', ['name' => $role->name]))
            ->success()
            ->send();
    }

    /**
     * @return array<int, Section>
     */
    private static function buildPermissionCards(\Closure $canManage, string $prefix = 'perm_group_', bool $dehydrated = false): array
    {
        $permissionCards = [];
        foreach (SaudiEmployeeRoleAccessService::getPermissionGroups() as $groupKey => $group) {
            $permKeys = array_keys($group['permissions']);
            $totalInGroup = count($permKeys);

            $permissionCards[] = Section::make($group['label'])
                ->compact()
                ->collapsible()
                ->collapsed()
                ->description(function (callable $get) use ($prefix, $groupKey, $totalInGroup): string {
                    $selected = $get("{$prefix}{$groupKey}");
                    $count = is_array($selected) ? count($selected) : 0;

                    return "{$count} / {$totalInGroup}";
                })
                ->headerActions([
                    Action::make("toggle_all_{$prefix}{$groupKey}")
                        ->label(function (callable $get) use ($prefix, $groupKey, $permKeys): string {
                            $selected = $get("{$prefix}{$groupKey}");
                            $selected = is_array($selected) ? $selected : [];
                            $allSelected = $permKeys !== [] && count(array_intersect($permKeys, $selected)) === count($permKeys);

                            return $allSelected
                                ? __('employees.role_access.deselect_all')
                                : __('employees.role_access.select_all');
                        })
                        ->link()
                        ->size('sm')
                        ->visible($canManage)
                        ->action(function (callable $get, callable $set) use ($prefix, $groupKey, $permKeys): void {
                            $selected = $get("{$prefix}{$groupKey}");
                            $selected = is_array($selected) ? $selected : [];
                            $allSelected = $permKeys !== [] && count(array_intersect($permKeys, $selected)) === count($permKeys);

                            $set("{$prefix}{$groupKey}", $allSelected ? [] : $permKeys);
                        }),
                ])
                ->schema([
                    CheckboxList::make("{$prefix}{$groupKey}")
                        ->hiddenLabel()
                        ->options($group['permissions'])
                        ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                        ->live()
                        ->dehydrated($dehydrated)
                        ->disabled(fn (): bool => ! $canManage()),
                ]);
        }

        return $permissionCards;
    }

    private static function applyRolePermissionsToForm(array $roles, callable $set, string $prefix = 'perm_group_'): void
    {
        foreach (self::mapRolePermissionsToGroupState($roles, $prefix) as $fieldKey => $groupSelected) {
            $set($fieldKey, $groupSelected);
        }
    }

    /**
     * @param  array<int, string>  $roles
     * @return array<string, array<int, string>>
     */
    private static function mapRolePermissionsToGroupState(array $roles, string $prefix = 'perm_group_'): array
    {
        $rolePermSet = array_flip(SaudiEmployeeRoleAccessService::getPermissionsForRoles($roles));
        $state = [];

        foreach (SaudiEmployeeRoleAccessService::getPermissionGroups() as $groupKey => $group) {
            $groupSelected = [];
            foreach (array_keys($group['permissions']) as $perm) {
                if (isset($rolePermSet[$perm])) {
                    $groupSelected[] = $perm;
                }
            }
            $state["{$prefix}{$groupKey}"] = $groupSelected;
        }

        return $state;
    }

    private static function formatDepartmentCompaniesPreview(mixed $departmentId): HtmlString
    {
        if (! $departmentId) {
            return new HtmlString(
                '<span style="font-size:0.85rem;color:#64748b;">'
                .e(__('employees.role_access.department_companies_empty'))
                .'</span>'
            );
        }

        $info = SaudiEmployeeRoleAccessService::getDepartmentCompaniesInfo((int) $departmentId);
        if ($info['is_global']) {
            return new HtmlString(
                '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.75rem;border-radius:9999px;background:#ecfdf5;color:#047857;font-size:0.8rem;font-weight:600;">'
                .e(__('employees.role_access.department_companies_global'))
                .'</span>'
            );
        }

        if ($info['names'] === []) {
            return new HtmlString(
                '<span style="font-size:0.85rem;color:#64748b;">'
                .e(__('employees.role_access.department_companies_none'))
                .'</span>'
            );
        }

        $chips = array_map(
            fn (string $name): string => '<span style="display:inline-flex;align-items:center;padding:0.2rem 0.65rem;border-radius:9999px;background:#eef4ff;color:#1e40af;font-size:0.78rem;font-weight:600;">'.e($name).'</span>',
            $info['names']
        );

        return new HtmlString('<div style="display:flex;flex-wrap:wrap;gap:0.4rem;">'.implode('', $chips).'</div>');
    }

    private static function formatRoleAccessSummary(callable $get): HtmlString
    {
        $chips = [];

        $roles = $get('roles');
        if (is_array($roles)) {
            foreach ($roles as $roleName) {
                if (is_string($roleName) && $roleName !== '') {
                    $chips[] = '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.75rem;border-radius:9999px;background:#0b3a75;color:#ffffff;font-size:0.78rem;font-weight:700;">'.e($roleName).'</span>';
                }
            }
        }

        if ($jobTitleId = $get('job_title_id')) {
            $jobName = JobTitle::whereKey((int) $jobTitleId)->value('name');
            if ($jobName) {
                $chips[] = '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.7rem;border-radius:9999px;background:#eef4ff;color:#1e6fe0;font-size:0.78rem;font-weight:600;">'.e($jobName).'</span>';
            }
        }

        if ($adminId = $get('administration_id')) {
            $adminName = Department::whereKey((int) $adminId)->value('name');
            if ($adminName) {
                $chips[] = '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.7rem;border-radius:9999px;background:#eef4ff;color:#1e6fe0;font-size:0.78rem;font-weight:600;">'.e($adminName).'</span>';
            }
        }

        if ($mainDeptId = $get('main_department_id')) {
            $mainName = Department::whereKey((int) $mainDeptId)->value('name');
            if ($mainName) {
                $chips[] = '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.7rem;border-radius:9999px;background:#eef4ff;color:#1e6fe0;font-size:0.78rem;font-weight:600;">'.e($mainName).'</span>';
            }
        }

        if ($subDeptId = $get('department_id')) {
            $subName = Department::whereKey((int) $subDeptId)->value('name');
            if ($subName) {
                $chips[] = '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.7rem;border-radius:9999px;background:#eef4ff;color:#1e6fe0;font-size:0.78rem;font-weight:600;">'.e(__('employees.role_access.summary_sub_dept_prefix', ['name' => $subName])).'</span>';
            }
            $compInfo = SaudiEmployeeRoleAccessService::getDepartmentCompaniesInfo((int) $subDeptId);
            if (! $compInfo['is_global'] && count($compInfo['names']) > 0) {
                $chips[] = '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.7rem;border-radius:9999px;background:#eef4ff;color:#1e6fe0;font-size:0.78rem;font-weight:600;">'.e(__('employees.role_access.summary_companies_count', ['count' => count($compInfo['names'])])).'</span>';
            }
        }

        $selectedCount = 0;
        $seen = [];
        foreach (array_keys(SaudiEmployeeRoleAccessService::getPermissionGroups()) as $groupKey) {
            $vals = $get("perm_group_{$groupKey}");
            if (is_array($vals)) {
                foreach ($vals as $perm) {
                    if (is_string($perm) && ! isset($seen[$perm])) {
                        $seen[$perm] = true;
                        $selectedCount++;
                    }
                }
            }
        }

        $totalCount = SaudiEmployeeRoleAccessService::getTotalPermissionsCount();
        $chips[] = '<span style="display:inline-flex;align-items:center;padding:0.25rem 0.7rem;border-radius:9999px;background:#f1f5f9;color:#334155;font-size:0.78rem;font-weight:600;">'.e(__('employees.role_access.summary_enabled_count', ['count' => $selectedCount, 'total' => $totalCount])).'</span>';

        return new HtmlString('<div style="display:flex;flex-wrap:wrap;gap:0.45rem;align-items:center;">'.implode('', $chips).'</div>');
    }
}
