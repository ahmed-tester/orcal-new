<?php

namespace App\Services\Tasks\Renewals\Access;

use App\Models\Employee;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyFormService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;

class RenewalActionPolicyService
{
    public static function canClaim(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal()) {
            return false;
        }

        if (! RenewalDepartmentScopeService::isUserActive($user)) {
            return false;
        }

        if ($request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE || $request->responsible_employee_id !== null) {
            return false;
        }

        $documentType = (string) ($request->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($documentType)) {
            return false;
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee || ! RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return false;
        }

        if ($request->isRenewalV2()) {
            return RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true);
        }

        if (! RenewalLegacyPermissionService::userHasExplicitRenewalPermission($user, RenewalDocumentRegistry::permissionFor($documentType))) {
            return false;
        }

        return in_array((int) $request->company_id, RenewalDepartmentScopeService::coveredCompanyIdsForManager($employee), true);
    }

    public static function canEditRenewalWork(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal()) {
            return false;
        }

        if (! RenewalDepartmentScopeService::isUserActive($user)) {
            return false;
        }

        if (! in_array($request->status, [
            UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
        ], true)) {
            return false;
        }

        $employee = $user->employee;
        if (! $employee instanceof Employee || (int) $employee->id !== (int) $request->responsible_employee_id) {
            return false;
        }

        if (! RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return false;
        }

        $documentType = (string) ($request->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($documentType)) {
            return false;
        }

        if ($request->isRenewalV2()) {
            return RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true);
        }

        if (! RenewalLegacyPermissionService::userHasExplicitRenewalPermission($user, RenewalDocumentRegistry::permissionFor($documentType))) {
            return false;
        }

        return in_array((int) $request->company_id, RenewalDepartmentScopeService::coveredCompanyIdsForManager($employee), true);
    }

    public static function canReassign(User $user, UnifiedDeficiencyTask $request): bool
    {
        if (! $request->isDocumentRenewal() || ! RenewalDepartmentScopeService::isUserActive($user)) {
            return false;
        }

        // Reassignment is strictly after claim and before completion/cancellation.
        if ($request->responsible_employee_id === null || in_array($request->status, [
            UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
            UnifiedDeficiencyTask::RENEWAL_STATUS_CANCELLED,
        ], true)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if ($request->isRenewalV2()) {
            return RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true);
        }

        return $user->isOwner()
            && in_array((int) $request->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true);
    }

    /**
     * Explain why a viewer cannot claim an available v2 renewal request (e.g. active owner without employee record).
     */
    public static function claimIneligibilityReason(User $user, UnifiedDeficiencyTask $request): ?string
    {
        if (! $request->isDocumentRenewal()
            || ! $request->isRenewalV2()
            || $request->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE
            || $request->responsible_employee_id !== null) {
            return null;
        }

        if (self::canClaim($user, $request)) {
            return null;
        }

        if (! RenewalDepartmentScopeService::isUserActive($user)) {
            return 'inactive_account';
        }

        if (! RenewalDepartmentScopeService::isActiveOwnerOrLayer3Supervisor($user, (int) $request->company_id, fresh: true)) {
            return 'not_company_owner_or_supervisor';
        }

        $employee = $user->employee()->withTrashed()->first();
        if (! $employee instanceof Employee) {
            return 'missing_employee_profile';
        }

        if ($employee->trashed() || ! Layer3CompanySupervisionService::isActiveStatus($employee->status)) {
            return 'employee_inactive_or_trashed';
        }

        if (! RenewalDepartmentScopeService::isEmployeeEligibleForRenewalTask($user, $employee)) {
            return 'employee_temporary_or_non_saudi';
        }

        return 'not_eligible_to_claim';
    }
}
