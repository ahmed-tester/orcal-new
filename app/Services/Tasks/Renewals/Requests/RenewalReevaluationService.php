<?php

namespace App\Services\Tasks\Renewals\Requests;

use App\Models\Employee;
use App\Models\UnifiedDeficiencyTask;
use App\Services\Tasks\Renewals\Access\RenewalClaimantResolver;
use App\Services\Tasks\Renewals\Access\RenewalDepartmentScopeService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\DocumentRenewalNotificationService;
use Illuminate\Support\Collection;

class RenewalReevaluationService
{
    /**
     * Re-evaluate open available v2 renewal requests in bounded chunks.
     * Pre-classifies requests per company using a single batch resolver and batch
     * notification deduplication check, entering locked transactions only when
     * auto-assignment (sole candidate), metadata changes, source conflicts, or
     * newly eligible notification recipients require action.
     *
     * @param  array<int, int>|null  $companyIds
     * @param  array<int, int>  $excludeRequestIds
     * @param  (\Closure(int, string=): Collection<int, Employee>)|null  $claimantsResolver
     * @return array{checked: int, auto_assigned: int, unassignable: int, available_multiple: int, source_conflicts: int}
     */
    public static function reevaluateAvailableRequests(
        ?array $companyIds = null,
        array $excludeRequestIds = [],
        ?\Closure $claimantsResolver = null,
    ): array {
        $stats = [
            'checked' => 0,
            'auto_assigned' => 0,
            'unassignable' => 0,
            'available_multiple' => 0,
            'source_conflicts' => 0,
        ];

        $query = UnifiedDeficiencyTask::query()
            ->documentRenewals()
            ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE)
            ->whereNull('responsible_employee_id')
            ->where('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2);

        if ($companyIds !== null && $companyIds !== []) {
            $query->whereIn('company_id', array_values(array_unique(array_map('intval', $companyIds))));
        }

        if ($excludeRequestIds !== []) {
            $query->whereNotIn('id', array_values(array_unique(array_map('intval', $excludeRequestIds))));
        }

        $resolver = $claimantsResolver ?? RenewalClaimantResolver::buildEligibleClaimantsResolver();
        $cachedSuperAdmins = null;

        $query->chunkById(100, function (Collection $requests) use (&$stats, $resolver, &$cachedSuperAdmins): void {
            if ($requests->isEmpty()) {
                return;
            }

            self::processReevaluationChunk($requests, $resolver, $cachedSuperAdmins, $stats);
        });

        return $stats;
    }

    /**
     * @param  array<int, int>|null  $companyIds
     * @param  array<int, int>  $excludeRequestIds
     */
    public static function hasOpenAvailableV2Requests(?array $companyIds = null, array $excludeRequestIds = []): bool
    {
        $query = UnifiedDeficiencyTask::query()
            ->documentRenewals()
            ->where('status', UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE)
            ->whereNull('responsible_employee_id')
            ->where('metadata->workflow_version', UnifiedDeficiencyTask::RENEWAL_WORKFLOW_V2);

        if ($companyIds !== null && $companyIds !== []) {
            $query->whereIn('company_id', $companyIds);
        }

        if ($excludeRequestIds !== []) {
            $query->whereNotIn('id', $excludeRequestIds);
        }

        return $query->exists();
    }

    /**
     * @param  Collection<int, UnifiedDeficiencyTask>  $requests
     * @param  \Closure(int, string=): Collection<int, Employee>  $resolver
     * @param  array{checked: int, auto_assigned: int, unassignable: int, available_multiple: int, source_conflicts: int}  $stats
     */
    private static function processReevaluationChunk(
        Collection $requests,
        \Closure $resolver,
        ?Collection &$cachedSuperAdmins,
        array &$stats,
    ): void {
        /** @var array<int, Collection<int, Employee>> $claimantsByCompany */
        $claimantsByCompany = [];
        $needsSuperAdmins = false;

        foreach ($requests as $request) {
            $cid = (int) $request->company_id;
            if (! isset($claimantsByCompany[$cid])) {
                $claimantsByCompany[$cid] = $resolver($cid, '');
            }
            if ($claimantsByCompany[$cid]->isEmpty()) {
                $needsSuperAdmins = true;
            }
        }

        if ($needsSuperAdmins && $cachedSuperAdmins === null) {
            $cachedSuperAdmins = DocumentRenewalNotificationService::activeSuperAdmins();
        }

        [$dedupPairs, $requestExpectedRecipients] = self::collectBatchDedupPairs(
            $requests,
            $claimantsByCompany,
            $cachedSuperAdmins,
        );

        $deliveredMap = DocumentRenewalNotificationService::alreadyDeliveredMany($dedupPairs);

        foreach ($requests as $request) {
            $stats['checked']++;
            $reqId = (int) $request->getKey();
            $cid = (int) $request->company_id;
            $count = $claimantsByCompany[$cid]->count();
            $expectedLookups = $requestExpectedRecipients[$reqId] ?? [];

            if ($count === 0) {
                if (self::isStableRequestUpToDate($request, 0, $expectedLookups, $deliveredMap)) {
                    $stats['unassignable']++;

                    continue;
                }

                $result = DocumentRenewalClaimService::autoAssignSoleCandidate($request, $cachedSuperAdmins, $deliveredMap);
            } elseif ($count > 1) {
                if (self::isStableRequestUpToDate($request, $count, $expectedLookups, $deliveredMap)) {
                    $stats['available_multiple']++;

                    continue;
                }

                $result = DocumentRenewalClaimService::autoAssignSoleCandidate($request, null, $deliveredMap);
            } else {
                // Sole candidate (count === 1): ALWAYS verify live under lock before auto-assigning
                $result = DocumentRenewalClaimService::autoAssignSoleCandidate($request, $cachedSuperAdmins, $deliveredMap);
            }

            match ($result['outcome']) {
                'auto_assigned' => $stats['auto_assigned']++,
                'unassignable' => $stats['unassignable']++,
                'available_multiple' => $stats['available_multiple']++,
                'source_conflict' => $stats['source_conflicts']++,
                default => null,
            };
        }
    }

    /**
     * Collect all (recipient_user_id, dedup_key) pairs for batch notification delivery checks.
     *
     * @param  Collection<int, UnifiedDeficiencyTask>  $requests
     * @param  array<int, Collection<int, Employee>>  $claimantsByCompany
     * @return array{0: array<int, array{user_id: int, dedup_key: string}>, 1: array<int, array<int, string>>}
     */
    private static function collectBatchDedupPairs(
        Collection $requests,
        array $claimantsByCompany,
        ?Collection $cachedSuperAdmins,
    ): array {
        $dedupPairs = [];
        $requestExpectedRecipients = [];

        foreach ($requests as $request) {
            $reqId = (int) $request->getKey();
            $cid = (int) $request->company_id;
            $claimants = $claimantsByCompany[$cid];
            $count = $claimants->count();
            $version = (int) ($request->metadata['submission_version'] ?? 0);

            if ($count === 0) {
                $expectedKeys = [];
                foreach ($cachedSuperAdmins ?? collect() as $admin) {
                    $uid = (int) $admin->getKey();
                    $key = DocumentRenewalNotificationService::requestDedupKey($request, 'unassignable', $version, $uid);
                    $dedupPairs[] = ['user_id' => $uid, 'dedup_key' => $key];
                    $expectedKeys[] = $uid.'|'.$key;
                }
                $requestExpectedRecipients[$reqId] = $expectedKeys;
            } elseif ($count > 1) {
                $expectedKeys = [];
                $seenUserIds = [];
                foreach ($claimants as $emp) {
                    $u = $emp->user;
                    if (! $u || ! RenewalDepartmentScopeService::isUserActive($u)) {
                        continue;
                    }
                    $uid = (int) $u->getKey();
                    if (isset($seenUserIds[$uid])) {
                        continue;
                    }
                    $seenUserIds[$uid] = true;
                    $key = DocumentRenewalNotificationService::requestDedupKey($request, 'available', $version, $uid);
                    $dedupPairs[] = ['user_id' => $uid, 'dedup_key' => $key];
                    $expectedKeys[] = $uid.'|'.$key;
                }
                $requestExpectedRecipients[$reqId] = $expectedKeys;
            }
        }

        return [$dedupPairs, $requestExpectedRecipients];
    }

    /**
     * Check whether a stable 0-claimant or multi-claimant request already has matching metadata
     * and all expected recipient notifications delivered.
     *
     * @param  array<int, string>  $expectedLookups
     * @param  array<string, bool>  $deliveredMap
     */
    private static function isStableRequestUpToDate(
        UnifiedDeficiencyTask $request,
        int $count,
        array $expectedLookups,
        array $deliveredMap,
    ): bool {
        $meta = is_array($request->metadata) ? $request->metadata : [];

        $metaMatches = $count === 0
            ? (! empty($meta['unassignable'])
                && (int) ($meta['eligible_claimants_count'] ?? -1) === 0
                && empty($meta['source_conflict']))
            : (empty($meta['unassignable'])
                && (int) ($meta['eligible_claimants_count'] ?? -1) === $count
                && empty($meta['source_conflict']));

        if (! $metaMatches) {
            return false;
        }

        foreach ($expectedLookups as $lookup) {
            if (! isset($deliveredMap[$lookup])) {
                return false;
            }
        }

        return true;
    }
}
