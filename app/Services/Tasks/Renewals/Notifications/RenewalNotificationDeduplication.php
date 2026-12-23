<?php

namespace App\Services\Tasks\Renewals\Notifications;

use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RenewalNotificationDeduplication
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

    public static function requestDedupKey(
        UnifiedDeficiencyTask $request,
        string $event,
        int $version,
        int $recipientUserId,
        ?string $suffix = null,
    ): string {
        if (
            $request->isRenewalV2()
            && (int) ($request->metadata['workflow_migrated_from'] ?? 0) === 1
            && in_array($event, ['available', 'unassignable'], true)
        ) {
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
}
