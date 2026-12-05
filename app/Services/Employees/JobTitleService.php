<?php

namespace App\Services\Employees;

use App\Enums\GeneralStatus;
use App\Enums\JobTitleScope;
use App\Models\Company;
use App\Models\Department;
use App\Models\JobTitle;
use App\Models\User;
use App\Services\CompanyFormService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class JobTitleService
{
    /**
     * Fields editable from the job title forms.
     *
     * @var array<int, string>
     */
    public const EDITABLE_FIELDS = [
        'company_id',
        'is_global',
        'department_id',
        'parent_id',
        'name',
        'job_code',
        'job_description',
        'sort_order',
        'status',
    ];

    /**
     * Per-request cache of loaded job titles keyed by ID.
     *
     * @var array<int, ?JobTitle>
     */
    private static array $cache = [];

    /**
     * Prepare and sanitize job title form data before create or update.
     */
    public function prepareFormData(array $data, array $rawState = []): array
    {
        $scope = $rawState['title_scope'] ?? ($data['title_scope'] ?? JobTitleScope::COMPANY->value);

        if (JobTitleScope::isGlobalValue($scope) || ! empty($data['is_global'])) {
            $data['is_global'] = true;
            $data['company_id'] = null;
            $data['department_id'] = null;
        } else {
            $data['is_global'] = false;
        }

        unset($data['title_scope']);

        return $data;
    }

    /**
     * Retrieve available job title options for a given company (company-specific + global group-wide titles).
     */
    public function getAvailableForCompanyOptions(?int $companyId = null, ?User $user = null): Collection
    {
        return collect(static::optionsForCompany($companyId, onlyActive: true, includeId: null, user: $user));
    }

    /**
     * Retrieve available parent job title options.
     */
    public function getParentTitleOptions(?int $companyId, ?int $ignoreId = null, ?User $user = null, bool $isGlobal = false): Collection
    {
        $user ??= auth()->user();

        if ($user === null) {
            return collect();
        }

        $query = JobTitle::query()->where('status', GeneralStatus::ACTIVE->value);

        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($isGlobal) {
            $query->global();
        } elseif ($companyId) {
            if (! static::isCompanyAuthorizedForUser($user, $companyId)) {
                return collect();
            }

            $query->availableForCompany($companyId);
        } elseif (! $user->isSuperAdmin()) {
            $companyIds = CompanyFormService::getAuthorizedCompanyIds($user);

            $query->where(function (Builder $q) use ($companyIds): void {
                $q->whereIn('company_id', ! empty($companyIds) ? $companyIds : [0])
                    ->orWhere('is_global', true)
                    ->orWhereNull('company_id');
            });
        }

        return $query->orderBy('sort_order')->orderBy('name')->pluck('name', 'id');
    }

    /**
     * @return array<int, string>
     */
    public static function optionsForCompany(
        mixed $companyId,
        bool $onlyActive = true,
        ?int $includeId = null,
        ?User $user = null,
    ): array {
        $user ??= auth()->user();

        if ($user === null) {
            return [];
        }

        $query = JobTitle::query()->where(function (Builder $outer) use ($companyId, $onlyActive, $includeId, $user): void {
            $outer->where(function (Builder $scoped) use ($companyId, $onlyActive, $user): void {
                if (filled($companyId)) {
                    $cid = (int) $companyId;

                    if (! static::isCompanyAuthorizedForUser($user, $cid)) {
                        $scoped->whereRaw('1 = 0');

                        return;
                    }

                    $scoped->where(function (Builder $q) use ($cid): void {
                        $q->where('company_id', $cid)
                            ->orWhere('is_global', true)
                            ->orWhereNull('company_id');
                    });
                } elseif (! $user->isSuperAdmin()) {
                    $companyIds = CompanyFormService::getAuthorizedCompanyIds($user);

                    $scoped->where(function (Builder $q) use ($companyIds): void {
                        $q->whereIn('company_id', ! empty($companyIds) ? $companyIds : [0])
                            ->orWhere('is_global', true)
                            ->orWhereNull('company_id');
                    });
                }

                $scoped->when($onlyActive, fn (Builder $q) => $q->where('status', GeneralStatus::ACTIVE->value));
            });

            if ($includeId !== null) {
                $outer->orWhere('id', $includeId);
            }
        });

        return $query->with('company')
            ->orderBy('is_global', 'desc')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (JobTitle $jt): array => [$jt->id => $jt->formatted_name_with_scope])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function companySelectOptions(?User $user = null): array
    {
        $user ??= auth()->user();

        if ($user === null) {
            return [];
        }

        $query = Company::query()->orderBy('trade_name');

        if (! $user->isSuperAdmin()) {
            $authorizedIds = CompanyFormService::getAuthorizedCompanyIds($user);

            if ($authorizedIds === []) {
                return [];
            }

            $query->whereIn('id', $authorizedIds);
        }

        return $query->pluck('trade_name', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    public static function departmentSelectOptions(mixed $companyId, ?User $user = null): array
    {
        if (blank($companyId)) {
            return [];
        }

        $user ??= auth()->user();
        if ($user === null) {
            return [];
        }

        $cid = (int) $companyId;
        if (! static::isCompanyAuthorizedForUser($user, $cid)) {
            return [];
        }

        return Department::query()
            ->where(function (Builder $q) use ($cid): void {
                $q->where('company_id', $cid)
                    ->orWhereHas('companies', fn (Builder $c) => $c->where('companies.id', $cid));
            })
            ->where('status', 'active')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public static function isSelectableForCompany(
        JobTitle $jobTitle,
        mixed $companyId,
        ?int $savedId = null,
    ): bool {
        if ($savedId !== null && (int) $jobTitle->id === $savedId) {
            return true;
        }

        if ($jobTitle->status !== GeneralStatus::ACTIVE) {
            return false;
        }

        if ($jobTitle->isGlobal() || blank($companyId)) {
            return true;
        }

        return (int) $jobTitle->company_id === (int) $companyId;
    }

    public static function isValidSelectionForEmployee(
        mixed $jobTitleId,
        mixed $companyId,
        ?int $savedId = null,
        ?User $user = null,
    ): bool {
        if (blank($jobTitleId)) {
            return true;
        }

        $user ??= auth()->user();
        if ($user === null) {
            return false;
        }

        $jobTitle = static::load((int) $jobTitleId);
        if ($jobTitle === null) {
            return false;
        }

        if ($savedId !== null && (int) $jobTitle->id === $savedId) {
            return true;
        }

        if (! $jobTitle->isGlobal() && ! static::isCompanyAuthorizedForUser($user, (int) $jobTitle->company_id)) {
            return false;
        }

        return static::isSelectableForCompany($jobTitle, $companyId);
    }

    public static function authorizedOptionLabel(mixed $jobTitleId): ?string
    {
        $user = auth()->user();
        if ($user === null || blank($jobTitleId)) {
            return null;
        }

        $jobTitle = static::load((int) $jobTitleId);
        if ($jobTitle === null || (! $jobTitle->isGlobal() && ! static::isCompanyAuthorizedForUser($user, (int) $jobTitle->company_id))) {
            return null;
        }

        return $jobTitle->formatted_name_with_scope;
    }

    /**
     * @param  class-string<Model>  $employeeModel
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function create(array $data, string $employeeModel, ?Model $employeeRecord = null): JobTitle
    {
        if (! static::canCreate($employeeModel, $employeeRecord)) {
            throw new AuthorizationException;
        }

        $normalized = static::normalizeAndAuthorizeScope($data);
        static::assertUniqueJobCode($normalized['job_code'], $normalized['company_id']);

        $jobTitle = JobTitle::create($normalized);
        static::$cache[$jobTitle->id] = $jobTitle;

        return $jobTitle;
    }

    /**
     * @param  class-string<Model>  $employeeModel
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function update(JobTitle $jobTitle, array $data, string $employeeModel, ?Model $employeeRecord = null): JobTitle
    {
        if (! static::canUpdate($jobTitle, $employeeModel, $employeeRecord)) {
            throw new AuthorizationException;
        }

        $merged = array_replace(static::formData($jobTitle), $data);
        $normalized = static::normalizeAndAuthorizeScope($merged);
        static::assertUniqueJobCode($normalized['job_code'], $normalized['company_id'], $jobTitle->id);

        try {
            $jobTitle->update($normalized);
        } catch (ValidationException $e) {
            $jobTitle->refresh();

            throw $e;
        }

        static::$cache[$jobTitle->id] = $jobTitle;

        return $jobTitle;
    }

    /**
     * Enforce linked-employee company compatibility and prevent parent cycles on every update path.
     *
     * @throws ValidationException
     */
    public static function assertUpdateCompatible(JobTitle $jobTitle): void
    {
        $originalCompanyId = $jobTitle->getOriginal('company_id');
        $newCompanyId = $jobTitle->isGlobal() ? null : ($jobTitle->company_id !== null ? (int) $jobTitle->company_id : null);
        $currentCompanyId = $originalCompanyId !== null ? (int) $originalCompanyId : null;

        if ($newCompanyId !== null && $newCompanyId !== $currentCompanyId) {
            $hasIncompatible = $jobTitle->employees()
                ->where(function (Builder $query) use ($newCompanyId): void {
                    $query->whereNull('company_id')
                        ->orWhere('company_id', '!=', $newCompanyId);
                })
                ->exists();

            if ($hasIncompatible) {
                throw ValidationException::withMessages([
                    'company_id' => __('organization.job_titles.quick_actions.company_change_conflicts'),
                ]);
            }

            $hasIncompatibleChildren = $jobTitle->children()
                ->where(function (Builder $query) use ($newCompanyId): void {
                    $query->where('is_global', true)
                        ->orWhereNull('company_id')
                        ->orWhere('company_id', '!=', $newCompanyId);
                })
                ->exists();

            if ($hasIncompatibleChildren) {
                throw ValidationException::withMessages([
                    'company_id' => __('organization.job_titles.quick_actions.company_change_children_conflicts'),
                ]);
            }
        }

        if ($jobTitle->parent_id !== null) {
            $parentId = (int) $jobTitle->parent_id;

            if ($parentId === (int) $jobTitle->id) {
                throw ValidationException::withMessages([
                    'parent_id' => __('organization.job_titles.quick_actions.parent_cycle_error'),
                ]);
            }

            $visited = [(int) $jobTitle->id];
            $cursor = $parentId;
            while ($cursor !== null) {
                if (in_array($cursor, $visited, true)) {
                    throw ValidationException::withMessages([
                        'parent_id' => __('organization.job_titles.quick_actions.parent_cycle_error'),
                    ]);
                }

                $visited[] = $cursor;
                $nextParent = JobTitle::withTrashed()->whereKey($cursor)->value('parent_id');
                $cursor = $nextParent !== null ? (int) $nextParent : null;
            }
        }
    }

    /**
     * Prevent deleting a job title that has linked employees or child job titles.
     *
     * @throws ValidationException
     */
    public static function assertDeletable(JobTitle $jobTitle): void
    {
        $message = static::archiveBlockMessage($jobTitle);
        if ($message !== null) {
            throw ValidationException::withMessages(['name' => $message]);
        }
    }

    public static function archiveBlockMessage(JobTitle $jobTitle): ?string
    {
        if ($jobTitle->employees()->withTrashed()->exists()) {
            return __('organization.job_titles.quick_actions.has_employees');
        }

        return $jobTitle->children()->withTrashed()->exists()
            ? __('organization.job_titles.quick_actions.has_children')
            : null;
    }

    /**
     * @param  class-string<Model>  $employeeModel
     */
    public static function findEditable(mixed $jobTitleId, string $employeeModel, ?Model $employeeRecord = null): ?JobTitle
    {
        if (blank($jobTitleId)) {
            return null;
        }

        $jobTitle = static::load((int) $jobTitleId);

        return $jobTitle !== null && static::canUpdate($jobTitle, $employeeModel, $employeeRecord) ? $jobTitle : null;
    }

    /**
     * @param  class-string<Model>  $employeeModel
     *
     * @throws AuthorizationException
     */
    public static function findEditableOrFail(mixed $jobTitleId, string $employeeModel, ?Model $employeeRecord = null): JobTitle
    {
        return static::findEditable($jobTitleId, $employeeModel, $employeeRecord) ?? throw new AuthorizationException;
    }

    /**
     * @return array<string, mixed>
     */
    public static function formData(JobTitle $jobTitle): array
    {
        return [
            ...Arr::only($jobTitle->attributesToArray(), static::EDITABLE_FIELDS),
            'title_scope' => $jobTitle->isGlobal() ? JobTitleScope::GLOBAL->value : JobTitleScope::COMPANY->value,
        ];
    }

    public static function canManageGlobal(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && $user->isSuperAdmin();
    }

    /**
     * @param  class-string<Model>  $employeeModel
     */
    public static function canCreate(string $employeeModel, ?Model $employeeRecord = null): bool
    {
        $user = auth()->user();

        if ($user === null || ! static::canUseEmployeeForm($user, $employeeModel, $employeeRecord) || ! $user->can('create', JobTitle::class)) {
            return false;
        }

        return static::canManageGlobal($user) || CompanyFormService::getAuthorizedCompanyIds($user) !== [];
    }

    /**
     * @param  class-string<Model>  $employeeModel
     */
    public static function canUpdate(JobTitle $jobTitle, string $employeeModel, ?Model $employeeRecord = null): bool
    {
        $user = auth()->user();

        if ($user === null || ! static::canUseEmployeeForm($user, $employeeModel, $employeeRecord) || ! $user->can('update', $jobTitle)) {
            return false;
        }

        if ($jobTitle->isGlobal()) {
            return static::canManageGlobal($user);
        }

        return static::isCompanyAuthorizedForUser($user, (int) $jobTitle->company_id);
    }

    public static function clearCache(): void
    {
        static::$cache = [];
    }

    /**
     * @param  class-string<Model>  $employeeModel
     */
    private static function canUseEmployeeForm(User $user, string $employeeModel, ?Model $employeeRecord): bool
    {
        return $user->can('viewAny', $employeeModel)
            && ($employeeRecord ? $user->can('update', $employeeRecord) : $user->can('create', $employeeModel));
    }

    private static function load(int $id): ?JobTitle
    {
        if (! array_key_exists($id, static::$cache)) {
            static::$cache[$id] = JobTitle::find($id);
        }

        return static::$cache[$id];
    }

    private static function isCompanyAuthorizedForUser(User $user, int $companyId): bool
    {
        return $user->isSuperAdmin()
            || in_array($companyId, CompanyFormService::getAuthorizedCompanyIds($user), true);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private static function normalizeAndAuthorizeScope(array $data): array
    {
        $scope = static::resolveAuthorizedScope($data);
        $parentId = filled($data['parent_id'] ?? null) ? (int) $data['parent_id'] : null;

        if ($parentId !== null) {
            static::assertValidParent($parentId, $scope['is_global'], $scope['company_id']);
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => __('organization.job_titles.quick_actions.name_required'),
            ]);
        }

        $jobCode = isset($data['job_code']) ? trim((string) $data['job_code']) : null;
        $description = isset($data['job_description']) ? trim((string) $data['job_description']) : null;
        $rawStatus = $data['status'] ?? GeneralStatus::ACTIVE->value;
        $status = $rawStatus instanceof GeneralStatus
            ? $rawStatus->value
            : (GeneralStatus::tryFrom((string) $rawStatus)?->value ?? GeneralStatus::ACTIVE->value);

        return [
            'company_id' => $scope['company_id'],
            'is_global' => $scope['is_global'],
            'department_id' => $scope['department_id'],
            'parent_id' => $parentId,
            'name' => $name,
            'job_code' => $jobCode !== '' ? $jobCode : null,
            'job_description' => $description !== '' ? $description : null,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'status' => $status,
        ];
    }

    /**
     * @return array{is_global: bool, company_id: ?int, department_id: ?int}
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private static function resolveAuthorizedScope(array $data): array
    {
        $user = auth()->user();
        $scope = $data['title_scope'] ?? null;
        $isGlobal = ($scope !== null ? JobTitleScope::isGlobalValue($scope) : (bool) ($data['is_global'] ?? false))
            || blank($data['company_id'] ?? null);

        if ($isGlobal) {
            if (! static::canManageGlobal($user)) {
                throw new AuthorizationException;
            }

            return [
                'is_global' => true,
                'company_id' => null,
                'department_id' => null,
            ];
        }

        $companyId = (int) $data['company_id'];

        if ($user === null || ! static::isCompanyAuthorizedForUser($user, $companyId)) {
            throw new AuthorizationException;
        }

        if (! Company::whereKey($companyId)->exists()) {
            throw ValidationException::withMessages([
                'company_id' => __('organization.job_titles.quick_actions.invalid_company'),
            ]);
        }

        $departmentId = filled($data['department_id'] ?? null) ? (int) $data['department_id'] : null;

        if ($departmentId !== null) {
            static::assertValidDepartment($departmentId, $companyId);
        }

        return [
            'is_global' => false,
            'company_id' => $companyId,
            'department_id' => $departmentId,
        ];
    }

    /**
     * @throws ValidationException
     */
    private static function assertValidDepartment(int $departmentId, int $companyId): void
    {
        $validDepartment = Department::query()
            ->whereKey($departmentId)
            ->where(function (Builder $q) use ($companyId): void {
                $q->where('company_id', $companyId)
                    ->orWhereHas('companies', fn (Builder $c) => $c->where('companies.id', $companyId));
            })
            ->exists();

        if (! $validDepartment) {
            throw ValidationException::withMessages([
                'department_id' => __('organization.job_titles.quick_actions.invalid_department'),
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private static function assertValidParent(int $parentId, bool $isGlobal, ?int $companyId): void
    {
        $parent = JobTitle::query()->find($parentId);

        if (
            $parent === null
            || ($isGlobal && ! $parent->isGlobal())
            || (! $isGlobal && ! $parent->isGlobal() && (int) $parent->company_id !== $companyId)
        ) {
            throw ValidationException::withMessages([
                'parent_id' => __('organization.job_titles.quick_actions.invalid_parent'),
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private static function assertUniqueJobCode(?string $jobCode, ?int $companyId, ?int $ignoreId = null): void
    {
        if ($jobCode === null) {
            return;
        }

        $query = $companyId !== null
            ? JobTitle::withTrashed()->where('company_id', $companyId)
            : JobTitle::query()->whereNull('company_id');

        $exists = $query
            ->where('job_code', $jobCode)
            ->when($ignoreId !== null, fn (Builder $q) => $q->where('id', '!=', $ignoreId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'job_code' => __('organization.job_titles.quick_actions.duplicate_job_code'),
            ]);
        }
    }
}
