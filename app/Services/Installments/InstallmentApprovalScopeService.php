<?php

namespace App\Services\Installments;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Enums\UserType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Departments\DepartmentManagerResolverService;
use App\Services\Payroll\PayrollApprovalScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class InstallmentApprovalScopeService
{
    public const REVIEWER_PERMISSION = 'update_treasury_transaction';

    public static function authorizeSubmitter(
        User $submitter,
        string $operationType,
        int $companyId,
        ?Installment $installment = null,
        ?Employee $employee = null,
    ): void {
        if (! DepartmentManagerResolverService::isActiveStatus($submitter->status)) {
            throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_submit'));
        }

        $allowed = $operationType === InstallmentApprovalData::OPERATION_ADVANCE_DISBURSEMENT
            ? $submitter->can('create', Installment::class)
            : $submitter->can('create', InstallmentPayment::class);

        if (! $allowed) {
            throw new AuthorizationException(__('finance.installments.approval.errors.unauthorized_submit'));
        }

        if ($submitter->isSuperAdmin()) {
            return;
        }

        $authorizedCompanyIds = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($submitter));
        if ($authorizedCompanyIds === [] || ! in_array($companyId, $authorizedCompanyIds, true)) {
            throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
        }

        if ($submitter->branch_id && ! $submitter->canAccessAllBranches()) {
            $targetEmployee = $employee ?? $installment?->employee;
            if ($targetEmployee && $targetEmployee->branch_id && (int) $submitter->branch_id !== (int) $targetEmployee->branch_id) {
                throw new AuthorizationException(__('financial.errors.out_of_branch_scope'));
            }
        }
    }

    /**
     * Validate that the cash collector employee is active, belongs to the target company,
     * and falls within the submitter's authorized scope before establishing cash custody.
     */
    public static function validateCollectorForRepayment(
        User $submitter,
        int $companyId,
        ?int $collectorEmployeeId,
        ?int $targetBranchId = null,
    ): int {
        if (! $collectorEmployeeId || $collectorEmployeeId <= 0) {
            throw ValidationException::withMessages([
                'collector_employee_id' => __('financial.errors.collector_required'),
            ]);
        }

        $hasPrivilegedCompany = $submitter->isSuperAdmin()
            || app(CompanyAuthorizationService::class)->managesCompany($submitter, $companyId);

        if (! $hasPrivilegedCompany && (int) ($submitter->employee?->id ?? 0) !== $collectorEmployeeId) {
            throw ValidationException::withMessages([
                'collector_employee_id' => __('finance.installments.approval.errors.collector_unauthorized'),
            ]);
        }

        $collector = Employee::query()->with('user')->find($collectorEmployeeId);
        if (! $collector
            || ! DepartmentManagerResolverService::isActiveStatus($collector->status)
            || ($collector->user && ! DepartmentManagerResolverService::isActiveStatus($collector->user->status))) {
            throw ValidationException::withMessages([
                'collector_employee_id' => __('finance.installments.approval.errors.collector_inactive_or_invalid'),
            ]);
        }

        if ((int) $collector->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'collector_employee_id' => __('finance.installments.approval.errors.collector_company_mismatch'),
            ]);
        }

        if ($submitter->branch_id && ! $submitter->canAccessAllBranches()) {
            if ($collector->branch_id && (int) $collector->branch_id !== (int) $submitter->branch_id) {
                throw ValidationException::withMessages([
                    'collector_employee_id' => __('financial.errors.out_of_branch_scope'),
                ]);
            }
        }

        if ($targetBranchId && $collector->branch_id && (int) $collector->branch_id !== $targetBranchId && ! $submitter->isSuperAdmin()) {
            throw ValidationException::withMessages([
                'collector_employee_id' => __('financial.errors.out_of_branch_scope'),
            ]);
        }

        return (int) $collector->id;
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
     * @return Collection<int, User>
     */
    public static function findActiveSuperAdmins(?int $excludeUserId = null): Collection
    {
        return User::query()
            ->where('status', 'active')
            ->when($excludeUserId !== null, fn (Builder $q) => $q->where('id', '!=', $excludeUserId))
            ->where(function (Builder $q): void {
                $q->where('user_type', UserType::SUPER_ADMIN->value)
                    ->orWhereHas('roles', fn (Builder $r) => $r->where('name', 'Super Admin'));
            })
            ->get();
    }

    /**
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

        if ($request->source_type !== FinancialApprovalRequest::SOURCE_INSTALLMENT) {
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
        if ($request->source_type !== FinancialApprovalRequest::SOURCE_INSTALLMENT) {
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

        if ($request->source_type !== FinancialApprovalRequest::SOURCE_INSTALLMENT) {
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

        try {
            $data = InstallmentApprovalData::fromRequest($request);
        } catch (\Throwable) {
            return false;
        }

        $canCreate = $data->isAdvanceDisbursement()
            ? $user->can('create', Installment::class)
            : $user->can('create', InstallmentPayment::class);

        if (! $canCreate) {
            return false;
        }

        $authorizedCompanyIds = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user));

        return $authorizedCompanyIds !== [] && in_array($data->companyId, $authorizedCompanyIds, true);
    }

    public static function canSettleRejectedReceipt(User $user, FinancialApprovalRequest $request, bool $allowReturnedDirect = false): bool
    {
        if (! DepartmentManagerResolverService::isActiveStatus($user->status)) {
            return false;
        }

        if ($request->source_type !== FinancialApprovalRequest::SOURCE_INSTALLMENT
            || ($request->status !== FinancialApprovalStatus::REJECTED
                && ! ($allowReturnedDirect && $request->status === FinancialApprovalStatus::RETURNED && InstallmentApprovalData::isDirectRequest($request)))) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $companyId = static::resolveRequestCompanyId($request);
        if (! $companyId) {
            return false;
        }

        $hasPermission = $user->checkPermissionTo('reverse_financial_transaction')
            || $user->checkPermissionTo(self::REVIEWER_PERMISSION);

        if (! $hasPermission) {
            return false;
        }

        $authorizedCompanyIds = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user));
        $reviewerCovered = static::getReviewerCoveredCompanyIds($user);

        return in_array($companyId, $authorizedCompanyIds, true)
            || in_array($companyId, $reviewerCovered, true);
    }

    public static function canViewRequest(User $user, FinancialApprovalRequest $request): bool
    {
        if (! DepartmentManagerResolverService::isActiveStatus($user->status)) {
            return false;
        }

        if ($request->source_type !== FinancialApprovalRequest::SOURCE_INSTALLMENT) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if ((int) $request->submitted_by === (int) $user->id
            && ($user->can('create', Installment::class)
                || $user->can('viewAny', Installment::class)
                || $user->can('create', InstallmentPayment::class)
                || $user->can('viewAny', InstallmentPayment::class))) {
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

    public static function applyVisibleConditions(Builder $q, User $user): void
    {
        if ($user->isSuperAdmin()) {
            $q->whereRaw('1 = 1');

            return;
        }

        $hasCondition = false;

        if ($user->can('create', Installment::class)
            || $user->can('viewAny', Installment::class)
            || $user->can('create', InstallmentPayment::class)
            || $user->can('viewAny', InstallmentPayment::class)) {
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
            ->where('source_type', FinancialApprovalRequest::SOURCE_INSTALLMENT)
            ->where('status', FinancialApprovalStatus::PENDING_MANAGER->value)
            ->where('manager_user_id', $user->id)
            ->with(['companies:id', 'treasuryReviewer.employee.department'])
            ->get();

        if ($pendingRequests->isEmpty()) {
            return;
        }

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
        $fromMeta = $request->metadata['installment']['company_id'] ?? null;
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
