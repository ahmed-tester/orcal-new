<?php

namespace App\Services\Tasks\Renewals;

use App\Enums\GeneralStatus;
use App\Filament\Pages\DocumentRenewals;
use App\Filament\Pages\MyTasks;
use App\Models\Employee;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Notifications\BaseSystemNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

class DocumentRenewalNotificationService
{
    public static function dedupKey(
        int $requestId,
        string $event,
        int $version,
        int $recipientUserId,
        ?string $suffix = null,
    ): string {
        $base = sprintf(
            'doc_renewal:%d:event:%s:v%d:user:%d',
            $requestId,
            $event,
            $version,
            $recipientUserId,
        );

        return $suffix !== null && $suffix !== '' ? $base.':'.$suffix : $base;
    }

    public static function requestDedupKey(UnifiedDeficiencyTask $request, string $event, int $version, int $recipientUserId, ?string $suffix = null): string
    {
        if ($request->isRenewalV2() && (int) ($request->metadata['workflow_migrated_from'] ?? 0) === 1
            && in_array($event, ['available', 'unassignable'], true)) {
            $suffix = 'migrated-v2';
        }

        return self::dedupKey((int) $request->id, $event, $version, $recipientUserId, $suffix);
    }

    public static function alreadyDelivered(int $recipientUserId, string $dedupKey): bool
    {
        if (! Schema::hasTable('notifications')) {
            return false;
        }

        return DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $recipientUserId)
            ->where('dedup_key_hash', hash('sha256', $dedupKey))
            ->exists();
    }

    /**
     * Batch-check notification delivery deduplication for many (user_id, dedup_key) pairs
     * using chunked queries to respect SQL parameter limits.
     *
     * @param  list<array{user_id: int, dedup_key: string}>  $pairs
     * @return array<string, true> Keyed by "{$userId}|{$dedupKey}"
     */
    public static function alreadyDeliveredMany(array $pairs): array
    {
        if ($pairs === [] || ! Schema::hasTable('notifications')) {
            return [];
        }

        $keysByUserAndHash = [];
        $userIds = [];
        $hashes = [];

        foreach ($pairs as $pair) {
            $uid = (int) $pair['user_id'];
            $key = (string) $pair['dedup_key'];
            if ($uid <= 0 || $key === '') {
                continue;
            }
            $hash = hash('sha256', $key);
            $userIds[$uid] = $uid;
            $hashes[$hash] = $hash;
            $keysByUserAndHash[$uid.'|'.$hash] = $uid.'|'.$key;
        }

        if ($hashes === []) {
            return [];
        }

        $delivered = [];
        $userIdList = array_values($userIds);

        foreach (array_chunk(array_values($hashes), 200) as $hashChunk) {
            $rows = DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->whereIn('notifiable_id', $userIdList)
                ->whereIn('dedup_key_hash', $hashChunk)
                ->get(['notifiable_id', 'dedup_key_hash']);

            foreach ($rows as $row) {
                $lookup = ((int) $row->notifiable_id).'|'.((string) $row->dedup_key_hash);
                if (isset($keysByUserAndHash[$lookup])) {
                    $delivered[$keysByUserAndHash[$lookup]] = true;
                }
            }
        }

        return $delivered;
    }

    /**
     * Fetch active super admin users once per batch.
     *
     * @return Collection<int, User>
     */
    public static function activeSuperAdmins(): Collection
    {
        return User::query()
            ->where('status', GeneralStatus::ACTIVE->value)
            ->where(function ($query): void {
                $query->where('user_type', 'super_admin')
                    ->orWhereHas('roles', fn ($r) => $r->whereIn('name', ['Super Admin', 'super_admin', 'مدير النظام']));
            })
            ->get()
            ->filter(fn (User $u): bool => $u->isSuperAdmin() && DocumentRenewalAccessService::isUserActive($u))
            ->unique('id')
            ->values();
    }

    /**
     * Notify currently eligible candidates about an available renewal request.
     * Re-checks live availability and deduplicates per request/stage/recipient.
     *
     * @param  Collection<int, Employee>|null  $precomputedCandidates
     * @param  array<string, true>|null  $precheckedDelivered
     */
    public static function notifyAvailable(
        UnifiedDeficiencyTask $request,
        ?Collection $precomputedCandidates = null,
        ?array $precheckedDelivered = null,
    ): void {
        $fresh = $request->fresh();
        if (! $fresh || $fresh->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE || $fresh->responsible_employee_id !== null) {
            return;
        }

        $documentType = (string) ($fresh->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($documentType)) {
            return;
        }

        $eligible = $precomputedCandidates
            ?? ($fresh->isRenewalV2()
                ? DocumentRenewalAccessService::eligibleClaimantsForCompany((int) $fresh->company_id)
                : DocumentRenewalAccessService::eligibleManagersFor((int) $fresh->company_id, $documentType));

        $recipients = $eligible
            ->map(fn (Employee $emp) => $emp->user)
            ->filter(fn ($user) => $user instanceof User && DocumentRenewalAccessService::isUserActive($user))
            ->unique('id')
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $actionUrl = self::safeMyTasksOrRenewalsUrl(preferMyTasks: $fresh->isRenewalV2());
        $version = (int) ($fresh->metadata['submission_version'] ?? 0);

        self::sendToRecipients(
            recipients: $recipients,
            request: $fresh,
            eventKey: 'document_renewal_available',
            renewalEvent: 'available',
            version: $version,
            title: __('document_renewals.notifications.available_title'),
            body: __('document_renewals.notifications.available_body', [
                'type' => RenewalDocumentRegistry::label($documentType),
                'target' => (string) ($fresh->metadata['source_label'] ?? ''),
                'expiry' => (string) ($fresh->metadata['cycle_expiry_date'] ?? ''),
            ]),
            icon: 'heroicon-o-document-check',
            color: 'warning',
            actionUrl: $actionUrl,
            precheckedDelivered: $precheckedDelivered,
        );
    }

    public static function notifyAutoAssigned(UnifiedDeficiencyTask $request): void
    {
        $fresh = $request->fresh(['responsibleEmployee.user']);
        if (! $fresh || $fresh->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED) {
            return;
        }

        $recipient = $fresh->responsibleEmployee?->user;
        if (! $recipient instanceof User || ! DocumentRenewalAccessService::isUserActive($recipient)) {
            return;
        }

        $documentType = (string) ($fresh->metadata['document_type'] ?? '');
        $typeLabel = RenewalDocumentRegistry::isValidType($documentType)
            ? RenewalDocumentRegistry::label($documentType)
            : $documentType;

        self::sendToRecipients(
            recipients: Collection::make([$recipient]),
            request: $fresh,
            eventKey: 'document_renewal_auto_assigned',
            renewalEvent: 'auto_assigned',
            version: (int) ($fresh->metadata['submission_version'] ?? 0),
            title: __('document_renewals.notifications.auto_assigned_title'),
            body: __('document_renewals.notifications.auto_assigned_body', [
                'type' => $typeLabel,
                'target' => (string) ($fresh->metadata['source_label'] ?? ''),
                'due_date' => $fresh->due_date?->toDateString() ?? '—',
            ]),
            icon: 'heroicon-o-clipboard-document-check',
            color: 'info',
            actionUrl: self::safeMyTasksOrRenewalsUrl(preferMyTasks: true),
            extraContext: [
                'expected_employee_id' => (int) $fresh->responsible_employee_id,
            ],
            dedupSuffix: 'emp:'.((int) $fresh->responsible_employee_id),
        );
    }

    public static function notifyClaimed(UnifiedDeficiencyTask $request): void
    {
        $fresh = $request->fresh(['responsibleEmployee.user']);
        if (! $fresh || $fresh->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED) {
            return;
        }

        $recipient = $fresh->responsibleEmployee?->user;
        if (! $recipient instanceof User || ! DocumentRenewalAccessService::isUserActive($recipient)) {
            return;
        }

        self::sendToRecipients(
            recipients: Collection::make([$recipient]),
            request: $fresh,
            eventKey: 'document_renewal_claimed',
            renewalEvent: 'claimed',
            version: (int) ($fresh->metadata['submission_version'] ?? 0),
            title: __('document_renewals.notifications.claimed_title'),
            body: __('document_renewals.notifications.claimed_body', [
                'title' => (string) $fresh->title,
                'due_date' => $fresh->due_date?->toDateString() ?? '—',
            ]),
            icon: 'heroicon-o-clipboard-document-check',
            color: 'success',
            actionUrl: self::safeMyTasksOrRenewalsUrl(preferMyTasks: true),
            extraContext: [
                'expected_employee_id' => (int) $fresh->responsible_employee_id,
            ],
            dedupSuffix: 'emp:'.((int) $fresh->responsible_employee_id),
        );
    }

    public static function notifyReassigned(
        UnifiedDeficiencyTask $request,
        Employee $targetEmployee,
        string $reason,
        int $reassignmentIndex,
    ): void {
        $fresh = $request->fresh(['responsibleEmployee.user']);
        if (! $fresh || (int) $fresh->responsible_employee_id !== (int) $targetEmployee->id) {
            return;
        }

        $recipient = $targetEmployee->user;
        if (! $recipient instanceof User || ! DocumentRenewalAccessService::isUserActive($recipient)) {
            return;
        }

        self::sendToRecipients(
            recipients: Collection::make([$recipient]),
            request: $fresh,
            eventKey: 'document_renewal_reassigned',
            renewalEvent: 'reassigned',
            version: (int) ($fresh->metadata['submission_version'] ?? 0),
            title: __('document_renewals.notifications.reassigned_title'),
            body: __('document_renewals.notifications.reassigned_body', [
                'title' => (string) $fresh->title,
                'reason' => $reason,
            ]),
            icon: 'heroicon-o-arrows-right-left',
            color: 'warning',
            actionUrl: self::safeMyTasksOrRenewalsUrl(preferMyTasks: true),
            extraContext: [
                'expected_employee_id' => (int) $targetEmployee->id,
            ],
            dedupSuffix: 'r'.$reassignmentIndex.':emp:'.((int) $targetEmployee->id),
        );
    }

    /**
     * @param  Collection<int, User>|null  $cachedSuperAdmins
     * @param  array<string, true>|null  $precheckedDelivered
     */
    public static function notifyUnassignable(
        UnifiedDeficiencyTask $request,
        ?Collection $cachedSuperAdmins = null,
        ?array $precheckedDelivered = null,
    ): void {
        $fresh = $request->fresh(['company']);
        if (
            ! $fresh
            || $fresh->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE
            || $fresh->responsible_employee_id !== null
            || empty($fresh->metadata['unassignable'])
        ) {
            return;
        }

        $superAdmins = $cachedSuperAdmins ?? self::activeSuperAdmins();

        if ($superAdmins->isEmpty()) {
            return;
        }

        $documentType = (string) ($fresh->metadata['document_type'] ?? '');
        $typeLabel = RenewalDocumentRegistry::isValidType($documentType)
            ? RenewalDocumentRegistry::label($documentType)
            : $documentType;

        self::sendToRecipients(
            recipients: $superAdmins,
            request: $fresh,
            eventKey: 'document_renewal_unassignable',
            renewalEvent: 'unassignable',
            version: (int) ($fresh->metadata['submission_version'] ?? 0),
            title: __('document_renewals.notifications.unassignable_title'),
            body: __('document_renewals.notifications.unassignable_body', [
                'type' => $typeLabel,
                'company' => (string) ($fresh->company?->trade_name ?? ('#'.$fresh->company_id)),
                'target' => (string) ($fresh->metadata['source_label'] ?? ''),
            ]),
            icon: 'heroicon-o-exclamation-triangle',
            color: 'danger',
            actionUrl: self::safeRenewalsUrl(),
            precheckedDelivered: $precheckedDelivered,
        );
    }

    public static function notifyPendingTreasury(UnifiedDeficiencyTask $request, User $submitter): void
    {
        $fresh = $request->fresh();
        if (! $fresh || $fresh->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY) {
            return;
        }

        $branchId = filled($fresh->metadata['branch_id'] ?? null) ? (int) $fresh->metadata['branch_id'] : null;

        $recipients = DocumentRenewalAccessService::eligibleTreasuryReviewers(
            companyId: (int) $fresh->company_id,
            excludeUserId: (int) $submitter->id,
            branchId: $branchId,
        );

        if ($recipients->isEmpty()) {
            return;
        }

        $version = (int) ($fresh->metadata['submission_version'] ?? 0);

        self::sendToRecipients(
            recipients: $recipients,
            request: $fresh,
            eventKey: 'document_renewal_pending_treasury',
            renewalEvent: 'pending_treasury',
            version: $version,
            title: __('document_renewals.notifications.pending_treasury_title'),
            body: __('document_renewals.notifications.pending_treasury_body', [
                'title' => (string) $fresh->title,
                'employee' => (string) $submitter->name,
            ]),
            icon: 'heroicon-o-banknotes',
            color: 'info',
            actionUrl: self::safeRenewalsUrl(),
            extraContext: [
                'exclude_user_ids' => [(int) $submitter->id],
            ],
        );
    }

    public static function notifyPendingManager(UnifiedDeficiencyTask $request, User $managerUser): void
    {
        $fresh = $request->fresh(['company']);
        if (
            ! $fresh
            || ! $fresh->isRenewalV2()
            || $fresh->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER
        ) {
            return;
        }

        if (! DocumentRenewalAccessService::canApproveManager($managerUser, $fresh)) {
            return;
        }

        $version = (int) ($fresh->metadata['submission_version'] ?? 0);

        self::sendToRecipients(
            recipients: Collection::make([$managerUser]),
            request: $fresh,
            eventKey: 'document_renewal_pending_manager',
            renewalEvent: 'pending_manager',
            version: $version,
            title: __('document_renewals.notifications.pending_manager_title'),
            body: __('document_renewals.notifications.pending_manager_body', [
                'title' => (string) $fresh->title,
                'company' => (string) ($fresh->company?->trade_name ?? ('#'.$fresh->company_id)),
            ]),
            icon: 'heroicon-o-shield-check',
            color: 'info',
            actionUrl: self::safeRenewalsUrl(),
            dedupSuffix: 'mgr:'.((int) $managerUser->id),
        );
    }

    public static function notifyManagerRouteBlocked(UnifiedDeficiencyTask $request, string $reason): void
    {
        $fresh = $request->fresh(['company']);
        if (
            ! $fresh
            || ! $fresh->isRenewalV2()
            || $fresh->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER
            || empty($fresh->metadata['manager_blocker_reason'])
        ) {
            return;
        }

        $superAdmins = self::activeSuperAdmins();
        if ($superAdmins->isEmpty()) {
            return;
        }

        $version = (int) ($fresh->metadata['submission_version'] ?? 0);

        self::sendToRecipients(
            recipients: $superAdmins,
            request: $fresh,
            eventKey: 'document_renewal_manager_blocked',
            renewalEvent: 'manager_blocked',
            version: $version,
            title: __('document_renewals.notifications.manager_blocked_title'),
            body: __('document_renewals.notifications.manager_blocked_body', [
                'title' => (string) $fresh->title,
                'company' => (string) ($fresh->company?->trade_name ?? ('#'.$fresh->company_id)),
                'reason' => __('document_renewals.manager_blockers.'.$reason),
            ]),
            icon: 'heroicon-o-exclamation-triangle',
            color: 'danger',
            actionUrl: self::safeRenewalsUrl(),
            dedupSuffix: $reason,
        );
    }

    public static function notifyAssigneeTreasuryReviewed(UnifiedDeficiencyTask $request): void
    {
        $fresh = $request->fresh(['responsibleEmployee.user']);
        $recipient = $fresh?->responsibleEmployee?->user;
        if (
            ! $fresh
            || $fresh->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER
            || ! $recipient instanceof User
            || ! DocumentRenewalAccessService::isUserActive($recipient)
        ) {
            return;
        }

        $version = (int) ($fresh->metadata['submission_version'] ?? 0);

        self::sendToRecipients(
            recipients: Collection::make([$recipient]),
            request: $fresh,
            eventKey: 'document_renewal_treasury_reviewed',
            renewalEvent: 'treasury_reviewed',
            version: $version,
            title: __('document_renewals.notifications.treasury_reviewed_title'),
            body: __('document_renewals.notifications.treasury_reviewed_body', [
                'title' => (string) $fresh->title,
            ]),
            icon: 'heroicon-o-check-circle',
            color: 'info',
            actionUrl: self::safeMyTasksOrRenewalsUrl(preferMyTasks: $fresh->isRenewalV2()),
            extraContext: [
                'expected_employee_id' => (int) $fresh->responsible_employee_id,
            ],
        );
    }

    public static function notifyAssigneeResult(
        UnifiedDeficiencyTask $request,
        string $eventKey,
        string $title,
        string $message,
        string $icon,
        string $color,
    ): void {
        $fresh = $request->fresh(['responsibleEmployee.user']);
        $recipient = $fresh?->responsibleEmployee?->user;
        if (! $fresh || ! $recipient instanceof User || ! DocumentRenewalAccessService::isUserActive($recipient)) {
            return;
        }

        $renewalEvent = $eventKey === 'document_renewal_returned' ? 'returned' : 'approved';
        $version = (int) ($fresh->metadata['submission_version'] ?? 0);

        self::sendToRecipients(
            recipients: Collection::make([$recipient]),
            request: $fresh,
            eventKey: $eventKey,
            renewalEvent: $renewalEvent,
            version: $version,
            title: $title,
            body: $message,
            icon: $icon,
            color: $color,
            actionUrl: self::safeMyTasksOrRenewalsUrl(preferMyTasks: $fresh->isRenewalV2()),
            extraContext: [
                'expected_employee_id' => (int) $fresh->responsible_employee_id,
            ],
        );
    }

    /**
     * @param  Collection<int, User>  $recipients
     * @param  array<string, mixed>  $extraContext
     * @param  array<string, true>|null  $precheckedDelivered
     */
    private static function sendToRecipients(
        Collection $recipients,
        UnifiedDeficiencyTask $request,
        string $eventKey,
        string $renewalEvent,
        int $version,
        string $title,
        string $body,
        string $icon,
        string $color,
        ?string $actionUrl,
        array $extraContext = [],
        ?string $dedupSuffix = null,
        ?array $precheckedDelivered = null,
    ): void {
        $uniqueRecipients = $recipients
            ->filter(fn ($u): bool => $u instanceof User && DocumentRenewalAccessService::isUserActive($u))
            ->unique('id')
            ->values();

        foreach ($uniqueRecipients as $recipient) {
            $recipientId = (int) $recipient->getKey();
            $dedupKey = self::requestDedupKey(
                request: $request,
                event: $renewalEvent,
                version: $version,
                recipientUserId: $recipientId,
                suffix: $dedupSuffix,
            );

            $lookupKey = $recipientId.'|'.$dedupKey;
            if ($precheckedDelivered !== null && isset($precheckedDelivered[$lookupKey])) {
                continue;
            }

            if ($precheckedDelivered === null && self::alreadyDelivered($recipientId, $dedupKey)) {
                continue;
            }

            $notification = new BaseSystemNotification(
                eventKey: $eventKey,
                customTitle: $title,
                customMessage: $body,
                icon: $icon,
                color: $color,
                actionUrl: $actionUrl,
                recordType: UnifiedDeficiencyTask::class,
                recordId: $request->getKey(),
                context: array_merge([
                    'routing_mode' => 'document_renewal_targeted',
                    'renewal_event' => $renewalEvent,
                    'submission_version' => $version,
                    'dedup_key' => $dedupKey,
                    'workflow_version' => $request->renewalWorkflowVersion(),
                ], $extraContext),
            );

            Notification::send($recipient, $notification);
        }
    }

    private static function safeRenewalsUrl(): ?string
    {
        try {
            return DocumentRenewals::getUrl();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function safeMyTasksOrRenewalsUrl(bool $preferMyTasks): ?string
    {
        if ($preferMyTasks) {
            try {
                return MyTasks::getUrl();
            } catch (\Throwable) {
                return self::safeRenewalsUrl();
            }
        }

        return self::safeRenewalsUrl();
    }
}
