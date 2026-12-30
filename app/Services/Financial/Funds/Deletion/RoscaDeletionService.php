<?php

namespace App\Services\Financial\Funds\Deletion;

use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\UnifiedAuditLog;
use App\Models\User;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Transactional coordinator for Super Admin permanent deletion across ROSCA funds,
 * fund payments, members, and individual/bulk payments with immutable audit logging.
 */
class RoscaDeletionService
{
    public static function canForceDelete(?User $user = null): bool
    {
        $resolved = $user ?? auth()->user();
        if (! $resolved) {
            return false;
        }

        if (auth()->check() && (int) auth()->id() !== (int) $resolved->getKey()) {
            return false;
        }

        $freshUser = User::query()->find($resolved->getKey());

        return $freshUser !== null
            && $freshUser->status === 'active'
            && $freshUser->isSuperAdmin()
            && Gate::forUser($freshUser)->allows('deletePermanently', RoscaFund::class);
    }

    /**
     * @param  array<int|string>  $fundIds
     * @return array<string, mixed>
     */
    public static function previewFunds(array $fundIds, ?User $actor = null): array
    {
        $resolvedActor = self::assertActiveSuperAdmin($actor, RoscaFund::class);

        return RoscaDeletionPreviewBuilder::forFunds($fundIds, actorId: (int) $resolvedActor->getKey());
    }

    /**
     * @return array<string, mixed>
     */
    public static function previewFundPayments(int $fundId, bool $resetPayouts = false, ?User $actor = null): array
    {
        $resolvedActor = self::assertActiveSuperAdmin($actor, RoscaFundPayment::class);

        return RoscaDeletionPreviewBuilder::forFundPayments($fundId, $resetPayouts, actorId: (int) $resolvedActor->getKey());
    }

    /**
     * @param  array<int|string>  $memberIds
     * @return array<string, mixed>
     */
    public static function previewMembers(array $memberIds, ?User $actor = null): array
    {
        $resolvedActor = self::assertActiveSuperAdmin($actor, RoscaFundMember::class);

        return RoscaDeletionPreviewBuilder::forMembers($memberIds, actorId: (int) $resolvedActor->getKey());
    }

    /**
     * @param  array<int|string>  $paymentIds
     * @return array<string, mixed>
     */
    public static function previewPayments(array $paymentIds, ?User $actor = null): array
    {
        $resolvedActor = self::assertActiveSuperAdmin($actor, RoscaFundPayment::class);

        return RoscaDeletionPreviewBuilder::forPayments($paymentIds, actorId: (int) $resolvedActor->getKey());
    }

    /**
     * @param  array<int|string>  $fundIds
     * @return array<string, mixed>
     */
    public static function deleteFunds(
        array $fundIds,
        string $reason,
        string $expectedFingerprint,
        bool $confirmed = false,
        ?User $actor = null,
    ): array {
        return self::executeScope(
            scope: RoscaDeletionPreviewBuilder::SCOPE_FUNDS,
            modelClass: RoscaFund::class,
            targetIds: $fundIds,
            resetPayouts: false,
            reason: $reason,
            expectedFingerprint: $expectedFingerprint,
            confirmed: $confirmed,
            actor: $actor,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function deleteFundPayments(
        int $fundId,
        bool $resetPayouts,
        string $reason,
        string $expectedFingerprint,
        bool $confirmed = false,
        ?User $actor = null,
    ): array {
        return self::executeScope(
            scope: RoscaDeletionPreviewBuilder::SCOPE_FUND_PAYMENTS,
            modelClass: RoscaFundPayment::class,
            targetIds: [$fundId],
            resetPayouts: $resetPayouts,
            reason: $reason,
            expectedFingerprint: $expectedFingerprint,
            confirmed: $confirmed,
            actor: $actor,
        );
    }

    /**
     * @param  array<int|string>  $memberIds
     * @return array<string, mixed>
     */
    public static function deleteMembers(
        array $memberIds,
        string $reason,
        string $expectedFingerprint,
        bool $confirmed = false,
        ?User $actor = null,
    ): array {
        return self::executeScope(
            scope: RoscaDeletionPreviewBuilder::SCOPE_MEMBERS,
            modelClass: RoscaFundMember::class,
            targetIds: $memberIds,
            resetPayouts: false,
            reason: $reason,
            expectedFingerprint: $expectedFingerprint,
            confirmed: $confirmed,
            actor: $actor,
        );
    }

    /**
     * @param  array<int|string>  $paymentIds
     * @return array<string, mixed>
     */
    public static function deletePayments(
        array $paymentIds,
        string $reason,
        string $expectedFingerprint,
        bool $confirmed = false,
        ?User $actor = null,
    ): array {
        return self::executeScope(
            scope: RoscaDeletionPreviewBuilder::SCOPE_PAYMENTS,
            modelClass: RoscaFundPayment::class,
            targetIds: $paymentIds,
            resetPayouts: false,
            reason: $reason,
            expectedFingerprint: $expectedFingerprint,
            confirmed: $confirmed,
            actor: $actor,
        );
    }

    /**
     * @param  array<int|string>  $targetIds
     * @return array<string, mixed>
     */
    private static function executeScope(
        string $scope,
        string $modelClass,
        array $targetIds,
        bool $resetPayouts,
        string $reason,
        string $expectedFingerprint,
        bool $confirmed,
        ?User $actor,
    ): array {
        $resolvedActor = self::assertActiveSuperAdmin($actor, $modelClass);
        $cleanReason = self::validateExecutionInputs($scope, $resetPayouts, $reason, $expectedFingerprint, $confirmed);
        $normalizedIds = RoscaDeletionPreviewBuilder::normalizeIds($targetIds);

        if ($normalizedIds === []) {
            throw ValidationException::withMessages(['targets' => __('funds.force_deletion.validation.no_targets')]);
        }

        // Resolve candidate fund IDs BEFORE opening DB::transaction() so the first query inside
        // the transaction acquires lockForUpdate() on rosca_funds without a stale snapshot.
        $candidateFundIds = self::discoverCandidateFundIds($scope, $normalizedIds);
        if ($candidateFundIds === []) {
            throw ValidationException::withMessages(['targets' => __('funds.force_deletion.validation.no_targets')]);
        }

        $operationId = 'rosca-del:'.Str::uuid()->toString();

        return DB::transaction(function () use (
            $scope,
            $modelClass,
            $normalizedIds,
            $candidateFundIds,
            $resetPayouts,
            $cleanReason,
            $expectedFingerprint,
            $resolvedActor,
            $operationId,
        ): array {
            [$lockedFunds, $lockedMembers, $lockedPayments] = self::acquireOrderedLocks($candidateFundIds);
            self::assertTargetsWithinLockedFunds($scope, $normalizedIds, $lockedFunds, $lockedMembers, $lockedPayments);
            $freshActor = self::assertActiveSuperAdmin($resolvedActor, $modelClass, forUpdate: true);

            $preview = self::rebuildLockedPreview($scope, $normalizedIds, $resetPayouts, (int) $freshActor->getKey());
            self::assertLockedPreviewValid($preview, $candidateFundIds, $resetPayouts, $expectedFingerprint);

            $resolved = $preview['resolved_ids'];
            self::writeAuditLogs(
                $operationId,
                $scope,
                $cleanReason,
                $resetPayouts,
                $preview,
                $lockedFunds,
                $lockedMembers,
                $lockedPayments,
                $freshActor,
            );

            self::performBottomUpDeletion($resolved, $lockedFunds, $lockedMembers, $resetPayouts);
            self::syncAndVerifyRemainingFunds(
                $scope,
                $operationId,
                $cleanReason,
                $resetPayouts,
                $preview,
                $lockedFunds,
                $lockedMembers,
                $lockedPayments,
                $freshActor,
            );

            return [
                'operation_id' => $operationId,
                'scope' => $scope,
                'counts' => $preview['counts'],
                'financial' => $preview['financial'],
            ];
        });
    }

    private static function assertActiveSuperAdmin(?User $actor, string $modelClass, bool $forUpdate = false): User
    {
        $sessionUser = auth()->user();
        if (! $sessionUser) {
            throw new AuthorizationException(__('funds.force_deletion.validation.super_admin_only'));
        }

        if ($actor !== null && (int) $actor->getKey() !== (int) $sessionUser->getKey()) {
            throw new AuthorizationException(__('funds.force_deletion.validation.super_admin_only'));
        }

        $userQuery = User::query()->whereKey($sessionUser->getKey());
        if ($forUpdate) {
            $userQuery->lockForUpdate();
        }
        $freshUser = $userQuery->first();

        if ($freshUser === null
            || $freshUser->status !== 'active'
            || ! $freshUser->isSuperAdmin()
            || ! Gate::forUser($freshUser)->allows('deletePermanently', $modelClass)) {
            throw new AuthorizationException(__('funds.force_deletion.validation.super_admin_only'));
        }

        return $freshUser;
    }

    private static function validateExecutionInputs(
        string $scope,
        bool $resetPayouts,
        string $reason,
        string $expectedFingerprint,
        bool $confirmed,
    ): string {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'deletion_reason' => __('funds.force_deletion.validation.reason_required'),
            ]);
        }

        if (! $confirmed) {
            throw ValidationException::withMessages([
                'confirm_permanent_deletion' => __('funds.force_deletion.validation.confirmation_required'),
            ]);
        }

        if (trim($expectedFingerprint) === '') {
            throw ValidationException::withMessages([
                'fingerprint' => __('funds.rosca_funds.validation.preview_fingerprint_required'),
            ]);
        }

        if ($resetPayouts && $scope !== RoscaDeletionPreviewBuilder::SCOPE_FUND_PAYMENTS) {
            throw ValidationException::withMessages([
                'reset_payouts' => __('funds.force_deletion.validation.reset_payouts_scope_invalid'),
            ]);
        }

        return $cleanReason;
    }

    /**
     * @param  array<int, int>  $normalizedIds
     * @return array<int, int>
     */
    private static function discoverCandidateFundIds(string $scope, array $normalizedIds): array
    {
        $ids = match ($scope) {
            RoscaDeletionPreviewBuilder::SCOPE_FUNDS,
            RoscaDeletionPreviewBuilder::SCOPE_FUND_PAYMENTS => RoscaFund::query()
                ->whereIn('id', $normalizedIds)
                ->pluck('id')
                ->all(),
            RoscaDeletionPreviewBuilder::SCOPE_MEMBERS => RoscaFundMember::query()
                ->whereIn('id', $normalizedIds)
                ->pluck('rosca_fund_id')
                ->all(),
            RoscaDeletionPreviewBuilder::SCOPE_PAYMENTS => self::discoverFundIdsForPayments($normalizedIds),
            default => [],
        };

        return RoscaDeletionPreviewBuilder::normalizeIds($ids);
    }

    /**
     * @param  array<int, int>  $paymentIds
     * @return array<int, int>
     */
    private static function discoverFundIdsForPayments(array $paymentIds): array
    {
        $rows = RoscaFundPayment::query()
            ->whereIn('id', $paymentIds)
            ->get(['rosca_fund_id', 'rosca_fund_member_id']);

        $memberIds = $rows->pluck('rosca_fund_member_id')->filter()->unique()->all();
        $memberFunds = $memberIds === []
            ? []
            : RoscaFundMember::query()->whereIn('id', $memberIds)->pluck('rosca_fund_id')->all();

        return array_merge($rows->pluck('rosca_fund_id')->all(), $memberFunds);
    }

    /**
     * @param  array<int, int>  $fundIds
     * @return array{0: Collection<int, RoscaFund>, 1: Collection<int, RoscaFundMember>, 2: Collection<int, RoscaFundPayment>}
     */
    private static function acquireOrderedLocks(array $fundIds): array
    {
        $lockedFunds = RoscaFund::query()->whereIn('id', $fundIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $lockedMembers = RoscaFundMember::query()->whereIn('rosca_fund_id', $fundIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $lockedPayments = RoscaFundPayment::query()->whereIn('rosca_fund_id', $fundIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [$lockedFunds, $lockedMembers, $lockedPayments];
    }

    /**
     * Reject immediately without expanding locks if any requested target disappeared
     * or moved to a fund outside the locked candidate fund set.
     *
     * @param  array<int, int>  $normalizedIds
     * @param  Collection<int, RoscaFund>  $lockedFunds
     * @param  Collection<int, RoscaFundMember>  $lockedMembers
     * @param  Collection<int, RoscaFundPayment>  $lockedPayments
     */
    private static function assertTargetsWithinLockedFunds(
        string $scope,
        array $normalizedIds,
        Collection $lockedFunds,
        Collection $lockedMembers,
        Collection $lockedPayments,
    ): void {
        $lockedKeys = match ($scope) {
            RoscaDeletionPreviewBuilder::SCOPE_FUNDS,
            RoscaDeletionPreviewBuilder::SCOPE_FUND_PAYMENTS => $lockedFunds->keys()->all(),
            RoscaDeletionPreviewBuilder::SCOPE_MEMBERS => $lockedMembers->keys()->all(),
            RoscaDeletionPreviewBuilder::SCOPE_PAYMENTS => $lockedPayments->keys()->all(),
            default => [],
        };

        if (array_diff($normalizedIds, $lockedKeys) !== []) {
            throw ValidationException::withMessages([
                'fingerprint' => __('funds.rosca_funds.validation.preview_stale'),
            ]);
        }
    }

    /**
     * @param  array<int, int>  $normalizedIds
     * @return array<string, mixed>
     */
    private static function rebuildLockedPreview(string $scope, array $normalizedIds, bool $resetPayouts, int $actorId): array
    {
        return match ($scope) {
            RoscaDeletionPreviewBuilder::SCOPE_FUNDS => RoscaDeletionPreviewBuilder::forFunds($normalizedIds, forUpdate: true, actorId: $actorId),
            RoscaDeletionPreviewBuilder::SCOPE_FUND_PAYMENTS => RoscaDeletionPreviewBuilder::forFundPayments($normalizedIds[0], $resetPayouts, forUpdate: true, actorId: $actorId),
            RoscaDeletionPreviewBuilder::SCOPE_MEMBERS => RoscaDeletionPreviewBuilder::forMembers($normalizedIds, forUpdate: true, actorId: $actorId),
            RoscaDeletionPreviewBuilder::SCOPE_PAYMENTS => RoscaDeletionPreviewBuilder::forPayments($normalizedIds, forUpdate: true, actorId: $actorId),
            default => throw new RuntimeException('Unsupported ROSCA deletion scope.'),
        };
    }

    /**
     * @param  array<string, mixed>  $preview
     * @param  array<int, int>  $lockedFundIds
     */
    private static function assertLockedPreviewValid(
        array $preview,
        array $lockedFundIds,
        bool $resetPayouts,
        string $expectedFingerprint,
    ): void {
        if ($preview['resolved_ids']['fund_ids'] !== $lockedFundIds) {
            throw ValidationException::withMessages([
                'fingerprint' => __('funds.rosca_funds.validation.preview_stale'),
            ]);
        }

        if ($preview['blockers'] !== []) {
            throw ValidationException::withMessages([
                'delete' => $preview['blockers'][0],
            ]);
        }

        if (! $preview['can_execute']) {
            throw ValidationException::withMessages([
                'delete' => __('funds.force_deletion.validation.no_targets'),
            ]);
        }

        if ($resetPayouts && (int) $preview['counts']['payout_members_count'] === 0) {
            throw ValidationException::withMessages([
                'reset_payouts' => __('funds.force_deletion.validation.reset_payouts_no_payouts'),
            ]);
        }

        if (! hash_equals(trim($expectedFingerprint), (string) $preview['fingerprint'])) {
            throw ValidationException::withMessages([
                'fingerprint' => __('funds.rosca_funds.validation.preview_stale'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $preview
     * @param  Collection<int, RoscaFund>  $lockedFunds
     * @param  Collection<int, RoscaFundMember>  $lockedMembers
     * @param  Collection<int, RoscaFundPayment>  $lockedPayments
     */
    private static function writeAuditLogs(
        string $operationId,
        string $scope,
        string $reason,
        bool $resetPayouts,
        array $preview,
        Collection $lockedFunds,
        Collection $lockedMembers,
        Collection $lockedPayments,
        User $actor,
    ): void {
        $actionType = match ($scope) {
            RoscaDeletionPreviewBuilder::SCOPE_FUNDS => 'rosca_force_delete_fund',
            RoscaDeletionPreviewBuilder::SCOPE_FUND_PAYMENTS => 'rosca_force_delete_fund_payments',
            RoscaDeletionPreviewBuilder::SCOPE_MEMBERS => 'rosca_force_delete_member',
            RoscaDeletionPreviewBuilder::SCOPE_PAYMENTS => 'rosca_force_delete_payment',
            default => 'rosca_force_delete',
        };

        $deleteMemberSet = array_fill_keys($preview['resolved_ids']['delete_member_ids'], true);
        $deletePaymentSet = array_fill_keys($preview['resolved_ids']['delete_payment_ids'], true);
        $resetPayoutSet = array_fill_keys($preview['resolved_ids']['reset_payout_member_ids'], true);

        foreach ($preview['financial']['impacts_by_fund'] as $impact) {
            $fundId = (int) $impact['fund_id'];
            $fund = $lockedFunds->get($fundId);
            if (! $fund) {
                continue;
            }

            $fundDeletedMembers = $lockedMembers
                ->filter(fn (RoscaFundMember $m) => (int) $m->rosca_fund_id === $fundId && isset($deleteMemberSet[$m->id]))
                ->values();

            $fundDeletedPayments = $lockedPayments
                ->filter(fn (RoscaFundPayment $p) => (int) $p->rosca_fund_id === $fundId && isset($deletePaymentSet[$p->id]))
                ->values();

            $fundAffectedPayouts = $lockedMembers
                ->filter(fn (RoscaFundMember $m) => (int) $m->rosca_fund_id === $fundId
                    && (isset($deleteMemberSet[$m->id]) || isset($resetPayoutSet[$m->id]))
                    && ((bool) $m->has_received_payout || $m->payout_amount !== null))
                ->map(fn (RoscaFundMember $m) => [
                    'member_id' => (int) $m->id,
                    'full_name' => $m->full_name,
                    'action' => isset($deleteMemberSet[$m->id]) ? 'deleted' : 'reset',
                    'has_received_payout' => (bool) $m->has_received_payout,
                    'payout_date' => $m->payout_date?->toDateString(),
                    'payout_amount' => $m->payout_amount === null ? null : (float) $m->payout_amount,
                ])
                ->values()
                ->all();

            $auditLog = UnifiedAuditLog::create([
                'company_id' => (int) ($fund->company_id ?? 0),
                'auditable_type' => RoscaFund::class,
                'auditable_id' => $fundId,
                'user_id' => $actor->id,
                'action_type' => $actionType,
                'old_status' => $fund->status,
                'new_status' => $impact['after']['status'] === 'deleted' ? 'deleted' : $fund->status,
                'payload' => [
                    'operation_id' => $operationId,
                    'scope' => $scope,
                    'reason' => $reason,
                    'reset_payouts' => $resetPayouts,
                    'fingerprint' => $preview['fingerprint'],
                    'fund' => [
                        'id' => $fundId,
                        'fund_number' => $fund->fund_number,
                        'fund_name' => $fund->fund_name,
                    ],
                    'counts' => [
                        'deleted_members' => $fundDeletedMembers->count(),
                        'deleted_payments' => $fundDeletedPayments->count(),
                        'affected_payouts' => count($fundAffectedPayouts),
                    ],
                    'impact' => [
                        'before' => $impact['before'],
                        'after' => $impact['after'],
                    ],
                    'deleted_members' => $fundDeletedMembers->map(fn (RoscaFundMember $m) => [
                        'id' => (int) $m->id,
                        'full_name' => $m->full_name,
                        'paid_amount' => (float) $m->paid_amount,
                    ])->all(),
                    'deleted_payments' => $fundDeletedPayments->map(fn (RoscaFundPayment $p) => [
                        'id' => (int) $p->id,
                        'member_id' => (int) $p->rosca_fund_member_id,
                        'installment_order' => (int) $p->installment_order,
                        'period_month' => $p->period_month?->toDateString(),
                        'paid_amount' => (float) $p->paid_amount,
                    ])->all(),
                    'affected_payouts' => $fundAffectedPayouts,
                ],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            if (! $auditLog->exists || ! $auditLog->getKey()) {
                throw new RuntimeException('Failed to persist ROSCA deletion audit log.');
            }
        }
    }

    /**
     * @param  array<string, array<int, int>>  $resolved
     * @param  Collection<int, RoscaFund>  $lockedFunds
     * @param  Collection<int, RoscaFundMember>  $lockedMembers
     */
    private static function performBottomUpDeletion(
        array $resolved,
        Collection $lockedFunds,
        Collection $lockedMembers,
        bool $resetPayouts,
    ): void {
        RoscaFundService::runInternalWrite(function () use ($resolved, $lockedFunds, $lockedMembers, $resetPayouts): void {
            $paymentIds = $resolved['delete_payment_ids'];
            if ($paymentIds !== []) {
                $deletedPayments = RoscaFundPayment::query()->whereIn('id', $paymentIds)->delete();
                if ($deletedPayments !== count($paymentIds)) {
                    throw new RuntimeException('Deleted ROSCA payment count mismatch.');
                }
            }

            $memberIds = $resolved['delete_member_ids'];
            if ($memberIds !== []) {
                $deletedMembers = RoscaFundMember::query()->whereIn('id', $memberIds)->delete();
                if ($deletedMembers !== count($memberIds)) {
                    throw new RuntimeException('Deleted ROSCA member count mismatch.');
                }
            }

            $fundIds = $resolved['delete_fund_ids'];
            if ($fundIds !== []) {
                $deletedFunds = RoscaFund::query()->whereIn('id', $fundIds)->delete();
                if ($deletedFunds !== count($fundIds)) {
                    throw new RuntimeException('Deleted ROSCA fund count mismatch.');
                }
            }

            if ($resetPayouts && $resolved['reset_payout_member_ids'] !== []) {
                foreach ($resolved['reset_payout_member_ids'] as $memberId) {
                    $member = $lockedMembers->get($memberId);
                    if (! $member) {
                        continue;
                    }
                    $member->has_received_payout = false;
                    $member->payout_date = null;
                    $member->payout_amount = null;
                    $meta = is_array($member->metadata) ? $member->metadata : [];
                    if (is_array($meta['hijri_dates'] ?? null)) {
                        unset($meta['hijri_dates']['payout_date']);
                        $member->metadata = $meta;
                    }
                    $member->saveQuietly();
                }
            }

            // Ensure locked funds reference stays valid for caller; no-op read.
            $lockedFunds->count();
        });
    }

    /**
     * @param  array<string, mixed>  $preview
     * @param  Collection<int, RoscaFund>  $lockedFunds
     * @param  Collection<int, RoscaFundMember>  $lockedMembers
     * @param  Collection<int, RoscaFundPayment>  $lockedPayments
     */
    private static function syncAndVerifyRemainingFunds(
        string $scope,
        string $operationId,
        string $reason,
        bool $resetPayouts,
        array $preview,
        Collection $lockedFunds,
        Collection $lockedMembers,
        Collection $lockedPayments,
        User $actor,
    ): void {
        $deleteFundSet = array_fill_keys($preview['resolved_ids']['delete_fund_ids'], true);
        $deleteMemberSet = array_fill_keys($preview['resolved_ids']['delete_member_ids'], true);
        $deletePaymentSet = array_fill_keys($preview['resolved_ids']['delete_payment_ids'], true);

        $affectedMemberIds = array_values(array_diff(
            $preview['resolved_ids']['affected_member_ids'],
            $preview['resolved_ids']['delete_member_ids'],
        ));

        foreach ($affectedMemberIds as $memberId) {
            $member = $lockedMembers->get($memberId);
            if ($member && ! isset($deleteFundSet[$member->rosca_fund_id])) {
                RoscaFundService::reaggregateMemberPaid($member, forUpdate: true);
            }
        }

        foreach ($preview['financial']['impacts_by_fund'] as $impact) {
            $fundId = (int) $impact['fund_id'];
            if (isset($deleteFundSet[$fundId])) {
                continue;
            }

            $fund = $lockedFunds->get($fundId);
            if (! $fund) {
                continue;
            }

            if ($scope === RoscaDeletionPreviewBuilder::SCOPE_MEMBERS) {
                RoscaFundService::syncVariableFundPool($fund);
            }

            $snapshot = RoscaFundCalculator::fundSnapshot($fundId, forUpdate: true);
            $expectedAfter = $impact['after'];

            if ($snapshot['total_collected_cents'] !== $expectedAfter['collected_cents']
                || $snapshot['total_disbursed_cents'] !== $expectedAfter['disbursed_cents']
                || $snapshot['unsettled_legacy_payouts_count'] !== $expectedAfter['unsettled_legacy_payouts_count']) {
                throw new RuntimeException('Post-deletion ROSCA fund snapshot mismatch.');
            }

            $fund->metadata = RoscaFundService::appendAuditLog($fund->metadata, [
                'action' => 'force_delete_'.$scope,
                'operation_id' => $operationId,
                'actor_id' => $actor->id,
                'at' => now()->toIso8601String(),
                'reason' => $reason,
                'reset_payouts' => $resetPayouts,
                'deleted_members' => count(array_filter(
                    $preview['resolved_ids']['delete_member_ids'],
                    fn (int $id) => isset($deleteMemberSet[$id]) && (int) $lockedMembers->get($id)?->rosca_fund_id === $fundId
                )),
                'deleted_payments' => count(array_filter(
                    $preview['resolved_ids']['delete_payment_ids'],
                    fn (int $id) => isset($deletePaymentSet[$id]) && (int) $lockedPayments->get($id)?->rosca_fund_id === $fundId
                )),
            ]);
            $fund->saveQuietly();
        }
    }
}
