<?php

namespace App\Services\Panel;

use App\Filament\Pages\NotificationsReport;
use App\Models\Branch;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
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

    /** @var array<string, array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}> */
    protected array $sourceScopeCache = [];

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
        return $this->hasAnyAllowedSource($user, self::MANAGEMENT_SOURCES);
    }

    /**
     * Check whether the user can view at least one financial stat card.
     */
    public function canViewFinancialStats(?User $user): bool
    {
        return $this->hasAnyAllowedSource($user, self::FINANCIAL_SOURCES);
    }

    /**
     * Check whether the user can view the notifications banner widget.
     */
    public function canViewNotificationsBanner(?User $user): bool
    {
        return $user !== null
            && $user->isSuperAdmin()
            && NotificationsReport::canAccess();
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
            $query->where('branch_id', $scope['branch_id']);
        }

        return $query;
    }

    /**
     * @param  array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}  $scope
     */
    public function applyEmployeeRelatedScope(Builder $query, array $scope): Builder
    {
        if ($scope['all']) {
            return $query;
        }

        $query->whereNotNull('company_id')
            ->whereIn('company_id', $scope['company_ids']);

        if ($scope['branch_id'] !== null) {
            $query->whereHas('employee', fn (Builder $q) => $q->where('branch_id', $scope['branch_id']));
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
            return ['allowed' => true, 'all' => true, 'company_ids' => [], 'branch_id' => null];
        }

        if ($user->isOwner()) {
            return $this->resolveOwnerScope($user, $permission);
        }

        if (! $this->hasDirectOrRolePermission($user, $permission)) {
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
    protected function resolveOwnerScope(User $user, string $permission): array
    {
        $companyIds = $this->getOwnedCompanyIdsCached($user);

        if ($this->hasDirectOrRolePermission($user, $permission)) {
            $deptCompanyIds = $this->getDepartmentCompanyIdsCached($user);
            if ($deptCompanyIds !== []) {
                $companyIds = array_values(array_unique(array_merge($companyIds, $deptCompanyIds)));
            }
        }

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
        return ['allowed' => false, 'all' => false, 'company_ids' => [], 'branch_id' => null];
    }

    /**
     * @param  list<int>  $companyIds
     * @return array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}
     */
    protected function allowedScope(array $companyIds, ?int $branchId = null): array
    {
        return ['allowed' => true, 'all' => false, 'company_ids' => $companyIds, 'branch_id' => $branchId];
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
