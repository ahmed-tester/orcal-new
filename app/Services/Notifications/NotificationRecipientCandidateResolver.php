<?php

namespace App\Services\Notifications;

use App\Enums\UserType;
use App\Models\AssetFund;
use App\Models\AssetFundVoucher;
use App\Models\Branch;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\DebtCollection;
use App\Models\Directive;
use App\Models\Employee;
use App\Models\InstallmentPayment;
use App\Models\Mail\MailAccount;
use App\Models\Mail\MailAttachment;
use App\Models\Mail\MailConversation;
use App\Models\Mail\MailMessage;
use App\Models\Mail\MailSyncLog;
use App\Models\Owner;
use App\Models\PerformanceEscalation;
use App\Models\TaskAssignmentItem;
use App\Models\User;
use App\Services\Authorization\AuthorizationRequestCache;
use App\Services\CompanyAuthorizationService;
use App\Services\Layer3CompanySupervisionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Resolves candidate users and O(1) batch authorization helpers for notification delivery,
 * keeping standard record broadcasts free of full-table scans and N+1 queries.
 */
class NotificationRecipientCandidateResolver
{
    private static function hasTable(string $table): bool
    {
        return app(AuthorizationRequestCache::class)->hasTable($table);
    }

    /**
     * Determine whether the notification uses standard record-update routing rather than
     * a specialized targeted mode or mail/handover/escalation flow.
     *
     * @param  array<string, mixed>  $context
     */
    public static function isStandardRouting(Model $record, array $context): bool
    {
        return ($context['routing_mode'] ?? null) === null
            && ! $record instanceof CashHandover
            && ! $record instanceof PerformanceEscalation
            && ! $record instanceof MailMessage
            && ! $record instanceof MailConversation
            && ! $record instanceof MailAttachment
            && ! $record instanceof MailAccount
            && ! $record instanceof MailSyncLog;
    }

    /**
     * Fetch active candidate users and build the precomputed batch evaluation context.
     *
     * @param  list<string>  $permissions
     * @param  array<int, true>  $excludedMap
     * @param  array<string, mixed>  $context
     * @return array{candidates: Collection<int, User>, evalContext: array<string, mixed>}
     */
    public static function fetchCandidatesAndContext(
        Model $record,
        array $permissions,
        ?int $targetCompanyId,
        array $excludedMap,
        array $context,
    ): array {
        $isStandardRouting = static::isStandardRouting($record, $context);

        $supervisorUserIdsMap = [];
        if ($targetCompanyId !== null && ! $record instanceof Owner) {
            $supervisorUserIdsMap = app(Layer3CompanySupervisionService::class)
                ->resolveSupervisorUserIdsForCompany((int) $targetCompanyId);
        }

        $hasDepartments = static::hasTable('departments');
        $hasCompanyDeptPivot = $hasDepartments && static::hasTable('company_department');
        $eagerRelations = ['employee', 'owners', 'roles.permissions', 'permissions'];
        if (! $isStandardRouting) {
            if ($hasDepartments) {
                $eagerRelations[] = $hasCompanyDeptPivot ? 'employee.department.companies:id' : 'employee.department';
            }
            if (static::hasTable('employee_details')) {
                $eagerRelations[] = 'employee.details:id,employee_id,nationality';
            }
        }

        $candidatesQuery = User::query()
            ->where('status', 'active')
            ->with($eagerRelations);

        if ($isStandardRouting && ! OperationsNotificationDiagnostics::supports($record::class)) {
            static::applyStandardCandidateFilter(
                $candidatesQuery,
                $targetCompanyId,
                $permissions,
                array_keys($supervisorUserIdsMap),
                $hasDepartments,
                $hasCompanyDeptPivot,
            );
        }

        $candidates = $candidatesQuery->get();

        $evalContext = $context;
        $evalContext['_batch_mode'] = true;
        $evalContext['_excluded_user_ids_map'] = $excludedMap;

        if ($targetCompanyId !== null && ! $record instanceof Owner) {
            $managedMap = $supervisorUserIdsMap;
            $companyIdInt = (int) $targetCompanyId;
            foreach ($candidates as $candidate) {
                if ($candidate->owners->contains(fn ($owner): bool => (int) $owner->company_id === $companyIdInt
                    && (! isset($owner->status) || Layer3CompanySupervisionService::isActiveStatus($owner->status)))) {
                    $managedMap[(int) $candidate->id] = true;
                }
            }
            $evalContext['_precomputed_managed_user_ids'] = $managedMap;
        }

        if ($isStandardRouting && $hasDepartments) {
            $managedMapForLoad = $evalContext['_precomputed_managed_user_ids'] ?? [];
            $staffCandidates = $candidates->filter(fn (User $u): bool => ! isset($managedMapForLoad[(int) $u->id])
                && ! $u->isSuperAdmin()
                && ! $u->isOwner()
                && $u->employee?->department_id !== null);
            if ($staffCandidates->isNotEmpty()) {
                $staffCandidates->load($hasCompanyDeptPivot ? 'employee.department.companies:id' : 'employee.department');
            }
        }

        return [
            'candidates' => $candidates,
            'evalContext' => $evalContext,
        ];
    }

    /**
     * Check whether the user manages the given company, using the precomputed O(1) hash map
     * in batch mode and falling back to a live fresh check on deferred delivery.
     *
     * @param  array<string, mixed>  $context
     */
    public static function userManagesCompanyInContext(User $user, int $companyId, array $context): bool
    {
        if (array_key_exists('_precomputed_managed_user_ids', $context) && is_array($context['_precomputed_managed_user_ids'])) {
            return isset($context['_precomputed_managed_user_ids'][(int) $user->id]);
        }

        return app(CompanyAuthorizationService::class)->managesCompany($user, $companyId, fresh: true);
    }

    /**
     * Check permissions from eager-loaded relations without triggering extra queries.
     *
     * @param  list<string>  $permissions
     */
    public static function userHasAnyPreloadedPermission(User $user, array $permissions): bool
    {
        if ($permissions === []) {
            return false;
        }

        if ($user->relationLoaded('permissions') && $user->relationLoaded('roles')) {
            $wanted = array_fill_keys($permissions, true);

            foreach ($user->permissions as $permission) {
                if (isset($wanted[$permission->name])) {
                    return true;
                }
            }

            foreach ($user->roles as $role) {
                if ($role->relationLoaded('permissions')) {
                    foreach ($role->permissions as $permission) {
                        if (isset($wanted[$permission->name])) {
                            return true;
                        }
                    }
                }
            }

            return false;
        }

        return $user->hasAnyPermission($permissions);
    }

    /**
     * Determine whether the record's update policy is standard company-scoped authorization.
     */
    public static function supportsFastBatchPolicyCheck(Model $record): bool
    {
        return ! ($record instanceof Owner
            || $record instanceof User
            || $record instanceof AssetFund
            || $record instanceof AssetFundVoucher
            || $record instanceof Directive);
    }

    /**
     * Verify in memory (zero queries) that a non-owner staff user has access to the target
     * company under both CompanyAuthorizationService and User::getAccessibleCompanyIds().
     */
    public static function userHasCompanyAccessInMemory(User $user, int $companyId): bool
    {
        $employee = $user->employee;
        $hasActiveEmployee = $employee instanceof Employee && ! $employee->trashed();

        $deptCompanyIds = [];
        if ($hasActiveEmployee && $employee->department && ! $employee->department->trashed()) {
            $deptCompanyIds = array_map('intval', $employee->department->getAssignedCompanyIds());
        }
        $deptCompanyMap = array_fill_keys($deptCompanyIds, true);

        $authorizedByPolicy = ($hasActiveEmployee && (int) ($employee->company_id ?? 0) === $companyId)
            || isset($deptCompanyMap[$companyId]);

        $authorizedByUser = ((int) ($user->company_id ?? 0) === $companyId)
            || isset($deptCompanyMap[$companyId]);

        return $authorizedByPolicy && $authorizedByUser;
    }

    /**
     * Mirror CompanyAuthorizationService::requiresBranchProof() for model records
     * so batch recipient evaluation matches live Gate authorization on branchless records.
     */
    public static function recordRequiresBranchProof(Model $record): bool
    {
        if ($record instanceof Company) {
            return false;
        }

        if ($record instanceof Branch) {
            return $record->exists;
        }

        if ($record instanceof DebtCollection
            || $record instanceof InstallmentPayment
            || $record instanceof TaskAssignmentItem) {
            return true;
        }

        return app(AuthorizationRequestCache::class)->hasColumn($record->getTable(), 'branch_id')
            || method_exists($record, 'employee');
    }

    /**
     * Narrow active users in SQL to super admins, owners, eligible Layer 3 supervisors,
     * and permitted staff within the target company scope.
     *
     * @param  list<string>  $permissions
     * @param  list<int>  $supervisorIds
     */
    private static function applyStandardCandidateFilter(
        Builder $candidatesQuery,
        ?int $targetCompanyId,
        array $permissions,
        array $supervisorIds,
        bool $hasDepartments,
        bool $hasCompanyDeptPivot,
    ): void {
        $candidatesQuery->where(function (Builder $query) use (
            $targetCompanyId,
            $permissions,
            $supervisorIds,
            $hasDepartments,
            $hasCompanyDeptPivot,
        ): void {
            $query->where('user_type', UserType::SUPER_ADMIN->value)
                ->orWhereHas('roles', fn (Builder $q) => $q->where('name', 'Super Admin'))
                ->orWhere('user_type', UserType::OWNER->value)
                ->orWhereHas('owners', function (Builder $q) use ($targetCompanyId): void {
                    if ($targetCompanyId !== null) {
                        $q->where('company_id', (int) $targetCompanyId);
                    }
                });

            if ($supervisorIds !== []) {
                $query->orWhereIn('id', $supervisorIds);
            }

            if ($permissions !== []) {
                $query->orWhere(function (Builder $staffQuery) use ($permissions, $targetCompanyId, $hasDepartments, $hasCompanyDeptPivot): void {
                    $staffQuery->where(function (Builder $permQuery) use ($permissions): void {
                        $permQuery->whereHas('permissions', fn (Builder $q) => $q->whereIn('name', $permissions))
                            ->orWhereHas('roles.permissions', fn (Builder $q) => $q->whereIn('name', $permissions));
                    });

                    if ($targetCompanyId !== null) {
                        $companyIdInt = (int) $targetCompanyId;
                        $staffQuery->where(function (Builder $scopeQuery) use ($companyIdInt, $hasDepartments, $hasCompanyDeptPivot): void {
                            $scopeQuery->whereHas('employee', fn (Builder $q) => $q->where('company_id', $companyIdInt));

                            if ($hasDepartments) {
                                $scopeQuery->orWhereHas('employee.department', function (Builder $deptQuery) use ($companyIdInt, $hasCompanyDeptPivot): void {
                                    $deptQuery->where('company_id', $companyIdInt);
                                    if ($hasCompanyDeptPivot) {
                                        $deptQuery->orWhereHas('companies', fn (Builder $cq) => $cq->where('companies.id', $companyIdInt));
                                    }
                                });
                            }
                        });
                    }
                });
            }
        });
    }
}
