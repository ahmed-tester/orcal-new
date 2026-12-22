<?php

namespace App\Services\Tasks\Renewals;

use App\Models\Department;
use App\Models\Employee;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\Tasks\Renewals\Access\RenewalActionPolicyService;
use App\Services\Tasks\Renewals\Access\RenewalClaimantResolver;
use App\Services\Tasks\Renewals\Access\RenewalDepartmentScopeService;
use App\Services\Tasks\Renewals\Access\RenewalLegacyPermissionService;
use App\Services\Tasks\Renewals\Access\RenewalManagerResolver;
use App\Services\Tasks\Renewals\Access\RenewalTreasuryAccessService;
use App\Services\Tasks\Renewals\Access\RenewalVisibilityService;
use App\Services\Tasks\Renewals\Approval\RenewalPaymentService;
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
        return RenewalVisibilityService::canAccessPage($user);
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
        return RenewalPaymentService::linkableTreasuryTransactionOptions($user, $request, $amount);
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
        return RenewalVisibilityService::canViewRequest($user, $request);
    }

    /**
     * Unified SQL scope matching canViewRequest() for DocumentRenewals table & counters.
     * Isolates V1 baseline visibility rules from V2 ownership/Layer 3 supervision rules.
     */
    public static function scopeVisibleRequestsQuery(Builder $query, User $user): Builder
    {
        return RenewalVisibilityService::scopeVisibleRequestsQuery($query, $user);
    }

    /**
     * Unified SQL scope matching canClaim() for "Available to Claim" in MyTasks and DocumentRenewals.
     */
    public static function scopeAvailableForClaimQuery(Builder $query, User $user): Builder
    {
        return RenewalVisibilityService::scopeAvailableForClaimQuery($query, $user);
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
