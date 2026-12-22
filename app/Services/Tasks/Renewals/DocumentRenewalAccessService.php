<?php

namespace App\Services\Tasks\Renewals;

use App\Enums\GeneralStatus;
use App\Models\Department;
use App\Models\Employee;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Tasks\Renewals\Access\RenewalActionPolicyService;
use App\Services\Tasks\Renewals\Access\RenewalClaimantResolver;
use App\Services\Tasks\Renewals\Access\RenewalDepartmentScopeService;
use App\Services\Tasks\Renewals\Access\RenewalLegacyPermissionService;
use App\Services\Tasks\Renewals\Access\RenewalManagerResolver;
use App\Services\Tasks\Renewals\Access\RenewalTreasuryAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DocumentRenewalAccessService
{
    /**
     * Resolve all company IDs covered by active Layer 3 subdepartments under
     * a given active Layer 1 administration. Never treats is_global as all companies.
     *
     * @return array<int, int>
     */
    public static function companyIdsCoveredByAdministration(Department $administration): array
    {
        return RenewalDepartmentScopeService::companyIdsCoveredByAdministration($administration);
    }

    /**
     * Resolve all company IDs covered by all active Layer 1 administrations
     * currently managed by the given employee.
     *
     * @return array<int, int>
     */
    public static function coveredCompanyIdsForManager(Employee $employee): array
    {
        return RenewalDepartmentScopeService::coveredCompanyIdsForManager($employee);
    }

    /**
     * Build a request-scoped, zero-N+1 resolver for eligible managers across all
     * companies and document types. Eager-loads active departments, managers,
     * users, and permissions once.
     *
     * @return \Closure(int, string): Collection<int, Employee>
     */
    public static function buildEligibleManagersResolver(): \Closure
    {
        return RenewalClaimantResolver::buildEligibleManagersResolver();
    }

    /**
     * Return all eligible Layer 1 manager employees who can claim a renewal request
     * for the given company and document type. Deduplicated by employee ID.
     * Does NOT use Gate::before / super_admin bypass.
     *
     * @return Collection<int, Employee>
     */
    public static function eligibleManagersFor(int $companyId, string $documentType): Collection
    {
        return RenewalClaimantResolver::eligibleManagersFor($companyId, $documentType);
    }

    /**
     * Check whether the user holds the renewal permission explicitly
     * (direct or role-granted), ignoring Gate::before super_admin bypass.
     */
    public static function userHasExplicitRenewalPermission(User $user, string $permission): bool
    {
        return RenewalLegacyPermissionService::userHasExplicitRenewalPermission($user, $permission);
    }

    /**
     * @return array<int, string>
     */
    public static function directRenewalPermissions(User $user): array
    {
        return RenewalLegacyPermissionService::directRenewalPermissions($user);
    }

    /**
     * @return array<int, string>
     */
    public static function roleInheritedRenewalPermissions(User $user): array
    {
        return RenewalLegacyPermissionService::roleInheritedRenewalPermissions($user);
    }

    /**
     * Resolve active owned company IDs for a user, strictly requiring
     * both users.status = active and owners.status = active.
     *
     * @return list<int>
     */
    public static function activeOwnedCompanyIdsForUser(User $user): array
    {
        return RenewalDepartmentScopeService::activeOwnedCompanyIdsForUser($user);
    }

    public static function isActiveOwnerOfCompany(User $user, int $companyId): bool
    {
        return RenewalDepartmentScopeService::isActiveOwnerOfCompany($user, $companyId);
    }

    /**
     * Active owner user IDs for a company (owners.status = active AND users.status = active).
     *
     * @return list<int>
     */
    public static function activeOwnerUserIdsForCompany(int $companyId): array
    {
        return RenewalDepartmentScopeService::activeOwnerUserIdsForCompany($companyId);
    }

    /**
     * Companies where the user holds v2 renewal responsibility
     * (active actual ownership UNION eligible Layer 3 supervision).
     *
     * @return list<int>
     */
    public static function v2ResponsibleCompanyIdsForUser(User $user, bool $fresh = false): array
    {
        return RenewalDepartmentScopeService::v2ResponsibleCompanyIdsForUser($user, $fresh);
    }

    public static function isActiveOwnerOrLayer3Supervisor(User $user, int $companyId, bool $fresh = false): bool
    {
        return RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, $companyId, $fresh);
    }

    /**
     * Live single-source-of-truth resolver for eligible v2 renewal claimants of a company:
     * active actual owners + eligible Layer 3 supervisors, deduplicated by user_id and
     * filtered to active, non-temporary Saudi employees (deduplicated by employee_id).
     *
     * When $currentRead is true (inside a transaction before auto-assignment), uses
     * sharedLock() in a fixed deterministic order (owners -> departments -> employees -> users)
     * so MySQL REPEATABLE READ observes latest committed membership/ownership changes.
     *
     * @return Collection<int, Employee>
     */
    public static function eligibleClaimantsForCompany(int $companyId, bool $currentRead = false): Collection
    {
        return RenewalClaimantResolver::eligibleClaimantsForCompany($companyId, $currentRead);
    }

    /**
     * Request-scoped, zero-N+1 batch resolver for v2 eligible claimants across companies.
     * Preloads active owners, valid Layer 3 department chains, and eligible Saudi employees once.
     *
     * @return \Closure(int, string): Collection<int, Employee>
     */
    public static function buildEligibleClaimantsResolver(): \Closure
    {
        return RenewalClaimantResolver::buildEligibleClaimantsResolver();
    }

    /**
     * Explain why a viewer cannot claim an available v2 renewal request (e.g. active owner without employee record).
     */
    public static function claimIneligibilityReason(User $user, UnifiedDeficiencyTask $request): ?string
    {
        return RenewalActionPolicyService::claimIneligibilityReason($user, $request);
    }

    public static function canAccessPage(User $user): bool
    {
        if (! RenewalDepartmentScopeService::isUserActive($user)) {
            return false;
        }

        if ($user->isSuperAdmin()
            || $user->isOwner()
            || RenewalDepartmentScopeService::activeOwnedCompanyIdsForUser($user) !== []
            || Layer3CompanySupervisionService::hasAnySupervisedCompanies($user)
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction')) {
            return true;
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee) {
            return false;
        }

        if (RenewalLegacyPermissionService::directRenewalPermissions($user) !== []
            || RenewalLegacyPermissionService::roleInheritedRenewalPermissions($user) !== []) {
            return true;
        }

        if (Department::query()
            ->whereNull('parent_id')
            ->where('status', GeneralStatus::ACTIVE->value)
            ->where('manager_id', $employee->id)
            ->exists()) {
            return true;
        }

        return UnifiedDeficiencyTask::query()
            ->documentRenewals()
            ->where('responsible_employee_id', $employee->id)
            ->where(function (Builder $ver): void {
                $ver->whereNull('metadata->workflow_version')
                    ->orWhere('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1);
            })
            ->exists();
    }

    public static function canClaim(User $user, UnifiedDeficiencyTask $request): bool
    {
        return RenewalActionPolicyService::canClaim($user, $request);
    }

    public static function canEditRenewalWork(User $user, UnifiedDeficiencyTask $request): bool
    {
        return RenewalActionPolicyService::canEditRenewalWork($user, $request);
    }

    public static function canBeAssignedAsTarget(Employee $targetEmployee, UnifiedDeficiencyTask $request): bool
    {
        return RenewalClaimantResolver::canBeAssignedAsTarget($targetEmployee, $request);
    }

    /**
     * @return array<int, string>
     */
    public static function reassignTargetOptions(UnifiedDeficiencyTask $request): array
    {
        return RenewalClaimantResolver::reassignTargetOptions($request);
    }

    public static function isUserActive(User $user): bool
    {
        return RenewalDepartmentScopeService::isUserActive($user);
    }

    public static function userRestrictedBranchId(User $user, ?int $companyId = null): ?int
    {
        return RenewalDepartmentScopeService::userRestrictedBranchId($user, $companyId);
    }

    public static function canApproveManager(User $user, UnifiedDeficiencyTask $request, bool $currentRead = false): bool
    {
        return RenewalManagerResolver::canApproveManager($user, $request, $currentRead);
    }

    /**
     * Resolve and validate the live Layer 1 administration manager route for a V2 renewal request.
     * Deliberately does NOT require any of the 9 legacy renewal permissions (Batch 2B decision 2026-12-21)
     * and does NOT allow super_admin bypass or self-approval.
     *
     * @return array{
     *     ok: bool,
     *     error: ?string,
     *     assignee_department: ?Department,
     *     root_department: ?Department,
     *     manager_employee: ?Employee,
     *     manager_user: ?User,
     *     path_ids: array<int, int>
     * }
     */
    public static function resolveV2ManagerRoute(UnifiedDeficiencyTask $request, bool $currentRead = false): array
    {
        return RenewalManagerResolver::resolveV2ManagerRoute($request, $currentRead);
    }

    /**
     * Build a single-query map of valid active Layer 3 departments under active Layer 1
     * administrations managed by $employee: [layer3_dept_id => ['root_id' => int, 'company_ids' => list<int>]].
     * Does NOT check the 9 legacy renewal permissions.
     *
     * @return array<int, array{root_id: int, company_ids: list<int>}>
     */
    public static function v2ManagedDepartmentCompanyMapForManager(Employee $employee): array
    {
        return RenewalManagerResolver::v2ManagedDepartmentCompanyMapForManager($employee);
    }

    /**
     * List outgoing treasury transactions eligible for linking as a previous payment
     * on a renewal request (same company, matching amount if provided, unlinked & unreserved).
     *
     * @return array<int, string>
     */
    public static function linkableTreasuryTransactionOptions(
        User $user,
        UnifiedDeficiencyTask $request,
        ?float $amount = null,
    ): array {
        return RenewalTreasuryAccessService::linkableTreasuryTransactionOptions($user, $request, $amount);
    }

    public static function canApproveTreasury(User $user, UnifiedDeficiencyTask $request): bool
    {
        return RenewalTreasuryAccessService::canApproveTreasury($user, $request);
    }

    /**
     * @return Collection<int, User>
     */
    public static function eligibleTreasuryReviewers(int $companyId, ?int $excludeUserId = null, ?int $branchId = null): Collection
    {
        return RenewalTreasuryAccessService::eligibleTreasuryReviewers($companyId, $excludeUserId, $branchId);
    }

    public static function canReassign(User $user, UnifiedDeficiencyTask $request): bool
    {
        return RenewalActionPolicyService::canReassign($user, $request);
    }

    public static function canViewRequest(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal() || ! RenewalDepartmentScopeService::isUserActive($user)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return $request->isRenewalV2()
            ? self::canViewV2Request($user, $request)
            : self::canViewV1Request($user, $request);
    }

    private static function canViewV1Request(User $user, UnifiedDeficiencyTask $request): bool
    {
        if ($user->employee && (int) $user->employee->id === (int) $request->responsible_employee_id) {
            return true;
        }

        if (RenewalActionPolicyService::canClaim($user, $request)) {
            return true;
        }

        if (self::canApproveTreasury($user, $request)) {
            return true;
        }

        if (($user->isOwner() || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction'))
            && in_array((int) $request->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)) {
            $requestBranchId = filled($request->metadata['branch_id'] ?? null)
                ? (int) $request->metadata['branch_id']
                : null;
            $userBranchId = RenewalDepartmentScopeService::userRestrictedBranchId($user, (int) $request->company_id);

            if ($requestBranchId !== null && $userBranchId !== null && $userBranchId !== $requestBranchId) {
                return false;
            }

            return true;
        }

        return false;
    }

    private static function canViewV2Request(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true)) {
            return true;
        }

        if (self::canApproveManager($user, $request)) {
            return true;
        }

        if ($request->status === UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED
            && (int) $request->resolved_by_user_id === (int) $user->id) {
            $route = self::resolveV2ManagerRoute($request);
            if ($route['ok'] && (int) ($route['manager_user']?->id ?? 0) === (int) $user->id) {
                return true;
            }
        }

        if (self::canApproveTreasury($user, $request)) {
            return true;
        }

        if (app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction')
            && in_array((int) $request->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)) {
            $requestBranchId = filled($request->metadata['branch_id'] ?? null)
                ? (int) $request->metadata['branch_id']
                : null;
            $userBranchId = RenewalDepartmentScopeService::userRestrictedBranchId($user, (int) $request->company_id);

            if ($requestBranchId !== null && $userBranchId !== null && $userBranchId !== $requestBranchId) {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * Unified SQL scope matching canViewRequest() for DocumentRenewals table & counters.
     * Isolates V1 baseline visibility rules from V2 ownership/Layer 3 supervision rules.
     */
    public static function scopeVisibleRequestsQuery(Builder $query, User $user): Builder
    {
        if (! RenewalDepartmentScopeService::isUserActive($user)) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $employee = $user->employee;
        $isEmployeeEligible = $employee instanceof Employee
            && RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($user, $employee);

        $managedCompanyIds = RenewalDepartmentScopeService::v2ResponsibleCompanyIdsForUser($user);
        $v2ManagerDeptMap = $isEmployeeEligible ? self::v2ManagedDepartmentCompanyMapForManager($employee) : [];
        $v1CoveredCompanyIds = $isEmployeeEligible ? RenewalDepartmentScopeService::coveredCompanyIdsForManager($employee) : [];
        $allowedDocTypes = $v1CoveredCompanyIds !== []
            ? RenewalLegacyPermissionService::allowedDocumentTypesForUser($user)
            : [];

        $isOwner = $user->isOwner();
        $hasTreasury = app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction');
        $authorizedCompanyIds = ($isOwner || $hasTreasury) ? CompanyFormService::getAuthorizedCompanyIds($user) : [];
        $v1OwnerCompanyIds = $isOwner ? $authorizedCompanyIds : [];
        $v1TreasuryCompanyIds = (! $isOwner && $hasTreasury) ? $authorizedCompanyIds : [];

        $v2TreasuryCompanyIds = $hasTreasury ? $authorizedCompanyIds : [];
        $nonManagedV2TreasuryCompanyIds = array_values(array_diff($v2TreasuryCompanyIds, $managedCompanyIds));
        $userBranchId = RenewalDepartmentScopeService::userRestrictedBranchId($user);

        return $query->where(function (Builder $q) use (
            $user,
            $employee,
            $managedCompanyIds,
            $v2ManagerDeptMap,
            $v1CoveredCompanyIds,
            $allowedDocTypes,
            $v1OwnerCompanyIds,
            $v1TreasuryCompanyIds,
            $nonManagedV2TreasuryCompanyIds,
            $userBranchId
        ): void {
            $hasV1Condition = $employee !== null
                || ($v1CoveredCompanyIds !== [] && $allowedDocTypes !== [])
                || $v1OwnerCompanyIds !== []
                || $v1TreasuryCompanyIds !== [];

            $hasV2Condition = $managedCompanyIds !== []
                || $nonManagedV2TreasuryCompanyIds !== []
                || $v2ManagerDeptMap !== [];

            if (! $hasV1Condition && ! $hasV2Condition) {
                $q->whereRaw('1 = 0');

                return;
            }

            if ($hasV1Condition) {
                $q->orWhere(function (Builder $v1) use (
                    $user,
                    $employee,
                    $v1CoveredCompanyIds,
                    $allowedDocTypes,
                    $v1OwnerCompanyIds,
                    $v1TreasuryCompanyIds,
                    $userBranchId
                ): void {
                    $v1->where(function (Builder $ver): void {
                        $ver->whereNull('metadata->workflow_version')
                            ->orWhere('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1);
                    })->where(function (Builder $v1Scope) use (
                        $user,
                        $employee,
                        $v1CoveredCompanyIds,
                        $allowedDocTypes,
                        $v1OwnerCompanyIds,
                        $v1TreasuryCompanyIds,
                        $userBranchId
                    ): void {
                        if ($employee) {
                            $v1Scope->orWhere('responsible_employee_id', $employee->id);
                        }

                        if ($v1CoveredCompanyIds !== [] && $allowedDocTypes !== []) {
                            $v1Scope->orWhere(function (Builder $avail) use ($v1CoveredCompanyIds, $allowedDocTypes): void {
                                $avail->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE)
                                    ->whereNull('responsible_employee_id')
                                    ->whereIn('company_id', $v1CoveredCompanyIds)
                                    ->whereIn('metadata->document_type', $allowedDocTypes);
                            });
                        }

                        if ($v1OwnerCompanyIds !== []) {
                            $v1Scope->orWhere(function (Builder $ownerQ) use ($v1OwnerCompanyIds, $userBranchId): void {
                                $ownerQ->whereIn('company_id', $v1OwnerCompanyIds);
                                if ($userBranchId !== null) {
                                    $ownerQ->where(function (Builder $bq) use ($userBranchId): void {
                                        $bq->whereNull('metadata->branch_id')
                                            ->orWhere('metadata->branch_id', $userBranchId);
                                    });
                                }
                            });
                        }

                        if ($v1TreasuryCompanyIds !== []) {
                            $v1Scope->orWhere(function (Builder $treasQ) use ($v1TreasuryCompanyIds, $userBranchId, $user, $employee): void {
                                $treasQ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY)
                                    ->whereIn('company_id', $v1TreasuryCompanyIds)
                                    ->where(function (Builder $nq) use ($user, $employee): void {
                                        if ($employee) {
                                            $nq->whereNull('responsible_employee_id')
                                                ->orWhere('responsible_employee_id', '!=', $employee->id);
                                        }
                                        $nq->where(function (Builder $sq) use ($user): void {
                                            $sq->whereNull('metadata->submitted_by_user_id')
                                                ->orWhere('metadata->submitted_by_user_id', '!=', $user->id);
                                        });
                                    });

                                if ($userBranchId !== null) {
                                    $treasQ->where(function (Builder $bq) use ($userBranchId): void {
                                        $bq->whereNull('metadata->branch_id')
                                            ->orWhere('metadata->branch_id', $userBranchId);
                                    });
                                }
                            });
                        }
                    });
                });
            }

            if ($hasV2Condition) {
                $q->orWhere(function (Builder $v2) use (
                    $user,
                    $employee,
                    $managedCompanyIds,
                    $v2ManagerDeptMap,
                    $nonManagedV2TreasuryCompanyIds,
                    $userBranchId
                ): void {
                    $v2->where('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2)
                        ->where(function (Builder $v2Scope) use (
                            $user,
                            $employee,
                            $managedCompanyIds,
                            $v2ManagerDeptMap,
                            $nonManagedV2TreasuryCompanyIds,
                            $userBranchId
                        ): void {
                            if ($managedCompanyIds !== []) {
                                $v2Scope->orWhereIn('company_id', $managedCompanyIds);
                            }

                            if ($nonManagedV2TreasuryCompanyIds !== []) {
                                $v2Scope->orWhere(function (Builder $treasQ) use ($nonManagedV2TreasuryCompanyIds, $userBranchId): void {
                                    $treasQ->whereIn('company_id', $nonManagedV2TreasuryCompanyIds);
                                    if ($userBranchId !== null) {
                                        $treasQ->where(function (Builder $bq) use ($userBranchId): void {
                                            $bq->whereNull('metadata->branch_id')
                                                ->orWhere('metadata->branch_id', $userBranchId);
                                        });
                                    }
                                });
                            }

                            if ($v2ManagerDeptMap !== [] && $employee instanceof Employee) {
                                $v2Scope->orWhere(function (Builder $mgrQ) use ($user, $employee, $v2ManagerDeptMap): void {
                                    $mgrQ->where(function (Builder $stQ) use ($user): void {
                                        $stQ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER)
                                            ->orWhere(function (Builder $doneQ) use ($user): void {
                                                $doneQ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED)
                                                    ->where('resolved_by_user_id', $user->id);
                                            });
                                    })
                                        ->whereNotNull('responsible_employee_id')
                                        ->where('responsible_employee_id', '!=', $employee->id)
                                        ->where(function (Builder $subQ) use ($user): void {
                                            $subQ->whereNull('metadata->submitted_by_user_id')
                                                ->orWhere('metadata->submitted_by_user_id', '!=', $user->id);
                                        })
                                        ->where(function (Builder $pairQ) use ($v2ManagerDeptMap): void {
                                            foreach ($v2ManagerDeptMap as $deptId => $info) {
                                                $pairQ->orWhere(function (Builder $p) use ($deptId, $info): void {
                                                    $p->whereIn('company_id', $info['company_ids'])
                                                        ->whereHas('responsibleEmployee', fn (Builder $e) => $e->where('department_id', $deptId))
                                                        ->where(function (Builder $ad) use ($deptId): void {
                                                            $ad->whereNull('metadata->assignee_department_id')
                                                                ->orWhere('metadata->assignee_department_id', $deptId);
                                                        })
                                                        ->where(function (Builder $rd) use ($info): void {
                                                            $rd->whereNull('metadata->manager_root_department_id')
                                                                ->orWhere('metadata->manager_root_department_id', $info['root_id']);
                                                        });
                                                });
                                            }
                                        });
                                });
                            }
                        });
                });
            }
        });
    }

    /**
     * Unified SQL scope matching canClaim() for "Available to Claim" in MyTasks and DocumentRenewals.
     */
    public static function scopeAvailableForClaimQuery(Builder $query, User $user): Builder
    {
        if (! RenewalDepartmentScopeService::isUserActive($user)) {
            return $query->whereRaw('1 = 0');
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee || ! RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return $query->whereRaw('1 = 0');
        }

        $v2CompanyIds = RenewalDepartmentScopeService::v2ResponsibleCompanyIdsForUser($user);
        $v1CoveredCompanyIds = RenewalDepartmentScopeService::coveredCompanyIdsForManager($employee);
        $allowedDocTypes = $v1CoveredCompanyIds !== []
            ? RenewalLegacyPermissionService::allowedDocumentTypesForUser($user)
            : [];

        if ($v2CompanyIds === [] && ($v1CoveredCompanyIds === [] || $allowedDocTypes === [])) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE)
            ->whereNull('responsible_employee_id')
            ->where(function (Builder $q) use ($v2CompanyIds, $v1CoveredCompanyIds, $allowedDocTypes): void {
                if ($v2CompanyIds !== []) {
                    $q->orWhere(function (Builder $v2) use ($v2CompanyIds): void {
                        $v2->where('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2)
                            ->whereIn('company_id', $v2CompanyIds);
                    });
                }

                if ($v1CoveredCompanyIds !== [] && $allowedDocTypes !== []) {
                    $q->orWhere(function (Builder $v1) use ($v1CoveredCompanyIds, $allowedDocTypes): void {
                        $v1->where(function (Builder $ver): void {
                            $ver->whereNull('metadata->workflow_version')
                                ->orWhere('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V1);
                        })
                            ->whereIn('company_id', $v1CoveredCompanyIds)
                            ->whereIn('metadata->document_type', $allowedDocTypes);
                    });
                }
            });
    }

    /**
     * Synchronize Layer 1 manager renewal permissions safely (whitelist-only, never syncPermissions()).
     * Also handles manager replacement per Section 6 & 17.5.
     *
     * @param  array<int, string>|null  $selectedPermissions
     * @return array{
     *     transferred: array<int, string>,
     *     granted: array<int, string>,
     *     revoked_from_old: array<int, string>,
     *     kept_for_old_other_admin: bool,
     *     old_role_inherited: array<int, string>,
     *     new_role_inherited: array<int, string>
     * }
     */
    public static function syncLayerOneManagerPermissions(
        Department $department,
        ?int $oldManagerId,
        ?int $newManagerId,
        ?array $selectedPermissions = null,
        ?int $actorUserId = null,
    ): array {
        return RenewalLegacyPermissionService::syncLayerOneManagerPermissions(
            department: $department,
            oldManagerId: $oldManagerId,
            newManagerId: $newManagerId,
            selectedPermissions: $selectedPermissions,
            actorUserId: $actorUserId,
        );
    }
}
