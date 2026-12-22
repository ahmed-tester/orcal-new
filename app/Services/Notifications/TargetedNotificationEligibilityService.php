<?php

namespace App\Services\Notifications;

use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\PerformanceEscalation;
use App\Models\TaskAssignment;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CompanyFormService;
use App\Services\Financial\Approvals\ApprovalWorkflowService;
use App\Services\Payroll\FinancialApprovalNotificationService;
use App\Services\Performance\PerformanceEscalationService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use Illuminate\Database\Eloquent\Model as EloquentModel;

/**
 * Evaluates domain-specific targeted notification audiences:
 * document renewals, task assignments, performance escalations, and financial approvals.
 */
class TargetedNotificationEligibilityService
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function isEligibleForDocumentRenewal(
        User $user,
        UnifiedDeficiencyTask $record,
        array $context,
        ?string &$denialReason,
    ): bool {
        if (! $record->isDocumentRenewal()) {
            $denialReason = 'not_document_renewal';

            return false;
        }

        $dedupKey = (string) ($context['dedup_key'] ?? '');
        if ($dedupKey !== '' && DocumentRenewalNotificationService::alreadyDelivered((int) $user->id, $dedupKey)) {
            $denialReason = 'duplicate_notification_prevented';

            return false;
        }

        $event = (string) ($context['renewal_event'] ?? '');
        $expectedVersion = isset($context['submission_version']) ? (int) $context['submission_version'] : null;
        $currentVersion = (int) ($record->metadata['submission_version'] ?? 0);

        if (in_array($event, ['available', 'unassignable'], true)
            && isset($context['workflow_version'])
            && (int) $context['workflow_version'] !== $record->renewalWorkflowVersion()) {
            $denialReason = 'renewal_workflow_changed';

            return false;
        }

        if ($event === 'available') {
            if (! DocumentRenewalAccessService::canClaim($user, $record)) {
                $denialReason = 'renewal_claim_not_eligible';

                return false;
            }

            return true;
        }

        if ($event === 'unassignable') {
            if (
                $record->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE
                || $record->responsible_employee_id !== null
                || empty($record->metadata['unassignable'])
                || ! $user->isSuperAdmin()
            ) {
                $denialReason = 'renewal_unassignable_resolved_or_unauthorized';

                return false;
            }

            return true;
        }

        if (in_array($event, ['auto_assigned', 'claimed', 'reassigned'], true)) {
            $expectedEmployeeId = (int) ($context['expected_employee_id'] ?? 0);
            if ($expectedEmployeeId > 0 && (int) $record->responsible_employee_id !== $expectedEmployeeId) {
                $denialReason = 'renewal_assignee_changed';

                return false;
            }

            if (in_array($record->status, [
                UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
                UnifiedDeficiencyTask::RENEWAL_STATUS_CANCELLED,
            ], true)) {
                $denialReason = 'renewal_already_closed';

                return false;
            }

            $record->loadMissing('responsibleEmployee');
            if ((int) ($record->responsibleEmployee?->user_id ?? 0) !== (int) $user->id) {
                $denialReason = 'renewal_assignee_changed';

                return false;
            }

            if ($record->isRenewalV2() && ! DocumentRenewalAccessService::isActiveOwnerOrLayer3Supervisor($user, (int) $record->company_id, fresh: true)) {
                $denialReason = 'renewal_scope_revoked';

                return false;
            }

            return true;
        }

        if ($event === 'pending_treasury') {
            if ($expectedVersion !== null && $expectedVersion > 0 && $currentVersion !== $expectedVersion) {
                $denialReason = 'renewal_version_changed';

                return false;
            }

            if (! DocumentRenewalAccessService::canApproveTreasury($user, $record)) {
                $denialReason = 'renewal_treasury_not_eligible';

                return false;
            }

            return true;
        }

        if ($event === 'pending_manager') {
            if ($expectedVersion !== null && $expectedVersion > 0 && $currentVersion !== $expectedVersion) {
                $denialReason = 'renewal_version_changed';

                return false;
            }

            if ($record->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER) {
                $denialReason = 'renewal_stage_changed';

                return false;
            }

            if (! DocumentRenewalAccessService::canApproveManager($user, $record)) {
                $denialReason = 'renewal_manager_not_eligible';

                return false;
            }

            return true;
        }

        if ($event === 'manager_blocked') {
            if ($expectedVersion !== null && $expectedVersion > 0 && $currentVersion !== $expectedVersion) {
                $denialReason = 'renewal_version_changed';

                return false;
            }

            if (
                $record->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER
                || empty($record->metadata['manager_blocker_reason'])
                || ! $user->isSuperAdmin()
            ) {
                $denialReason = 'renewal_manager_blocker_resolved_or_unauthorized';

                return false;
            }

            return true;
        }

        if (in_array($event, ['returned', 'approved', 'treasury_reviewed'], true)) {
            if (! DocumentRenewalAccessService::isUserActive($user)) {
                $denialReason = 'recipient_inactive';

                return false;
            }

            if ($expectedVersion !== null && $expectedVersion > 0 && $currentVersion !== $expectedVersion) {
                $denialReason = 'renewal_version_changed';

                return false;
            }

            $expectedStatus = match ($event) {
                'returned' => UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
                'treasury_reviewed' => UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER,
                default => UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
            };

            if ($record->status !== $expectedStatus) {
                $denialReason = 'renewal_stage_changed';

                return false;
            }

            $expectedEmployeeId = (int) ($context['expected_employee_id'] ?? 0);
            if ($expectedEmployeeId > 0 && (int) $record->responsible_employee_id !== $expectedEmployeeId) {
                $denialReason = 'renewal_assignee_changed';

                return false;
            }

            $record->loadMissing('responsibleEmployee');
            if ((int) ($record->responsibleEmployee?->user_id ?? 0) !== (int) $user->id) {
                $denialReason = 'renewal_assignee_changed';

                return false;
            }

            if ($record->isRenewalV2() && ! DocumentRenewalAccessService::isActiveOwnerOrLayer3Supervisor($user, (int) $record->company_id, fresh: true)) {
                $denialReason = 'renewal_scope_revoked';

                return false;
            }

            return true;
        }

        $denialReason = 'unknown_renewal_event';

        return false;
    }

    /**
     * Assignment alerts are personal to the assignee, company owners and super admins.
     * Recheck the expected assignee when the queued notification is delivered.
     *
     * @param  array<string, mixed>  $context
     */
    public static function isEligibleForTaskAssignment(
        User $user,
        EloquentModel $record,
        array $context,
        ?string &$denialReason,
    ): bool {
        if (! $record instanceof TaskAssignment
            || (int) ($context['expected_employee_id'] ?? 0) !== (int) $record->employee_id) {
            $denialReason = 'assignment_changed';

            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $employee = $record->employee;
        if ($employee && (int) $employee->user_id === (int) $user->id) {
            return true;
        }

        if ($employee?->company_id && $user->isOwner()
            && in_array((int) $employee->company_id, array_map('intval', $user->getOwnedCompanyIds()), true)) {
            return true;
        }

        $denialReason = 'not_in_assignment_audience';

        return false;
    }

    /**
     * Escalation alerts go to super admins, owners/supervisors of the case company,
     * and other qualified users holding the escalation view permission.
     *
     * @param  array<string, mixed>  $context
     */
    public static function isEligibleForPerformanceEscalation(
        User $user,
        PerformanceEscalation $record,
        ?int $companyId,
        array $context = [],
    ): bool {
        if ($user->isSuperAdmin()) {
            return true;
        }

        $companyId ??= (int) $record->company_id;

        if (NotificationRecipientCandidateResolver::userManagesCompanyInContext($user, $companyId, $context)) {
            return true;
        }

        if (! $user->checkPermissionTo('view_any_performance_escalation')
            || ! PerformanceEscalationService::canViewEscalations($user)) {
            return false;
        }

        return in_array(
            $companyId,
            array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user)),
            true,
        );
    }

    /**
     * Evaluate recipient eligibility and deduplication for financial approval workflow notifications.
     *
     * @param  array<string, mixed>  $context
     */
    public static function isEligibleForFinancialApproval(
        User $user,
        FinancialApprovalRequest $request,
        array $context,
        ?string &$denialReason = null,
    ): bool {
        $dedupKey = (string) ($context['dedup_key'] ?? '');
        if ($dedupKey !== '' && FinancialApprovalNotificationService::alreadyDelivered((int) $user->id, $dedupKey)) {
            $denialReason = 'duplicate_notification_prevented';

            return false;
        }

        $expectedVersion = (int) ($context['approval_version'] ?? 0);
        if ($expectedVersion > 0 && (int) $request->version !== $expectedVersion) {
            $denialReason = 'approval_version_changed';

            return false;
        }

        $stage = (string) ($context['approval_stage'] ?? '');

        $isInstallmentSuperAdmin = $request->source_type === FinancialApprovalRequest::SOURCE_INSTALLMENT
            && $user->isSuperAdmin();

        if (in_array($stage, ['treasury', 'treasury_reviewer', 'violation_reviewer'], true)) {
            if ($request->status !== FinancialApprovalStatus::PENDING_TREASURY) {
                $denialReason = 'approval_stage_changed';

                return false;
            }

            if ($isInstallmentSuperAdmin) {
                return true;
            }

            if (! ApprovalWorkflowService::canReviewFirstStage($user, $request)) {
                $denialReason = 'treasury_reviewer_ineligible';

                return false;
            }

            return true;
        }

        if ($stage === 'manager') {
            if ($request->status !== FinancialApprovalStatus::PENDING_MANAGER) {
                $denialReason = 'approval_stage_changed';

                return false;
            }

            if ($isInstallmentSuperAdmin) {
                return true;
            }

            if (! ApprovalWorkflowService::canApproveManager($user, $request)) {
                $denialReason = 'manager_ineligible_or_route_changed';

                return false;
            }

            return true;
        }

        if ($stage === 'executed') {
            if ($request->status !== FinancialApprovalStatus::EXECUTED) {
                $denialReason = 'approval_not_executed';

                return false;
            }

            $isTarget = $isInstallmentSuperAdmin
                || (int) $request->submitted_by === (int) $user->id
                || (int) $request->treasury_reviewer_id === (int) $user->id;

            if (! $isTarget || ! ApprovalWorkflowService::canViewRequest($user, $request)) {
                $denialReason = 'not_in_event_audience';

                return false;
            }

            return true;
        }

        if (in_array($stage, ['rejected', 'returned'], true)) {
            $expectedStatus = $stage === 'rejected'
                ? FinancialApprovalStatus::REJECTED
                : FinancialApprovalStatus::RETURNED;

            if ($request->status !== $expectedStatus) {
                $denialReason = 'approval_stage_changed';

                return false;
            }

            if (! ApprovalWorkflowService::canViewRequest($user, $request)) {
                $denialReason = 'not_in_event_audience';

                return false;
            }

            return true;
        }

        $denialReason = 'unknown_approval_stage';

        return false;
    }
}
