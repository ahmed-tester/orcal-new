<?php

namespace App\Services\Notifications;

use App\Enums\FinancialDisbursementStatus;
use App\Enums\FinancialDisbursementType;
use App\Enums\FinancialReceiptStatus;
use App\Enums\OperationWorkflowStatus;
use App\Models\CashHandover;
use App\Models\FinancialDisbursement;
use App\Models\FinancialDisbursementPayment;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Evaluates targeted recipient eligibility, live event state, and personal document
 * relationships for service and financial operations notifications (N01-N13).
 */
class OperationsNotificationEligibilityService
{
    /**
     * Permissions that grant a targeted personal recipient (executor, collector,
     * claim owner, creator, escalator) read/operational access to service notifications
     * without requiring full update_service_transaction rights.
     */
    public const PERSONAL_SERVICE_ACCESS_PERMISSIONS = [
        'view_any_service_transaction',
        'update_service_transaction',
        'create_service_transaction',
        'view_operational_dashboard',
        'record_service_receipt',
        'confirm_service_receipt',
        'request_cash_handover',
        'confirm_cash_handover',
        'record_service_disbursement',
        'approve_self_paid_disbursement',
        'pay_employee_reimbursement',
        'escalate_service_transaction',
        'resolve_service_escalation',
        'resolve_deficiency_task',
        'reverse_financial_transaction',
        'disburse_payroll_salary',
        'view_any_invoice',
        'view_any_payroll_record',
    ];

    /**
     * Targeted recipient eligibility for service and financial operations (N01-N13).
     * Never broadcasts automatically to managers, owners, or super admins unless
     * they satisfy the event's specific permission or personal relationship criteria.
     *
     * @param  array<string, mixed>  $context
     */
    public static function isEligible(
        User $user,
        Model $record,
        array $context,
        ?int $companyId,
        ?int $branchId,
        ?string &$denialReason = null,
    ): bool {
        $subject = null;
        $subjectType = $context['subject_type'] ?? null;
        $subjectId = $context['subject_id'] ?? null;

        if (is_string($subjectType) && $subjectId !== null && is_subclass_of($subjectType, Model::class)) {
            $subject = $subjectType::query()->find($subjectId);
            if ($subject === null) {
                $denialReason = 'subject_missing';

                return false;
            }
        }

        if (! static::validateEventState($record, $subject, $context, $denialReason)) {
            return false;
        }

        $effectiveCompanyId = $companyId ?? ($context['company_id'] ?? NotificationRecipientService::resolveCompanyId($record));
        $effectiveBranchId = $branchId ?? ($context['branch_id'] ?? NotificationRecipientService::resolveBranchId($record));
        $managesCompany = $effectiveCompanyId !== null
            && NotificationRecipientCandidateResolver::userManagesCompanyInContext($user, (int) $effectiveCompanyId, $context);

        if (! $user->isSuperAdmin() && ! $managesCompany) {
            $authorizedCompanyIds = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user));
            if ($authorizedCompanyIds === []
                || ($effectiveCompanyId !== null && ! in_array((int) $effectiveCompanyId, $authorizedCompanyIds, true))) {
                $denialReason = 'company_out_of_scope';

                return false;
            }

            if ($effectiveBranchId !== null
                && method_exists($user, 'canAccessAllBranches')
                && ! $user->canAccessAllBranches()
                && $user->branch_id
                && (int) $user->branch_id !== (int) $effectiveBranchId) {
                $denialReason = 'branch_out_of_scope';

                return false;
            }
        }

        $targetUserIds = array_values(array_unique(array_filter(array_map(
            'intval',
            (array) ($context['target_user_ids'] ?? []),
        ))));

        $isTargetUser = in_array((int) $user->id, $targetUserIds, true);

        if (($context['event_key'] ?? '') === 'PayrollCollectionBankTransferRejected') {
            if (! $isTargetUser || ! $record instanceof PayrollRecord || ! $record->isCollection()
                || ! $subject instanceof FinancialReceipt || ! $subject->isRejectedPayrollBankTransfer()
                || (int) $subject->created_by !== (int) $user->id || (int) $subject->source_id !== (int) $record->id
                || (int) $subject->company_id !== (int) $record->company_id
                || ! app(CompanyAuthorizationService::class)->can($user, 'record_service_receipt', (int) $record->company_id,
                    fresh: true, branchId: $subject->branch_id, requireBranch: true)) {
                $denialReason = 'collection_receipt_creator_ineligible';

                return false;
            }

            return true;
        }

        if ($isTargetUser) {
            if (! static::validatePersonalRelationship($user, $record, $subject, $context, $denialReason)) {
                return false;
            }

            if ($user->isSuperAdmin()
                || $user->isOwner()
                || $managesCompany
                || $user->hasAnyPermission(self::PERSONAL_SERVICE_ACCESS_PERMISSIONS)) {
                return true;
            }

            $denialReason = 'personal_access_denied';

            return false;
        }

        if (($context['include_higher_management'] ?? false) === true
            && ($user->isSuperAdmin() || $user->isOwner() || $managesCompany)) {
            return true;
        }

        $requiredPermissions = array_values(array_filter((array) ($context['required_permission'] ?? [])));

        if ($requiredPermissions !== []) {
            $auth = app(CompanyAuthorizationService::class);
            $hasRequiredPermission = $user->hasAnyPermission($requiredPermissions)
                || ($managesCompany && collect($requiredPermissions)->contains(
                    fn (string $perm): bool => $auth->isCompanyManagementOperation($perm)
                ));

            if (! $hasRequiredPermission) {
                $denialReason = 'required_permission_denied';

                return false;
            }

            if (in_array('approve_self_paid_disbursement', $requiredPermissions, true)) {
                if ($subject instanceof FinancialDisbursement) {
                    $isClaimRequester = (int) $subject->created_by === (int) $user->id
                        || ($subject->paid_by_employee_id && (int) $subject->paid_by_employee_id === (int) ($user->employee?->id ?? 0));
                    if ($isClaimRequester && ! $user->isSuperAdmin()) {
                        $denialReason = 'cannot_self_approve';

                        return false;
                    }
                } elseif ($record instanceof ServiceTransaction) {
                    $requesterId = (int) ($record->metadata['approval_requested_by'] ?? 0);
                    if ($requesterId > 0 && $requesterId === (int) $user->id && ! $user->isSuperAdmin()) {
                        $denialReason = 'cannot_self_approve';

                        return false;
                    }
                }
            }

            return true;
        }

        $denialReason = 'not_in_event_audience';

        return false;
    }

    /**
     * Ensure action-request notifications are cancelled if their pending state
     * was already resolved before worker delivery.
     *
     * @param  array<string, mixed>  $context
     */
    private static function validateEventState(
        Model $record,
        ?Model $subject,
        array $context,
        ?string &$denialReason = null,
    ): bool {
        $eventKey = (string) ($context['event_key'] ?? '');

        if ($eventKey === 'ServiceTransactionAssigned' && $record instanceof ServiceTransaction) {
            $expectedExecutor = (int) ($context['expected_executor_employee_id'] ?? 0);
            if ($expectedExecutor > 0 && (int) ($record->executed_by ?? 0) !== $expectedExecutor) {
                $denialReason = 'executor_changed';

                return false;
            }
        }

        if ($eventKey === 'ServiceTransactionOverdue' && $record instanceof ServiceTransaction) {
            if ($record->service_status !== 'active'
                || $record->workflow_status === OperationWorkflowStatus::COMPLETED->value
                || $record->getRawOriginal('status') === 'cancelled'
                || ($record->metadata['status'] ?? null) === 'cancelled') {
                $denialReason = 'transaction_no_longer_active';

                return false;
            }

            if (empty($record->due_date)
                || ! Carbon::parse($record->due_date)->startOfDay()->lt(Carbon::today())) {
                $denialReason = 'due_date_no_longer_overdue';

                return false;
            }

            $expectedExecutor = (int) ($context['expected_executor_employee_id'] ?? 0);
            if ($expectedExecutor > 0 && (int) ($record->executed_by ?? 0) !== $expectedExecutor) {
                $denialReason = 'executor_changed';

                return false;
            }
        }

        if (in_array($eventKey, [
            'ServiceFinancialReceiptRecorded',
            'InvoiceFinancialReceiptRecorded',
            'PayrollCollectionReceiptRecorded',
        ], true)) {
            if (! $subject instanceof FinancialReceipt || $subject->status !== FinancialReceiptStatus::PENDING_CONFIRMATION) {
                $denialReason = 'receipt_no_longer_pending';

                return false;
            }
        }

        if ($eventKey === 'ServiceFinancialReceiptConfirmed') {
            if (! $subject instanceof FinancialReceipt
                || $subject->status !== FinancialReceiptStatus::CONFIRMED) {
                $denialReason = 'receipt_no_longer_confirmed';

                return false;
            }
        }

        if ($eventKey === 'PayrollDisbursementRequested' && $record instanceof PayrollRecord) {
            $reqKey = (string) ($context['transfer_request_key'] ?? '');
            if ($reqKey === '' || empty($record->metadata['pending_bank_transfers'][$reqKey])) {
                $denialReason = 'transfer_no_longer_pending';

                return false;
            }
        }

        if ($eventKey === 'ServiceFinancialHandoverRequested') {
            $handover = $record instanceof CashHandover ? $record : ($subject instanceof CashHandover ? $subject : null);
            if (! $handover || ! $handover->isSubmitted()) {
                $denialReason = 'handover_not_submitted';

                return false;
            }
        }

        if ($eventKey === 'ServiceFinancialDisbursementRecorded') {
            if ($subject instanceof FinancialDisbursement) {
                if ($subject->disbursement_type !== FinancialDisbursementType::EMPLOYEE_PERSONAL
                    || $subject->status !== FinancialDisbursementStatus::PENDING_APPROVAL
                    || $subject->isReversed()) {
                    $denialReason = 'claim_no_longer_pending';

                    return false;
                }
            } elseif ($record instanceof ServiceTransaction) {
                if (($record->metadata['self_paid_status'] ?? '') !== 'pending_approval') {
                    $denialReason = 'claim_no_longer_pending';

                    return false;
                }
            }
        }

        if ($eventKey === 'ServiceFinancialClaimApproved') {
            if ($subject instanceof FinancialDisbursement) {
                if (! in_array($subject->status, [
                    FinancialDisbursementStatus::APPROVED,
                    FinancialDisbursementStatus::PARTIALLY_REIMBURSED,
                ], true) || $subject->remainingDue() <= 0.009 || $subject->isReversed()) {
                    $denialReason = 'reimbursement_no_longer_due';

                    return false;
                }
            } elseif ($record instanceof ServiceTransaction) {
                if (($record->metadata['self_paid_status'] ?? '') !== 'approved') {
                    $denialReason = 'reimbursement_no_longer_due';

                    return false;
                }
            }
        }

        if ($eventKey === 'ServiceTransactionEscalated' && $record instanceof ServiceTransaction) {
            $isEscalated = (bool) ($record->metadata['is_escalated'] ?? false)
                || $record->workflow_status === OperationWorkflowStatus::ESCALATED->value;
            if (! $isEscalated) {
                $denialReason = 'escalation_no_longer_open';

                return false;
            }
        }

        if ($eventKey === 'ServiceTransactionDeficiencyTasks' && $record instanceof ServiceTransaction) {
            $expectedExecutor = (int) ($context['expected_executor_employee_id'] ?? 0);
            $currentResponsible = (int) ($record->executed_by ?? $record->employee_id ?? 0);
            if ($expectedExecutor > 0 && $currentResponsible !== $expectedExecutor) {
                $denialReason = 'executor_changed';

                return false;
            }
        }

        return true;
    }

    /**
     * Re-verify personal recipient relationship to the document at delivery time.
     *
     * @param  array<string, mixed>  $context
     */
    private static function validatePersonalRelationship(
        User $user,
        Model $record,
        ?Model $subject,
        array $context,
        ?string &$denialReason = null,
    ): bool {
        $eventKey = (string) ($context['event_key'] ?? '');
        $userEmployeeId = (int) ($user->employee?->id ?? 0);

        if (in_array($eventKey, ['ServiceTransactionAssigned', 'ServiceTransactionOverdue'], true)
            && $record instanceof ServiceTransaction) {
            $expectedExecutor = (int) ($context['expected_executor_employee_id'] ?? $record->executed_by ?? 0);
            if ($expectedExecutor <= 0 || $userEmployeeId !== $expectedExecutor || (int) $record->executed_by !== $expectedExecutor) {
                $denialReason = 'executor_changed';

                return false;
            }
        }

        if ($eventKey === 'ServiceTransactionDeficiencyTasks' && $record instanceof ServiceTransaction) {
            $currentResponsible = (int) ($record->executed_by ?? $record->employee_id ?? 0);
            if ($currentResponsible <= 0 || $userEmployeeId !== $currentResponsible) {
                $denialReason = 'executor_changed';

                return false;
            }
        }

        if (in_array($eventKey, ['ServiceFinancialHandoverConfirmed', 'ServiceFinancialHandoverRejected'], true)) {
            $handover = $subject instanceof CashHandover ? $subject : ($record instanceof CashHandover ? $record : null);
            if ($handover) {
                $allowedEmployeeIds = array_filter([
                    (int) ($handover->collector_employee_id ?? 0),
                    (int) ($handover->delivered_by_employee_id ?? 0),
                ]);
                if ($userEmployeeId <= 0 || ! in_array($userEmployeeId, $allowedEmployeeIds, true)) {
                    $denialReason = 'handover_collector_mismatch';

                    return false;
                }
            }
        }

        if ($eventKey === 'ServiceFinancialReimbursementPaid' && $subject instanceof FinancialDisbursementPayment) {
            $claimOwnerEmployeeId = (int) ($subject->disbursement?->paid_by_employee_id ?? 0);
            if ($claimOwnerEmployeeId <= 0 || $userEmployeeId !== $claimOwnerEmployeeId) {
                $denialReason = 'claim_owner_mismatch';

                return false;
            }
        }

        return true;
    }
}
