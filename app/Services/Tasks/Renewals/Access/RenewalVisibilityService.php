<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Enums\GeneralStatus;
use App\Models\Department;
use App\Models\Employee;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Layer3CompanySupervisionService;
use Illuminate\Database\Eloquent\Builder;

class RenewalVisibilityService
{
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

        $context = self::resolveVisibilityContext($user);

        return $query->where(function (Builder $q) use ($user, $context): void {
            $hasV1Condition = $context['employee'] !== null
                || ($context['v1_covered_company_ids'] !== [] && $context['allowed_doc_types'] !== [])
                || $context['v1_owner_company_ids'] !== []
                || $context['v1_treasury_company_ids'] !== [];

            $hasV2Condition = $context['managed_company_ids'] !== []
                || $context['non_managed_v2_treasury_company_ids'] !== []
                || $context['v2_manager_dept_map'] !== [];

            if (! $hasV1Condition && ! $hasV2Condition) {
                $q->whereRaw('1 = 0');

                return;
            }

            if ($hasV1Condition) {
                self::appendV1VisibilityScope($q, $user, $context);
            }

            if ($hasV2Condition) {
                self::appendV2VisibilityScope($q, $user, $context);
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

    private static function canViewV1Request(User $user, UnifiedDeficiencyTask $request): bool
    {
        if ($user->employee && (int) $user->employee->id === (int) $request->responsible_employee_id) {
            return true;
        }

        if (RenewalActionPolicyService::canClaim($user, $request)) {
            return true;
        }

        if (RenewalTreasuryAccessService::canApproveTreasury($user, $request)) {
            return true;
        }

        if (($user->isOwner() || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction'))
            && in_array((int) $request->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)) {
            return self::matchesCompanyBranchRestriction($user, $request);
        }

        return false;
    }

    private static function canViewV2Request(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true)) {
            return true;
        }

        if (RenewalManagerResolver::canApproveManager($user, $request)) {
            return true;
        }

        if ($request->status === UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED
            && (int) $request->resolved_by_user_id === (int) $user->id) {
            $route = RenewalManagerResolver::resolveV2ManagerRoute($request);
            if ($route['ok'] && (int) ($route['manager_user']?->id ?? 0) === (int) $user->id) {
                return true;
            }
        }

        if (RenewalTreasuryAccessService::canApproveTreasury($user, $request)) {
            return true;
        }

        if (app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction')
            && in_array((int) $request->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)) {
            return self::matchesCompanyBranchRestriction($user, $request);
        }

        return false;
    }

    /**
     * Company-scoped branch check used strictly by row-level view checks (passes $companyId).
     */
    private static function matchesCompanyBranchRestriction(User $user, UnifiedDeficiencyTask $request): bool
    {
        $requestBranchId = filled($request->metadata['branch_id'] ?? null)
            ? (int) $request->metadata['branch_id']
            : null;
        $userBranchId = RenewalDepartmentScopeService::userRestrictedBranchId($user, (int) $request->company_id);

        if ($requestBranchId !== null && $userBranchId !== null && $userBranchId !== $requestBranchId) {
            return false;
        }

        return true;
    }

    /**
     * @return array{
     *     employee: ?Employee,
     *     managed_company_ids: list<int>,
     *     v2_manager_dept_map: array<int, array{root_id: int, company_ids: list<int>}>,
     *     v1_covered_company_ids: array<int, int>,
     *     allowed_doc_types: list<string>,
     *     v1_owner_company_ids: array<int, int>,
     *     v1_treasury_company_ids: array<int, int>,
     *     non_managed_v2_treasury_company_ids: list<int>,
     *     user_branch_id: ?int
     * }
     */
    private static function resolveVisibilityContext(User $user): array
    {
        $employee = $user->employee;
        $isEmployeeEligible = $employee instanceof Employee
            && RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($user, $employee);

        $managedCompanyIds = RenewalDepartmentScopeService::v2ResponsibleCompanyIdsForUser($user);
        $v2ManagerDeptMap = $isEmployeeEligible ? RenewalManagerResolver::v2ManagedDepartmentCompanyMapForManager($employee) : [];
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
        // Deliberately global (without $companyId) for list-query parity with baseline.
        $userBranchId = RenewalDepartmentScopeService::userRestrictedBranchId($user);

        return [
            'employee' => $employee,
            'managed_company_ids' => $managedCompanyIds,
            'v2_manager_dept_map' => $v2ManagerDeptMap,
            'v1_covered_company_ids' => $v1CoveredCompanyIds,
            'allowed_doc_types' => $allowedDocTypes,
            'v1_owner_company_ids' => $v1OwnerCompanyIds,
            'v1_treasury_company_ids' => $v1TreasuryCompanyIds,
            'non_managed_v2_treasury_company_ids' => $nonManagedV2TreasuryCompanyIds,
            'user_branch_id' => $userBranchId,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private static function appendV1VisibilityScope(Builder $q, User $user, array $context): void
    {
        $employee = $context['employee'];
        $v1CoveredCompanyIds = $context['v1_covered_company_ids'];
        $allowedDocTypes = $context['allowed_doc_types'];
        $v1OwnerCompanyIds = $context['v1_owner_company_ids'];
        $v1TreasuryCompanyIds = $context['v1_treasury_company_ids'];
        $userBranchId = $context['user_branch_id'];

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
                        self::applyGlobalBranchRestriction($ownerQ, $userBranchId);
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

                        self::applyGlobalBranchRestriction($treasQ, $userBranchId);
                    });
                }
            });
        });
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private static function appendV2VisibilityScope(Builder $q, User $user, array $context): void
    {
        $employee = $context['employee'];
        $managedCompanyIds = $context['managed_company_ids'];
        $v2ManagerDeptMap = $context['v2_manager_dept_map'];
        $nonManagedV2TreasuryCompanyIds = $context['non_managed_v2_treasury_company_ids'];
        $userBranchId = $context['user_branch_id'];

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
                            self::applyGlobalBranchRestriction($treasQ, $userBranchId);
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

    private static function applyGlobalBranchRestriction(Builder $query, ?int $userBranchId): void
    {
        if ($userBranchId === null) {
            return;
        }

        $query->where(function (Builder $bq) use ($userBranchId): void {
            $bq->whereNull('metadata->branch_id')
                ->orWhere('metadata->branch_id', $userBranchId);
        });
    }
}
