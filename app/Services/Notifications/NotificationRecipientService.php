<?php

namespace App\Services\Notifications;

use App\Enums\UserType;
use App\Models\CashHandover;
use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\ForeignEmployee;
use App\Models\Installment;
use App\Models\InstallmentPayment;
use App\Models\Invoice;
use App\Models\Leave;
use App\Models\Mail\MailAccount;
use App\Models\Mail\MailAttachment;
use App\Models\Mail\MailConversation;
use App\Models\Mail\MailMessage;
use App\Models\Mail\MailSyncLog;
use App\Models\Owner;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\PerformanceEscalation;
use App\Models\SaudiEmployee;
use App\Models\ServiceTransaction;
use App\Models\Task;
use App\Models\TaskAssignment;
use App\Models\Ticket;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Models\Violation;
use App\Services\CompanyFormService;
use App\Services\Financial\CashHandoverService;
use App\Services\Mail\MailAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

class NotificationRecipientService
{
    /**
     * Permissions that grant a targeted personal recipient (executor, collector,
     * claim owner, creator, escalator) read/operational access to service notifications
     * without requiring full update_service_transaction rights.
     */
    public const PERSONAL_SERVICE_ACCESS_PERMISSIONS = OperationsNotificationEligibilityService::PERSONAL_SERVICE_ACCESS_PERMISSIONS;

    /**
     * Resolve eligible recipients who are active, authorized to update the record,
     * and scoped within the record's company and branch.
     *
     * @param  Model  $record  The entity related to the notification
     * @param  string|array<int, string>  $requiredPermissions  Explicit update permission(s)
     * @param  int|null  $companyId  Override company ID if different from record
     * @param  int|null  $branchId  Override branch ID if different from record
     * @param  array<int>  $excludeUserIds  User IDs to exclude (e.g. self-actions)
     * @param  array<string, mixed>  $context  Optional event-specific routing context
     * @return Collection<int, User>
     */
    public static function getQualifiedRecipients(
        Model $record,
        string|array $requiredPermissions = [],
        ?int $companyId = null,
        ?int $branchId = null,
        array $excludeUserIds = [],
        array $context = [],
    ): Collection {
        $permissions = (array) $requiredPermissions;
        if (empty($permissions)) {
            $permissions = static::resolveDefaultUpdatePermissions($record);
        }

        $targetCompanyId = $companyId ?? ($context['company_id'] ?? static::resolveCompanyId($record));
        $targetBranchId = $branchId ?? ($context['branch_id'] ?? static::resolveBranchId($record));
        $excludedIds = array_values(array_unique(array_filter(array_map(
            'intval',
            array_merge($excludeUserIds, (array) ($context['exclude_user_ids'] ?? [])),
        ))));
        $excludedMap = array_fill_keys($excludedIds, true);

        ['candidates' => $candidates, 'evalContext' => $evalContext] = NotificationRecipientCandidateResolver::fetchCandidatesAndContext(
            $record,
            $permissions,
            $targetCompanyId,
            $excludedMap,
            $context,
        );

        $qualified = collect();

        foreach ($candidates as $user) {
            if (isset($excludedMap[(int) $user->id])) {
                OperationsNotificationDiagnostics::write('recipient_evaluated', $record::class, $record->getKey(), [
                    'recipient_id' => $user->id,
                    'eligible' => false,
                    'reason' => 'explicitly_excluded',
                ]);

                continue;
            }

            $reason = null;
            $eligible = static::isUserEligibleToReceive($user, $record, $permissions, $targetCompanyId, $targetBranchId, $reason, $evalContext);
            OperationsNotificationDiagnostics::write('recipient_evaluated', $record::class, $record->getKey(), [
                'recipient_id' => $user->id,
                'eligible' => $eligible,
                'reason' => $reason,
            ]);
            if ($eligible) {
                $qualified->push($user);
            }
        }

        return $qualified->unique('id')->values();
    }

    /**
     * Determine if a user satisfies all update permission and scoping criteria for a record.
     *
     * @param  array<int, string>  $permissions
     * @param  array<string, mixed>  $context
     */
    public static function isUserEligibleToReceive(
        User $user,
        Model $record,
        array $permissions,
        ?int $companyId,
        ?int $branchId,
        ?string &$denialReason = null,
        array $context = [],
    ): bool {
        $denialReason = null;

        if ($user->status !== 'active') {
            $denialReason = 'inactive_account';

            return false;
        }

        if (isset($context['_excluded_user_ids_map']) && is_array($context['_excluded_user_ids_map'])) {
            if (isset($context['_excluded_user_ids_map'][(int) $user->id])) {
                $denialReason = 'explicitly_excluded';

                return false;
            }
        } else {
            $excludedIds = array_map('intval', (array) ($context['exclude_user_ids'] ?? []));
            if (in_array((int) $user->id, $excludedIds, true)) {
                $denialReason = 'explicitly_excluded';

                return false;
            }
        }

        $routingMode = $context['routing_mode'] ?? null;

        if ($routingMode === 'task_assignment_targeted') {
            return TargetedNotificationEligibilityService::isEligibleForTaskAssignment($user, $record, $context, $denialReason);
        }

        if ($routingMode === 'financial_approval' && $record instanceof FinancialApprovalRequest) {
            return TargetedNotificationEligibilityService::isEligibleForFinancialApproval($user, $record, $context, $denialReason);
        }

        if ($routingMode === 'document_renewal_targeted' && $record instanceof UnifiedDeficiencyTask) {
            return TargetedNotificationEligibilityService::isEligibleForDocumentRenewal($user, $record, $context, $denialReason);
        }

        if ($routingMode === 'operations_targeted') {
            return OperationsNotificationEligibilityService::isEligible($user, $record, $context, $companyId, $branchId, $denialReason);
        }

        if ($record instanceof CashHandover) {
            if (! $record->isSubmitted()) {
                $denialReason = 'handover_not_submitted';

                return false;
            }

            try {
                CashHandoverService::authorizeHandover($record, 'confirm_cash_handover', $user);

                return true;
            } catch (AuthorizationException) {
                $denialReason = 'handover_confirmation_not_authorized';

                return false;
            }
        }

        if ($record instanceof PerformanceEscalation) {
            return TargetedNotificationEligibilityService::isEligibleForPerformanceEscalation($user, $record, $companyId, $context);
        }

        if ($record instanceof MailMessage) {
            return MailAccessService::canViewMessage($user, $record);
        }

        if ($record instanceof MailConversation) {
            return MailAccessService::canViewConversation($user, $record);
        }

        if ($record instanceof MailAttachment) {
            return MailAccessService::canViewAttachment($user, $record);
        }

        if ($record instanceof MailAccount || $record instanceof MailSyncLog) {
            return MailAccessService::canAdministerAllMail($user);
        }

        // 1. Super Admin: Global update rights across all companies
        if ($user->isSuperAdmin()) {
            return true;
        }

        // 2. Owner / Managed Company Supervisor (O(1) precomputed in batch, live fresh check on deferred delivery)
        if (! $record instanceof Owner && $companyId !== null) {
            if (NotificationRecipientCandidateResolver::userManagesCompanyInContext($user, (int) $companyId, $context)) {
                return true;
            }
        }

        $isOwner = $user->user_type === UserType::OWNER
            || ($user->relationLoaded('owners') ? $user->owners->isNotEmpty() : $user->owners()->exists());

        if ($isOwner) {
            if ($companyId === null) {
                return true;
            }

            $ownedCompanyIds = $user->relationLoaded('owners')
                ? $user->owners->pluck('company_id')->filter()->map(fn ($id) => (int) $id)->unique()->all()
                : array_map('intval', $user->getOwnedCompanyIds());

            $ownsTarget = in_array((int) $companyId, $ownedCompanyIds, true);
            $denialReason = $ownsTarget ? null : 'company_not_owned';

            return $ownsTarget;
        }

        // 3. Standard staff permission & company/branch scope
        $effectivePermissions = ! empty($permissions) ? $permissions : static::resolveDefaultUpdatePermissions($record);
        if ($effectivePermissions === [] || ! NotificationRecipientCandidateResolver::userHasAnyPreloadedPermission($user, $effectivePermissions)) {
            $denialReason = 'update_permission_or_policy_denied';

            return false;
        }

        if (($context['_batch_mode'] ?? false) === true && NotificationRecipientCandidateResolver::supportsFastBatchPolicyCheck($record)) {
            if ($record instanceof Invoice && $record->isRenewalExpense()) {
                $denialReason = 'update_permission_or_policy_denied';

                return false;
            }

            if ($companyId !== null && ! NotificationRecipientCandidateResolver::userHasCompanyAccessInMemory($user, (int) $companyId)) {
                $denialReason = 'company_out_of_scope';

                return false;
            }

            if (! NotificationRecipientCandidateResolver::userHasAnyPreloadedPermission($user, ['view_any_branch'])) {
                $restrictedBranchId = $user->branch_id
                    ?? ($user->employee instanceof Employee && ! $user->employee->trashed() ? $user->employee->branch_id : null);

                if ($restrictedBranchId !== null) {
                    if ($branchId !== null && (int) $restrictedBranchId !== (int) $branchId) {
                        $denialReason = 'branch_out_of_scope';

                        return false;
                    }

                    if ($branchId === null && NotificationRecipientCandidateResolver::recordRequiresBranchProof($record)) {
                        $denialReason = 'branch_out_of_scope';

                        return false;
                    }
                }
            }

            return true;
        }

        if (! Gate::forUser($user)->allows('update', $record)) {
            $denialReason = 'update_permission_or_policy_denied';

            return false;
        }

        if ($companyId !== null) {
            $authorizedCompanyIds = array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user));
            if (! in_array((int) $companyId, $authorizedCompanyIds, true)) {
                $denialReason = 'company_out_of_scope';

                return false;
            }
        }

        if ($branchId !== null
            && method_exists($user, 'canAccessAllBranches')
            && ! $user->canAccessAllBranches()
            && $user->branch_id
            && (int) $user->branch_id !== (int) $branchId) {
            $denialReason = 'branch_out_of_scope';

            return false;
        }

        return true;
    }

    /**
     * Resolve default update permissions by model type.
     *
     * @return list<string>
     */
    public static function resolveDefaultUpdatePermissions(Model $record): array
    {
        return match (true) {
            $record instanceof CashHandover => ['confirm_cash_handover'],
            $record instanceof ForeignEmployee => ['update_foreign_employee'],
            $record instanceof SaudiEmployee => ['update_saudi_employee'],
            $record instanceof Employee => ($record->user?->user_type === UserType::FOREIGN_EMPLOYEE)
                ? ['update_foreign_employee']
                : ['update_saudi_employee'],
            $record instanceof Company => ['update_company'],
            $record instanceof Leave => ['update_leave'],
            $record instanceof Installment => ['update_installment'],
            $record instanceof InstallmentPayment => ['update_installment_payment'],
            $record instanceof Debt => ['update_debt'],
            $record instanceof Violation => ['update_violation'],
            $record instanceof Task => ['update_task'],
            $record instanceof TaskAssignment => ['update_task_assignment'],
            $record instanceof Invoice => ['update_invoice'],
            $record instanceof Ticket => ['update_ticket'],
            $record instanceof ServiceTransaction => ['update_service_transaction'],
            $record instanceof PerformanceEscalation => ['view_any_performance_escalation'],
            $record instanceof MailMessage,
            $record instanceof MailConversation,
            $record instanceof MailAttachment => [MailAccessService::PERM_VIEW_INBOX],
            $record instanceof MailAccount,
            $record instanceof MailSyncLog => [MailAccessService::PERM_MANAGE_ACCOUNTS],
            default => [],
        };
    }

    /**
     * Extract company_id from a record across supported relationship patterns.
     */
    public static function resolveCompanyId(Model $record): ?int
    {
        if ($record instanceof Company) {
            return (int) $record->id;
        }

        if (isset($record->company_id) && $record->company_id !== null) {
            return (int) $record->company_id;
        }

        if (method_exists($record, 'employee') && $record->employee) {
            return $record->employee->company_id ? (int) $record->employee->company_id : null;
        }

        if (method_exists($record, 'company') && $record->company) {
            return $record->company->id ? (int) $record->company->id : null;
        }

        if (method_exists($record, 'installment') && $record->installment?->employee) {
            return $record->installment->employee->company_id ? (int) $record->installment->employee->company_id : null;
        }

        return null;
    }

    /**
     * Extract branch_id from a record across supported relationship patterns.
     */
    public static function resolveBranchId(Model $record): ?int
    {
        if (isset($record->branch_id) && $record->branch_id !== null) {
            return (int) $record->branch_id;
        }

        if (method_exists($record, 'employee') && $record->employee && $record->employee->branch_id) {
            return (int) $record->employee->branch_id;
        }

        if (method_exists($record, 'executor') && $record->executor && $record->executor->branch_id) {
            return (int) $record->executor->branch_id;
        }

        return null;
    }
}
