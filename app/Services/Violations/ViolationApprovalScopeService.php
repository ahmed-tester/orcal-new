<?php

namespace App\Services\Violations;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Department;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Models\Violation;
use App\Models\ViolationTransaction;
use App\Services\CompanyFormService;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Payroll\PayrollApprovalScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ViolationApprovalScopeService
{
    public const REVIEWER_PERMISSION = 'approve_violation_transaction';

    /**
     * Authorize that the submitter can submit a violation fund request for the given company and violations.
     *
     * @param  Collection<int, Violation>  $violations
     */
    public static function authorizeSubmitter(User $submitter, int $companyId, Collection $violations): void
    {
        if (! DepartmentManagerResolverService::isActiveStatus($submitter->status)) {
            throw new AuthorizationException(__('violations.transactions.errors.unauthorized_submit'));
        }

        if (! $submitter->can('create', ViolationTransaction::class)) {
            throw new AuthorizationException(__('violations.transactions.errors.unauthorized_submit'));
        }

        if (! $submitter->isSuperAdmin()) {
            $authorizedCompanyIds = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($submitter));
            if ($authorizedCompanyIds === [] || ! in_array($companyId, $authorizedCompanyIds, true)) {
                throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
            }
        }

        foreach ($violations as $violation) {
            if ((int) $violation->company_id !== $companyId) {
                throw new AuthorizationException(__('violations.transactions.errors.violation_company_mismatch'));
            }
        }
    }

    public static function isEligibleReviewer(User $user, ?int $excludeSubmitterId = null): bool
    {
        if (! DepartmentManagerResolverService::isActiveStatus($user->status)) {
            return false;
        }

        if ($excludeSubmitterId !== null && (int) $user->id === $excludeSubmitterId) {
            return false;
        }

        if (! $user->checkPermissionTo(self::REVIEWER_PERMISSION)) {
            return false;
        }

        return DepartmentManagerResolverService::resolveForUser($user)['ok'];
    }

    /**
     * Return all company IDs covered by the violation fund reviewer's department subtree.
     *
     * @return list<int>
     */
    public static function getReviewerCoveredCompanyIds(User $user): array
    {
        if (! DepartmentManagerResolverService::isActiveStatus($user->status)
            || ! $user->checkPermissionTo(self::REVIEWER_PERMISSION)) {
            return [];
        }

        $resolved = DepartmentManagerResolverService::resolveForUser($user);
        if (! $resolved['ok'] || ! $resolved['department']) {
            return [];
        }

        $subtreeIds = PayrollApprovalScopeService::getDepartmentSubtreeIds($resolved['department']);
        if ($subtreeIds === []) {
            return [];
        }

        $departments = Department::query()
            ->with('companies:id')
            ->whereIn('id', $subtreeIds)
            ->get();

        $companyIds = [];
        foreach ($departments as $dept) {
            foreach ($dept->getAssignedCompanyIds() as $companyId) {
                $companyIds[(int) $companyId] = (int) $companyId;
            }
        }

        return array_values($companyIds);
    }

    public static function coversCompany(User $user, int $companyId, ?int $excludeSubmitterId = null): bool
    {
        if ($companyId <= 0) {
            return false;
        }

        if ($excludeSubmitterId !== null && (int) $user->id === $excludeSubmitterId) {
            return false;
        }

        return in_array($companyId, static::getReviewerCoveredCompanyIds($user), true);
    }

    /**
     * Find all active violation fund reviewers covering the company, strictly excluding the submitter.
     * Pre-filters permission holders in SQL with eager loading to avoid N+1 scans over all users.
     *
     * @return Collection<int, User>
     */
    public static function findEligibleReviewers(int $companyId, int $excludeSubmitterId): Collection
    {
        if ($companyId <= 0) {
            return collect();
        }

        return User::query()
            ->with(['employee.department', 'roles.permissions', 'permissions'])
            ->where('status', 'active')
            ->where('id', '!=', $excludeSubmitterId)
            ->whereHas('employee', fn (Builder $q) => $q->where('status', 'active')->whereNotNull('department_id'))
            ->where(function (Builder $q): void {
                $q->whereHas('permissions', fn (Builder $p) => $p->where('name', self::REVIEWER_PERMISSION))
                    ->orWhereHas('roles.permissions', fn (Builder $p) => $p->where('name', self::REVIEWER_PERMISSION));
            })
            ->get()
            ->filter(fn (User $user): bool => static::coversCompany($user, $companyId, $excludeSubmitterId))
            ->values();
    }

    /**
     * Re-validate the actual reviewer, submitter exclusion, company coverage, and Layer 1 manager path.
     *
     * @return array{ok: bool, reason: ?string, resolved: ?array<string, mixed>}
     */
    public static function validatePendingManagerPath(FinancialApprovalRequest $request): array
    {
        if (! $request->treasury_reviewer_id || ! $request->manager_department_id || ! $request->manager_user_id) {
            return ['ok' => false, 'reason' => 'missing_reviewer_or_manager_route', 'resolved' => null];
        }

        if ((int) $request->treasury_reviewer_id === (int) $request->submitted_by) {
            return ['ok' => false, 'reason' => 'submitter_cannot_review_own_request', 'resolved' => null];
        }

        $reviewer = User::query()->with('employee.department')->find($request->treasury_reviewer_id);
        if (! $reviewer || ! static::isEligibleReviewer($reviewer, (int) $request->submitted_by)) {
            return ['ok' => false, 'reason' => 'reviewer_no_longer_eligible', 'resolved' => null];
        }

        $companyId = static::resolveRequestCompanyId($request);
        if (! $companyId || ! static::coversCompany($reviewer, $companyId, (int) $request->submitted_by)) {
            return ['ok' => false, 'reason' => 'reviewer_coverage_changed', 'resolved' => null];
        }

        $resolved = DepartmentManagerResolverService::resolveForUser($reviewer);
        if (! $resolved['ok'] || ! $resolved['root_department'] || ! $resolved['manager_user']) {
            return ['ok' => false, 'reason' => 'manager_path_unavailable', 'resolved' => null];
        }

        if ((int) $resolved['department']?->id !== (int) $request->treasury_reviewer_department_id
            || (int) $resolved['root_department']->id !== (int) $request->manager_department_id
            || (int) $resolved['manager_user']->id !== (int) $request->manager_user_id) {
            return ['ok' => false, 'reason' => 'approval_route_changed', 'resolved' => $resolved];
        }

        return ['ok' => true, 'reason' => null, 'resolved' => $resolved];
    }

    public static function isAssignedManager(User $user, FinancialApprovalRequest $request): bool
    {
        if (! DepartmentManagerResolverService::isActiveStatus($user->status)) {
            return false;
        }

        if ($request->source_type !== FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION) {
            return false;
        }

        if ((int) $request->manager_user_id !== (int) $user->id) {
            return false;
        }

        if ($request->status === FinancialApprovalStatus::PENDING_MANAGER) {
            return static::validatePendingManagerPath($request)['ok'];
        }

        return true;
    }

    public static function canReviewFirstStage(User $user, FinancialApprovalRequest $request): bool
    {
        if ($request->source_type !== FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION) {
            return false;
        }

        if ($request->status !== FinancialApprovalStatus::PENDING_TREASURY) {
            return false;
        }

        $companyId = static::resolveRequestCompanyId($request);
        if (! $companyId) {
            return false;
        }

        return static::coversCompany($user, $companyId, (int) $request->submitted_by);
    }

    public static function canReroute(User $user, FinancialApprovalRequest $request): bool
    {
        if (! DepartmentManagerResolverService::isActiveStatus($user->status)) {
            return false;
        }

        if ($request->source_type !== FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION) {
            return false;
        }

        if (! in_array($request->status, [
            FinancialApprovalStatus::PENDING_TREASURY,
            FinancialApprovalStatus::PENDING_MANAGER,
        ], true)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->can('create', ViolationTransaction::class)) {
            return false;
        }

        try {
            $data = ViolationApprovalData::fromRequest($request);
        } catch (\Throwable) {
            return false;
        }

        $authorizedCompanyIds = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user));
        if ($authorizedCompanyIds === [] || ! in_array($data->companyId, $authorizedCompanyIds, true)) {
            return false;
        }

        $violationIds = $data->violationIds();
        if ($violationIds !== []) {
            $matchingCount = Violation::query()
                ->where('company_id', $data->companyId)
                ->whereIn('id', $violationIds)
                ->count();

            if ($matchingCount !== count($violationIds)) {
                return false;
            }
        }

        return true;
    }

    public static function canViewRequest(User $user, FinancialApprovalRequest $request): bool
    {
        if (! DepartmentManagerResolverService::isActiveStatus($user->status)) {
            return false;
        }

        if ($request->source_type !== FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if ((int) $request->submitted_by === (int) $user->id
            && ($user->can('create', ViolationTransaction::class) || $user->can('viewAny', ViolationTransaction::class))) {
            return true;
        }

        if ($request->status === FinancialApprovalStatus::PENDING_TREASURY) {
            return static::canReviewFirstStage($user, $request);
        }

        if ($request->status === FinancialApprovalStatus::PENDING_MANAGER) {
            if (static::isAssignedManager($user, $request)) {
                return true;
            }

            if ((int) $request->treasury_reviewer_id === (int) $user->id) {
                $companyId = static::resolveRequestCompanyId($request);

                return $companyId !== null && static::coversCompany($user, $companyId, (int) $request->submitted_by);
            }

            return false;
        }

        if ((int) $request->treasury_reviewer_id === (int) $user->id && $user->checkPermissionTo(self::REVIEWER_PERMISSION)) {
            return true;
        }

        if ((int) $request->manager_user_id === (int) $user->id) {
            return true;
        }

        return false;
    }

    /**
     * Apply violation-fund visibility predicates inside an already-grouped source_type query.
     */
    public static function applyVisibleConditions(Builder $q, User $user): void
    {
        if ($user->isSuperAdmin()) {
            $q->whereRaw('1 = 1');

            return;
        }

        $hasCondition = false;

        if ($user->can('create', ViolationTransaction::class) || $user->can('viewAny', ViolationTransaction::class)) {
            $q->where('submitted_by', $user->id);
            $hasCondition = true;
        }

        $hasCondition = static::applyReviewerVisibleScope($q, $user, $hasCondition);
        static::applyManagerVisibleScope($q, $user, $hasCondition);
    }

    protected static function applyReviewerVisibleScope(Builder $q, User $user, bool $hasCondition): bool
    {
        $coveredCompanyIds = static::getReviewerCoveredCompanyIds($user);

        if ($coveredCompanyIds !== []) {
            $method = $hasCondition ? 'orWhere' : 'where';
            $q->{$method}(function (Builder $pendingReview) use ($user, $coveredCompanyIds): void {
                $pendingReview->where('status', FinancialApprovalStatus::PENDING_TREASURY->value)
                    ->where('submitted_by', '!=', $user->id)
                    ->whereHas('companies')
                    ->whereDoesntHave('companies', fn (Builder $c) => $c->whereNotIn('companies.id', $coveredCompanyIds));
            });
            $hasCondition = true;

            $q->orWhere(function (Builder $pendingManagerReviewer) use ($user, $coveredCompanyIds): void {
                $pendingManagerReviewer->where('status', FinancialApprovalStatus::PENDING_MANAGER->value)
                    ->where('treasury_reviewer_id', $user->id)
                    ->where('submitted_by', '!=', $user->id)
                    ->whereHas('companies')
                    ->whereDoesntHave('companies', fn (Builder $c) => $c->whereNotIn('companies.id', $coveredCompanyIds));
            });
        }

        if ($user->checkPermissionTo(self::REVIEWER_PERMISSION)) {
            $method = $hasCondition ? 'orWhere' : 'where';
            $q->{$method}(function (Builder $historicalReviewer) use ($user): void {
                $historicalReviewer->where('treasury_reviewer_id', $user->id)
                    ->whereNotIn('status', [
                        FinancialApprovalStatus::PENDING_TREASURY->value,
                        FinancialApprovalStatus::PENDING_MANAGER->value,
                    ]);
            });
            $hasCondition = true;
        }

        return $hasCondition;
    }

    protected static function applyManagerVisibleScope(Builder $q, User $user, bool $hasCondition): void
    {
        $method = $hasCondition ? 'orWhere' : 'where';
        $q->{$method}(function (Builder $historicalManager) use ($user): void {
            $historicalManager->where('manager_user_id', $user->id)
                ->where('status', '!=', FinancialApprovalStatus::PENDING_MANAGER->value);
        });

        $pendingRequests = FinancialApprovalRequest::query()
            ->where('source_type', FinancialApprovalRequest::SOURCE_VIOLATION_TRANSACTION)
            ->where('status', FinancialApprovalStatus::PENDING_MANAGER->value)
            ->where('manager_user_id', $user->id)
            ->with(['companies:id', 'treasuryReviewer.employee.department'])
            ->get();

        if ($pendingRequests->isEmpty()) {
            return;
        }

        // Memoize route validation per (reviewer, company, dept, manager, submitter) tuple to prevent N+1 on large lists.
        $routeCache = [];
        $validIds = [];

        foreach ($pendingRequests as $req) {
            $companyId = static::resolveRequestCompanyId($req);
            $cacheKey = implode(':', [
                (int) $req->treasury_reviewer_id,
                (int) $req->treasury_reviewer_department_id,
                (int) $req->manager_department_id,
                (int) $req->manager_user_id,
                (int) $companyId,
                (int) $req->submitted_by === (int) $req->treasury_reviewer_id ? '1' : '0',
            ]);

            if (! array_key_exists($cacheKey, $routeCache)) {
                $routeCache[$cacheKey] = static::isAssignedManager($user, $req);
            }

            if ($routeCache[$cacheKey]) {
                $validIds[] = $req->id;
            }
        }

        if ($validIds !== []) {
            $q->orWhereIn('id', $validIds);
        }
    }

    public static function resolveRequestCompanyId(FinancialApprovalRequest $request): ?int
    {
        $fromMeta = $request->metadata['violation']['company_id'] ?? null;
        if (is_numeric($fromMeta) && (int) $fromMeta > 0) {
            return (int) $fromMeta;
        }

        $companyIds = $request->relationLoaded('companies')
            ? $request->companies->modelKeys()
            : $request->companies()->pluck('companies.id')->all();

        $first = $companyIds[0] ?? null;

        return is_numeric($first) && (int) $first > 0 ? (int) $first : null;
    }
}
