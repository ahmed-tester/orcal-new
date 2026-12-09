<?php

namespace App\Services\Employees;

use App\Enums\DepartmentScope;
use App\Enums\GeneralStatus;
use App\Models\Company;
use App\Models\Department;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyFormService;
use App\Services\Departments\DepartmentHierarchyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Quick-create administrations, main departments, and sub-departments for the authenticated actor.
 */
class SaudiEmployeeDepartmentQuickAddService
{
    public static function canQuickCreateAdministration(): bool
    {
        return static::canQuickCreateMainDepartment();
    }

    public static function canQuickCreateMainDepartment(): bool
    {
        $user = auth()->user();

        return SaudiEmployeeRoleAccessService::canManageRolesAndPermissions($user)
            && ($user?->isSuperAdmin() ?? false);
    }

    public static function canQuickCreateSubDepartment(): bool
    {
        $user = auth()->user();
        if (! $user || ! SaudiEmployeeRoleAccessService::canManageRolesAndPermissions($user)) {
            return false;
        }

        if (! $user->can('create', Department::class)) {
            return false;
        }

        return $user->isSuperAdmin() || CompanyFormService::getAuthorizedCompanyIds($user) !== [];
    }

    /**
     * Active Layer 1 administrations (general group umbrella roots without companies).
     *
     * @return array<int, string>
     */
    public static function getAdministrationOptions(): array
    {
        return SaudiEmployeeRoleAccessService::getAdministrationOptions();
    }

    public static function findActiveAdministration(?int $administrationId): ?Department
    {
        if (! $administrationId) {
            return null;
        }

        return SaudiEmployeeRoleAccessService::activeGeneralDepartmentsQuery()
            ->whereNull('parent_id')
            ->find($administrationId);
    }

    /**
     * Resolve the active Layer 1/2 context for quick-adding a Layer 3 sub-department.
     *
     * @return array{valid: bool, main_department: ?Department, level: ?int, layer2_options: array<int, string>}
     */
    public static function resolveQuickSubDepartmentContext(?int $mainDepartmentId): array
    {
        if (! $mainDepartmentId) {
            return ['valid' => false, 'main_department' => null, 'level' => null, 'layer2_options' => []];
        }

        $department = CompanyAccessScopeService::apply(Department::query())
            ->where('status', GeneralStatus::ACTIVE->value)
            ->find($mainDepartmentId);

        if (! $department) {
            return ['valid' => false, 'main_department' => null, 'level' => null, 'layer2_options' => []];
        }

        $level = DepartmentHierarchyService::levelOf($department);
        if ($level > 2) {
            return ['valid' => false, 'main_department' => null, 'level' => null, 'layer2_options' => []];
        }

        if ($level === 2) {
            return [
                'valid' => true,
                'main_department' => $department,
                'level' => 2,
                'layer2_options' => [],
            ];
        }

        $layer2Children = CompanyAccessScopeService::apply(Department::query())
            ->where('status', GeneralStatus::ACTIVE->value)
            ->where('parent_id', $department->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'parent_id', 'name']);

        return [
            'valid' => true,
            'main_department' => $department,
            'level' => 1,
            'layer2_options' => DepartmentHierarchyService::pathLabels($layer2Children),
        ];
    }

    public static function canSubmitQuickSubDepartment(?int $mainDepartmentId): bool
    {
        if (! static::canQuickCreateSubDepartment()) {
            return false;
        }

        $context = static::resolveQuickSubDepartmentContext($mainDepartmentId);

        return $context['valid'] && ($context['level'] === 2 || $context['layer2_options'] !== []);
    }

    /**
     * @return array<int, string>
     */
    public static function getAuthorizedCompanyOptions(?int $parentId = null): array
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        $query = Company::query()->orderBy('trade_name');
        if (! $user->isSuperAdmin()) {
            $authorizedIds = CompanyFormService::getAuthorizedCompanyIds($user);
            $query->whereIn('id', $authorizedIds !== [] ? $authorizedIds : [0]);
        }

        if ($parentId) {
            $parent = CompanyAccessScopeService::apply(Department::query())
                ->with('companies:id')
                ->find($parentId);

            if (! $parent) {
                return [];
            }

            if ($parentCompanyIds = $parent->getAssignedCompanyIds()) {
                $query->whereIn('id', $parentCompanyIds);
            }
        }

        return $query->pluck('trade_name', 'id')->all();
    }

    public static function resolveDefaultCompanyIdForQuickDepartment(
        mixed $formCompanyId,
        ?int $parentId = null,
    ): ?int {
        $user = auth()->user();
        $options = static::getAuthorizedCompanyOptions($parentId);

        if (filled($formCompanyId) && array_key_exists((int) $formCompanyId, $options)) {
            return (int) $formCompanyId;
        }

        $defaultId = CompanyFormService::getDefaultCompanyId($user);
        if ($defaultId && array_key_exists($defaultId, $options)) {
            return $defaultId;
        }

        return count($options) === 1 ? (int) array_key_first($options) : null;
    }

    public static function quickCreateAdministration(array $data): Department
    {
        if (! static::canQuickCreateAdministration()) {
            throw new AuthorizationException;
        }

        return DepartmentHierarchyService::createFromContext([
            'name' => trim((string) ($data['name'] ?? '')),
            'description' => $data['description'] ?? null,
            'status' => GeneralStatus::ACTIVE->value,
        ], null);
    }

    public static function quickCreateLayer2MainDepartment(array $data, mixed $selectedAdministrationId = null): Department
    {
        if (! static::canQuickCreateMainDepartment()) {
            throw new AuthorizationException;
        }

        $fixedAdminId = filled($selectedAdministrationId) ? (int) $selectedAdministrationId : null;
        $submittedParentId = filled($data['parent_id'] ?? null) ? (int) $data['parent_id'] : null;

        if ($fixedAdminId !== null && $submittedParentId !== null && $submittedParentId !== $fixedAdminId) {
            self::fail('parent_id', 'employees.role_access.quick_add_main_parent_unavailable');
        }

        $parentId = static::validateAdministrationParentId($fixedAdminId ?? $submittedParentId);

        return DepartmentHierarchyService::createFromContext([
            'name' => trim((string) ($data['name'] ?? '')),
            'description' => $data['description'] ?? null,
            'status' => GeneralStatus::ACTIVE->value,
        ], $parentId);
    }

    public static function quickCreateMainDepartment(array $data): Department
    {
        if (! static::canQuickCreateMainDepartment()) {
            throw new AuthorizationException;
        }

        $parentId = static::resolveMainParentId($data);

        return DepartmentHierarchyService::createFromContext([
            'name' => trim((string) ($data['name'] ?? '')),
            'description' => $data['description'] ?? null,
            'status' => GeneralStatus::ACTIVE->value,
        ], $parentId);
    }

    public static function quickCreateSubDepartment(array $data, mixed $selectedMainDepartmentId): Department
    {
        if (! static::canQuickCreateSubDepartment()) {
            throw new AuthorizationException;
        }

        $context = static::resolveQuickSubDepartmentContext(
            filled($selectedMainDepartmentId) ? (int) $selectedMainDepartmentId : null
        );
        $parentId = static::resolveSubParentId($data, $context);

        $scope = DepartmentScope::tryFrom((string) ($data['department_scope'] ?? DepartmentScope::SINGLE->value));
        if (! $scope || $scope === DepartmentScope::FAWAZ_GROUP) {
            self::fail('department_scope', 'organization.departments.hierarchy.errors.subdepartment_requires_companies');
        }

        $companyId = $scope === DepartmentScope::SINGLE && filled($data['company_id'] ?? null)
            ? (int) $data['company_id']
            : null;
        $companies = $scope === DepartmentScope::SHARED && is_array($data['companies'] ?? null)
            ? array_values(array_unique(array_filter(array_map('intval', $data['companies']))))
            : [];

        return DepartmentHierarchyService::createFromContext([
            'name' => trim((string) ($data['name'] ?? '')),
            'description' => $data['description'] ?? null,
            'status' => GeneralStatus::ACTIVE->value,
            'department_scope' => $scope->value,
            'company_id' => $companyId,
            'companies' => $companies,
        ], $parentId);
    }

    private static function resolveMainParentId(array $data): ?int
    {
        $creationType = (string) ($data['creation_type'] ?? 'administration');

        if ($creationType === 'administration') {
            return null;
        }

        if ($creationType !== 'main') {
            self::fail('creation_type', 'organization.departments.hierarchy.errors.scope_invalid');
        }

        $parentId = filled($data['parent_id'] ?? null) ? (int) $data['parent_id'] : null;

        return static::validateAdministrationParentId($parentId);
    }

    private static function validateAdministrationParentId(?int $parentId): int
    {
        if (! $parentId) {
            self::fail('parent_id', 'validation.required', ['attribute' => __('employees.role_access.quick_add_main_parent')]);
        }

        $parent = Department::query()->with('companies:id')->find($parentId);
        if (! $parent || $parent->status !== GeneralStatus::ACTIVE) {
            self::fail('parent_id', 'employees.role_access.quick_add_main_parent_unavailable');
        }

        if ($parent->parent_id !== null) {
            self::fail('parent_id', 'organization.departments.hierarchy.errors.max_depth_exceeded');
        }

        if (! $parent->is_global || $parent->company_id !== null || $parent->companies->isNotEmpty()) {
            self::fail('parent_id', 'employees.role_access.quick_add_main_parent_unavailable');
        }

        return $parentId;
    }

    /**
     * @param  array{valid: bool, main_department: ?Department, level: ?int, layer2_options: array<int, string>}  $context
     */
    private static function resolveSubParentId(array $data, array $context): int
    {
        if (! $context['valid']) {
            self::fail('parent_id', 'employees.role_access.quick_add_sub_requires_main');
        }

        $submittedParentId = filled($data['parent_id'] ?? null) ? (int) $data['parent_id'] : null;

        if ($context['level'] === 2) {
            $fixedParentId = (int) $context['main_department']->id;
            if ($submittedParentId !== null && $submittedParentId !== $fixedParentId) {
                self::fail('parent_id', 'employees.role_access.quick_add_sub_invalid_parent');
            }

            return $fixedParentId;
        }

        if ($context['layer2_options'] === []) {
            self::fail('parent_id', 'employees.role_access.quick_add_sub_no_main_children');
        }

        if (! $submittedParentId || ! array_key_exists($submittedParentId, $context['layer2_options'])) {
            self::fail('parent_id', 'employees.role_access.quick_add_sub_invalid_parent');
        }

        return $submittedParentId;
    }

    private static function fail(string $field, string $key, array $replace = []): never
    {
        throw ValidationException::withMessages([
            $field => __($key, $replace),
        ]);
    }
}
