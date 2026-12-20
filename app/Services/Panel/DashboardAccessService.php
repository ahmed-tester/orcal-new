<?php

namespace App\Services\Panel;

use App\Filament\Pages\AssetFundStatement;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\ServiceTransaction;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Throwable;

class DashboardAccessService
{
    /** @var array<string, bool> */
    protected const MANAGEMENT_SOURCES = [
        'view_any_company' => false,
        'view_any_saudi_employee' => true,
        'view_any_foreign_employee' => true,
        'view_any_branch' => true,
        'view_any_owner' => false,
    ];

    /** @var array<string, bool> */
    protected const FINANCIAL_SOURCES = [
        'view_any_treasury_transaction' => false,
        'view_any_invoice' => true,
        'view_any_daily_journal' => true,
        'view_any_payroll_record' => true,
        'view_any_installment' => true,
        'view_any_installment_payment' => true,
    ];

    /** @var array<int, array<string, true>> */
    protected array $permissionsCache = [];

    /** @var array<int, list<int>> */
    protected array $ownedCompaniesCache = [];

    /** @var array<int, list<int>> */
    protected array $departmentCompaniesCache = [];

    /** @var array<int, list<int>> */
    protected array $accessibleCompaniesCache = [];

    /** @var array<int, ?int> */
    protected array $branchCompanyCache = [];

    /** @var array<string, array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int, supervised_company_ids?: list<int>}> */
    protected array $sourceScopeCache = [];

    /**
     * @var array<int, ?bool>
     */
    protected array $saudiEmployeeCache = [];

    /**
     * @var array<int, ?string>
     */
    protected array $myTasksModeCache = [];

    /**
     * Resolve per-source access and scope for the given user.
     *
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}
     */
    public function resolveSourceScope(?User $user, string $permission, bool $supportsBranchScope = false): array
    {
        if (! $user) {
            return $this->deniedScope();
        }

        $cacheKey = spl_object_id($user).':'.$permission.':'.($supportsBranchScope ? '1' : '0');

        return $this->sourceScopeCache[$cacheKey] ??= $this->computeSourceScope($user, $permission, $supportsBranchScope);
    }

    /**
     * Check whether the user has an actual Spatie permission (direct or via role).
     */
    public function hasDirectOrRolePermission(User $user, string $permission): bool
    {
        $objectId = spl_object_id($user);
        if (! isset($this->permissionsCache[$objectId])) {
            $set = [];
            foreach ($user->getAllPermissions()->pluck('name') as $name) {
                $set[(string) $name] = true;
            }
            $this->permissionsCache[$objectId] = $set;
        }

        return isset($this->permissionsCache[$objectId][$permission]);
    }

    /**
     * Check whether the user can view at least one management stat card.
     */
    public function canViewManagementStats(?User $user): bool
    {
        return $this->hasAnyAllowedSource($user, self::MANAGEMENT_SOURCES)
            || $this->resolveTemporaryEmployeeScope($user)['allowed'];
    }

    /**
     * Check whether the user can view at least one financial stat card.
     */
    public function canViewFinancialStats(?User $user): bool
    {
        return $this->hasAnyAllowedSource($user, self::FINANCIAL_SOURCES);
    }

    /**
     * Resolve scope for temporary employees (matches TemporaryEmployeePolicy::viewAny).
     *
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}
     */
    public function resolveTemporaryEmployeeScope(?User $user): array
    {
        if (! $user) {
            return $this->deniedScope();
        }

        foreach (['view_any_temporary_employee', 'view_any_employee'] as $permission) {
            $scope = $this->resolveSourceScope($user, $permission, true);
            if ($scope['allowed']) {
                return $scope;
            }
        }

        return $this->deniedScope();
    }

    /**
     * Resolve personal "My Tasks" mode: 'tasks' (Saudi), 'services' (foreign with service access), or null.
     */
    public function resolveMyTasksMode(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        $objectId = spl_object_id($user);
        if (array_key_exists($objectId, $this->myTasksModeCache)) {
            return $this->myTasksModeCache[$objectId];
        }

        $employee = $user->employee;
        if (! $employee) {
            return $this->myTasksModeCache[$objectId] = null;
        }

        if ($this->isSaudiEmployee($employee)) {
            return $this->myTasksModeCache[$objectId] = 'tasks';
        }

        if (
            Gate::forUser($user)->allows('viewAny', ServiceTransaction::class)
            && $this->resolveSourceScope($user, 'view_any_service_transaction', true)['allowed']
        ) {
            return $this->myTasksModeCache[$objectId] = 'services';
        }

        return $this->myTasksModeCache[$objectId] = null;
    }

    public function canViewMyTasksStat(?User $user): bool
    {
        return $this->resolveMyTasksMode($user) !== null;
    }

    public function canViewTaskBankStat(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin() || $this->hasDirectOrRolePermission($user, 'view_any_task');
    }

    /**
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}
     */
    public function resolveTaskAssignmentsScope(?User $user): array
    {
        return $this->resolveSourceScope($user, 'view_any_task_assignment', true);
    }

    public function canViewAssetFundsStat(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isSuperAdmin() || $this->hasDirectOrRolePermission($user, 'view_any_asset_fund');
    }

    public function canViewAssetFundMovementStat(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->isSuperAdminOrOwner()) {
            return AssetFundStatement::canAccess();
        }

        return $this->hasDirectOrRolePermission($user, 'view_any_asset_fund_voucher')
            || $this->hasDirectOrRolePermission($user, 'view_asset_fund_statement');
    }

    /**
     * Determine available dashboard stat keys grouped by domain using permissions/scopes only (no aggregate queries).
     *
     * @return array{employees: list<string>, tasks: list<string>, finance_assets: list<string>}
     */
    public function getAvailableCardKeysByDomain(?User $user): array
    {
        if (! $user) {
            return ['employees' => [], 'tasks' => [], 'finance_assets' => []];
        }

        return [
            'employees' => $this->resolveEmployeeCardKeys($user),
            'tasks' => $this->resolveTaskCardKeys($user),
            'finance_assets' => $this->resolveFinanceAssetCardKeys($user),
        ];
    }

    /**
     * @return list<string>
     */
    protected function resolveEmployeeCardKeys(User $user): array
    {
        $saudiScope = $this->resolveSourceScope($user, 'view_any_saudi_employee', true);
        $foreignScope = $this->resolveSourceScope($user, 'view_any_foreign_employee', true);

        return array_keys(array_filter([
            'companies' => $this->resolveSourceScope($user, 'view_any_company', false)['allowed'],
            'saudi' => $saudiScope['allowed'],
            'foreign' => $foreignScope['allowed'],
            'workforce' => $saudiScope['allowed']
                && $foreignScope['allowed']
                && $this->scopesMatch($saudiScope, $foreignScope),
            'temporary_employees' => $this->resolveTemporaryEmployeeScope($user)['allowed'],
            'branches' => $this->resolveSourceScope($user, 'view_any_branch', true)['allowed'],
            'owners' => $this->resolveSourceScope($user, 'view_any_owner', false)['allowed'],
        ]));
    }

    /**
     * @return list<string>
     */
    protected function resolveTaskCardKeys(User $user): array
    {
        return array_keys(array_filter([
            'my_tasks' => $this->canViewMyTasksStat($user),
            'task_assignments' => $this->resolveTaskAssignmentsScope($user)['allowed'],
            'task_bank' => $this->canViewTaskBankStat($user),
        ]));
    }

    /**
     * @return list<string>
     */
    protected function resolveFinanceAssetCardKeys(User $user): array
    {
        return array_keys(array_filter([
            'treasury' => $this->resolveSourceScope($user, 'view_any_treasury_transaction', false)['allowed'],
            'revenue' => $this->resolveSourceScope($user, 'view_any_invoice', true)['allowed'],
            'daily_journals' => $this->resolveSourceScope($user, 'view_any_daily_journal', true)['allowed'],
            'payroll' => $this->resolveSourceScope($user, 'view_any_payroll_record', true)['allowed'],
            'installments' => $this->hasAnyAllowedSource($user, [
                'view_any_installment' => true,
                'view_any_installment_payment' => true,
            ]),
            'asset_funds' => $this->canViewAssetFundsStat($user),
            'asset_fund_movement' => $this->canViewAssetFundMovementStat($user),
        ]));
    }

    /**
     * @return list<string>
     */
    public function getAvailableTabs(?User $user): array
    {
        $byDomain = $this->getAvailableCardKeysByDomain($user);
        $nonEmptyDomains = array_keys(array_filter($byDomain, fn (array $keys): bool => $keys !== []));
        $totalCards = array_sum(array_map('count', $byDomain));

        if (count($nonEmptyDomains) <= 1 || $totalCards <= 6) {
            return [];
        }

        return ['overview', ...$nonEmptyDomains];
    }

    /**
     * Pick up to 6 diverse cards for the Overview tab.
     *
     * @return list<string>
     */
    public function getOverviewCardKeys(?User $user): array
    {
        $byDomain = $this->getAvailableCardKeysByDomain($user);
        $available = array_merge($byDomain['employees'], $byDomain['tasks'], $byDomain['finance_assets']);
        if ($available === []) {
            return [];
        }

        $selected = [];
        $appendIfAvailable = static function (string $key) use (&$selected, $available): void {
            if (count($selected) < 6 && in_array($key, $available, true) && ! in_array($key, $selected, true)) {
                $selected[] = $key;
            }
        };

        foreach (['treasury', 'revenue', 'daily_journals'] as $priorityKey) {
            $appendIfAvailable($priorityKey);
        }

        foreach ([
            ['workforce', 'companies', 'saudi', 'foreign'],
            ['my_tasks', 'task_assignments', 'task_bank'],
            ['asset_funds', 'asset_fund_movement'],
        ] as $domainCandidates) {
            $firstMatch = collect($domainCandidates)->first(fn (string $key): bool => in_array($key, $available, true));
            if ($firstMatch !== null) {
                $appendIfAvailable($firstMatch);
            }
        }

        foreach ($available as $remainingKey) {
            $appendIfAvailable($remainingKey);
        }

        return $selected;
    }

    public function hasAnyDashboardStat(?User $user): bool
    {
        $byDomain = $this->getAvailableCardKeysByDomain($user);

        return array_sum(array_map('count', $byDomain)) > 0;
    }

    protected function isSaudiEmployee(Employee $employee): bool
    {
        $employeeId = (int) $employee->getKey();

        return $this->saudiEmployeeCache[$employeeId] ??= Employee::query()
            ->saudi()
            ->whereKey($employeeId)
            ->exists();
    }

    /**
     * Normalize and validate dashboard date range filters on the server.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function normalizeDateRange(mixed $startDate, mixed $endDate): array
    {
        $start = $this->parseDateString(is_string($startDate) ? $startDate : null);
        $end = $this->parseDateString(is_string($endDate) ? $endDate : null);

        if ($start && $end && $start->gt($end)) {
            [$start, $end] = [$end, $start];
        }

        return [
            $start?->toDateString(),
            $end?->toDateString(),
        ];
    }

    /**
     * @param  array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}  $scope
     */
    public function applyEmployeeScope(Builder $query, array $scope): Builder
    {
        return $this->applyCompanyAndDirectBranchScope($query, $scope);
    }

    /**
     * @param  array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}  $scope
     */
    public function applyCompanyAndDirectBranchScope(Builder $query, array $scope): Builder
    {
        if ($scope['all']) {
            return $query;
        }

        $query->whereNotNull('company_id')
            ->whereIn('company_id', $scope['company_ids']);

        if ($scope['branch_id'] !== null) {
            $supervisedIds = $scope['supervised_company_ids'] ?? [];
            if ($supervisedIds !== []) {
                $query->where(fn (Builder $q) => $q->whereIn('company_id', $supervisedIds)->orWhere('branch_id', $scope['branch_id']));
            } else {
                $query->where('branch_id', $scope['branch_id']);
            }
        }

        return $query;
    }

    /**
     * @param  array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int, supervised_company_ids?: list<int>}  $scope
     */
    public function applyEmployeeRelatedScope(Builder $query, array $scope): Builder
    {
        if ($scope['all']) {
            return $query;
        }

        $query->whereNotNull('company_id')
            ->whereIn('company_id', $scope['company_ids']);

        if ($scope['branch_id'] !== null) {
            $supervisedIds = $scope['supervised_company_ids'] ?? [];
            if ($supervisedIds !== []) {
                $query->where(fn (Builder $q) => $q->whereIn('company_id', $supervisedIds)
                    ->orWhereHas('employee', fn (Builder $eq) => $eq->where('branch_id', $scope['branch_id'])));
            } else {
                $query->whereHas('employee', fn (Builder $q) => $q->where('branch_id', $scope['branch_id']));
            }
        }

        return $query;
    }

    /**
     * @param  array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}  $first
     * @param  array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}  $second
     */
    public function scopesMatch(array $first, array $second): bool
    {
        if ($first['all'] && $second['all']) {
            return true;
        }

        $firstIds = $first['company_ids'];
        $secondIds = $second['company_ids'];
        sort($firstIds);
        sort($secondIds);

        return $first['all'] === $second['all']
            && $first['branch_id'] === $second['branch_id']
            && $firstIds === $secondIds;
    }

    /**
     * Intersect two resolved scopes into a common scope.
     *
     * @param  array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}  $first
     * @param  array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}  $second
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}
     */
    public function intersectScopes(array $first, array $second): array
    {
        if (! $first['allowed'] || ! $second['allowed']) {
            return $this->deniedScope();
        }

        if ($first['all']) {
            return $second;
        }

        if ($second['all']) {
            return $first;
        }

        $commonCompanyIds = array_values(array_intersect($first['company_ids'], $second['company_ids']));
        if ($commonCompanyIds === []) {
            return $this->deniedScope();
        }

        if ($first['branch_id'] !== null && $second['branch_id'] !== null && $first['branch_id'] !== $second['branch_id']) {
            return $this->deniedScope();
        }

        return $this->allowedScope(
            companyIds: $commonCompanyIds,
            branchId: $first['branch_id'] ?? $second['branch_id'],
        );
    }

    /**
     * @param  array<string, bool>  $sources
     */
    protected function hasAnyAllowedSource(?User $user, array $sources): bool
    {
        if (! $user) {
            return false;
        }

        foreach ($sources as $permission => $supportsBranchScope) {
            if ($this->resolveSourceScope($user, $permission, $supportsBranchScope)['allowed']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}
     */
    protected function computeSourceScope(User $user, string $permission, bool $supportsBranchScope): array
    {
        if ($user->isSuperAdmin()) {
            return ['allowed' => true, 'all' => true, 'company_ids' => [], 'branch_id' => null, 'supervised_company_ids' => []];
        }

        $auth = app(CompanyAuthorizationService::class);
        $managedIds = $permission !== 'view_any_owner'
            ? $auth->managedCompanyIds($user)
            : ($user->isOwner() ? $this->getOwnedCompanyIdsCached($user) : []);

        if ($managedIds !== []) {
            $hasExplicitPerm = $auth->hasExplicitPermission($user, $permission);

            if (! $user->isOwner() && $user->branch_id !== null && ! $user->canAccessAllBranches()) {
                if ($hasExplicitPerm && $supportsBranchScope) {
                    $branchCompanyId = $this->getBranchCompanyIdCached((int) $user->branch_id);
                    $companyIds = $managedIds;
                    if ($branchCompanyId !== null && in_array($branchCompanyId, $this->getAccessibleCompanyIdsCached($user), true)) {
                        $companyIds = array_values(array_unique(array_merge($companyIds, [$branchCompanyId])));

                        return $this->allowedScope($companyIds, (int) $user->branch_id, $managedIds);
                    }
                }

                return $this->allowedScope($managedIds, null, $managedIds);
            }

            $companyIds = $hasExplicitPerm
                ? array_values(array_unique(array_merge($managedIds, $this->getAccessibleCompanyIdsCached($user))))
                : $managedIds;

            return $companyIds === [] ? $this->deniedScope() : $this->allowedScope($companyIds, null, $managedIds);
        }

        if (! $auth->hasExplicitPermission($user, $permission)) {
            return $this->deniedScope();
        }

        if ($user->branch_id !== null && ! $user->canAccessAllBranches()) {
            return $this->resolveBranchRestrictedScope($user, $supportsBranchScope);
        }

        $companyIds = $this->getAccessibleCompanyIdsCached($user);

        return $companyIds === [] ? $this->deniedScope() : $this->allowedScope($companyIds);
    }

    /**
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}
     */
    protected function resolveBranchRestrictedScope(User $user, bool $supportsBranchScope): array
    {
        if (! $supportsBranchScope) {
            return $this->deniedScope();
        }

        $branchCompanyId = $this->getBranchCompanyIdCached((int) $user->branch_id);
        $companyIds = $this->getAccessibleCompanyIdsCached($user);

        if ($companyIds === [] && $branchCompanyId !== null) {
            $companyIds = [$branchCompanyId];
        }

        if ($branchCompanyId === null || ! in_array($branchCompanyId, $companyIds, true)) {
            return $this->deniedScope();
        }

        return $this->allowedScope([$branchCompanyId], (int) $user->branch_id);
    }

    /**
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}
     */
    protected function deniedScope(): array
    {
        return ['allowed' => false, 'all' => false, 'company_ids' => [], 'branch_id' => null, 'supervised_company_ids' => []];
    }

    /**
     * @param  list<int>  $companyIds
     * @param  list<int>  $supervisedCompanyIds
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int, supervised_company_ids: list<int>}
     */
    protected function allowedScope(array $companyIds, ?int $branchId = null, array $supervisedCompanyIds = []): array
    {
        return ['allowed' => true, 'all' => false, 'company_ids' => $companyIds, 'branch_id' => $branchId, 'supervised_company_ids' => $supervisedCompanyIds];
    }

    /**
     * @return list<int>
     */
    protected function getOwnedCompanyIdsCached(User $user): array
    {
        $objectId = spl_object_id($user);

        return $this->ownedCompaniesCache[$objectId] ??= array_values(array_unique(array_filter(array_map('intval', $user->getOwnedCompanyIds()))));
    }

    /**
     * @return list<int>
     */
    protected function getDepartmentCompanyIdsCached(User $user): array
    {
        $objectId = spl_object_id($user);
        if (! array_key_exists($objectId, $this->departmentCompaniesCache)) {
            $dept = $user->employee?->department;
            $this->departmentCompaniesCache[$objectId] = ($dept && ! $dept->trashed())
                ? array_values(array_unique(array_filter(array_map('intval', $dept->getAssignedCompanyIds()))))
                : [];
        }

        return $this->departmentCompaniesCache[$objectId];
    }

    /**
     * @return list<int>
     */
    protected function getAccessibleCompanyIdsCached(User $user): array
    {
        $objectId = spl_object_id($user);

        return $this->accessibleCompaniesCache[$objectId] ??= array_values(array_unique(array_filter(array_map('intval', $user->getAccessibleCompanyIds()))));
    }

    protected function getBranchCompanyIdCached(int $branchId): ?int
    {
        if (! array_key_exists($branchId, $this->branchCompanyCache)) {
            $companyId = Branch::query()->whereKey($branchId)->value('company_id');
            $this->branchCompanyCache[$branchId] = is_numeric($companyId) ? (int) $companyId : null;
        }

        return $this->branchCompanyCache[$branchId];
    }

    protected function parseDateString(?string $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat('Y-m-d', trim($value));

            return $parsed && $parsed->format('Y-m-d') === trim($value) ? $parsed : null;
        } catch (Throwable) {
            return null;
        }
    }
}
