<?php

namespace App\Notifications;

use App\Models\SupervisionShift;
use App\Models\User;
use App\Notifications\Channels\DeduplicatedDatabaseChannel;
use App\Services\Notifications\OperationsNotificationDiagnostics;
use App\Services\Tasks\Supervision\SupervisionShiftNotificationService;

class SupervisionShiftScheduleNotification extends BaseSystemNotification
{
    public function shouldSend(mixed $notifiable, string $channel): bool
    {
        OperationsNotificationDiagnostics::notification('delivery_started', $this, [
            'recipient_id' => $notifiable instanceof User ? $notifiable->id : null,
            'channel' => $channel,
        ]);

        if (! in_array($channel, ['database', DeduplicatedDatabaseChannel::class], true)
            || ! $notifiable instanceof User
            || $notifiable->status !== 'active'
            || $this->recordType !== SupervisionShift::class) {
            OperationsNotificationDiagnostics::notification('delivery_denied', $this, [
                'reason' => 'invalid_channel_recipient_or_record_type',
            ]);

            return false;
        }

        $expectedUserId = (int) ($this->context['expected_user_id'] ?? 0);
        if ($expectedUserId > 0 && (int) $notifiable->getKey() !== $expectedUserId) {
            OperationsNotificationDiagnostics::notification('delivery_denied', $this, [
                'recipient_id' => $notifiable->id,
                'reason' => 'recipient_mismatch',
            ]);

            return false;
        }

        $dedupKey = (string) ($this->context['dedup_key'] ?? '');
        if ($dedupKey !== '' && SupervisionShiftNotificationService::alreadyDelivered((int) $notifiable->getKey(), $dedupKey)) {
            OperationsNotificationDiagnostics::notification('delivery_denied', $this, [
                'recipient_id' => $notifiable->id,
                'reason' => 'duplicate_notification_prevented',
            ]);

            return false;
        }

        $scheduleEvent = (string) ($this->context['schedule_event'] ?? '');
        if ($scheduleEvent === 'deleted') {
            OperationsNotificationDiagnostics::notification('delivery_allowed', $this, [
                'recipient_id' => $notifiable->id,
            ]);

            return true;
        }

        $record = SupervisionShift::query()->find($this->recordId);
        if (! $record instanceof SupervisionShift || ! $record->isValidRotationSchedule()) {
            OperationsNotificationDiagnostics::notification('delivery_denied', $this, [
                'recipient_id' => $notifiable->id,
                'reason' => 'record_missing_or_invalid',
            ]);

            return false;
        }

        $expectedDigest = (string) ($this->context['expected_recipient_digest'] ?? '');
        $recipientRole = (string) ($this->context['recipient_role'] ?? '');
        $expectedEmployeeId = (int) ($this->context['expected_employee_id'] ?? 0);

        if ($expectedDigest !== '' && $recipientRole !== '' && $expectedEmployeeId > 0) {
            $liveDigest = SupervisionShiftNotificationService::recipientDigest($record, $expectedEmployeeId, $recipientRole);
            if (! hash_equals($liveDigest, $expectedDigest)) {
                OperationsNotificationDiagnostics::notification('delivery_denied', $this, [
                    'recipient_id' => $notifiable->id,
                    'reason' => 'recipient_assignment_changed',
                ]);

                return false;
            }
        } else {
            $expectedVersion = (string) ($this->context['expected_version'] ?? '');
            if ($expectedVersion !== '' && ! hash_equals($record->scheduleVersionToken(), $expectedVersion)) {
                OperationsNotificationDiagnostics::notification('delivery_denied', $this, [
                    'recipient_id' => $notifiable->id,
                    'reason' => 'schedule_version_changed',
                ]);

                return false;
            }
        }

        OperationsNotificationDiagnostics::notification('delivery_allowed', $this, [
            'recipient_id' => $notifiable->id,
        ]);

        return true;
    }
}
