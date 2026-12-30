<?php

namespace App\Services\Financial\Funds\BulkPayment;

use App\Enums\FundPaymentStatus;
use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Financial\Funds\RoscaFundCalculator;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Pure, side-effect-free builder for ROSCA bulk payment previews and execution plans.
 * Used identically for modal rendering and locked transactional re-verification.
 */
class RoscaBulkPaymentPreviewBuilder
{
    public const ROW_INCLUDED = 'included';

    public const ROW_MANUALLY_EXCLUDED = 'manually_excluded';

    public const ROW_AUTO_EXCLUDED = 'auto_excluded';

    public const ROW_MISSING_VOUCHER = 'missing_voucher';

    /**
     * @param  Collection<int, RoscaFundMember>  $members
     * @param  Collection<int, RoscaFundPayment>  $fundPayments
     * @return array<string, mixed>
     */
    public function build(
        RoscaFund $fund,
        RoscaBulkPaymentInput $input,
        User $actor,
        Collection $members,
        Collection $fundPayments,
        int $crossFundMismatchCount = 0,
    ): array {
        $orderedMembers = $members->sortBy([['turn_order', 'asc'], ['id', 'asc']])->values();
        $conflicts = $this->collectFundAndScopeConflicts($fund, $input, $orderedMembers, $crossFundMismatchCount);

        [$scopedMembers, $invalidExcludedIds] = $this->resolveScopedMembersAndExcluded($input, $orderedMembers);
        if ($invalidExcludedIds !== []) {
            $conflicts[] = __('funds.rosca_fund_payments.bulk_payment.validation.excluded_member_out_of_scope');
        }

        $paymentsByMember = $fundPayments->groupBy('rosca_fund_member_id');
        $excludedMemberSet = array_fill_keys($input->excludedMemberIds, true);
        $fundStartMonthKey = $fund->start_date?->format('Y-m');

        $memberGroups = [];
        $executableItems = [];
        $scopedVouchersForFingerprint = [];
        $memberFingerprints = [];

        $includedMembersCount = 0;
        $includedVouchersCount = 0;
        $manuallyExcludedMembersCount = 0;
        $autoExcludedVouchersCount = 0;
        $missingDueVouchersCount = 0;
        $totalAmountCents = 0;
        $hasUnauthorizedView = false;

        foreach ($scopedMembers as $member) {
            /** @var Collection<int, RoscaFundPayment> $memberPayments */
            $memberPayments = $paymentsByMember->get($member->id, collect());
            $evaluation = $this->evaluateMember(
                fund: $fund,
                member: $member,
                memberPayments: $memberPayments,
                input: $input,
                actor: $actor,
                isRequestedExcluded: isset($excludedMemberSet[(int) $member->id]),
                fundStartMonthKey: $fundStartMonthKey,
            );

            if ($evaluation['has_unauthorized_view']) {
                $hasUnauthorizedView = true;
            }

            $memberFingerprints[] = $evaluation['member_fingerprint'];
            foreach ($evaluation['voucher_fingerprints'] as $vf) {
                $scopedVouchersForFingerprint[] = $vf;
            }

            if ($evaluation['included_vouchers_count'] > 0) {
                $includedMembersCount++;
                $includedVouchersCount += $evaluation['included_vouchers_count'];
                $totalAmountCents += $evaluation['included_amount_cents'];
                foreach ($evaluation['executable_items'] as $item) {
                    $executableItems[] = $item;
                }
            }

            if ($evaluation['is_manually_excluded']) {
                $manuallyExcludedMembersCount++;
            }

            $autoExcludedVouchersCount += $evaluation['auto_excluded_count'];
            $missingDueVouchersCount += $evaluation['missing_due_count'];
            $memberGroups[] = $evaluation['group'];
        }

        if ($hasUnauthorizedView) {
            $conflicts[] = __('funds.rosca_fund_payments.validation.unauthorized_confirm');
        }

        usort($executableItems, static fn (array $a, array $b): int => $a['payment_id'] <=> $b['payment_id']);
        usort($memberFingerprints, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        usort($scopedVouchersForFingerprint, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        $fingerprint = $this->computeFingerprint(
            fund: $fund,
            input: $input,
            actor: $actor,
            crossFundMismatchCount: $crossFundMismatchCount,
            memberFingerprints: $memberFingerprints,
            voucherFingerprints: $scopedVouchersForFingerprint,
            executableItems: $executableItems,
        );

        return [
            'fund_id' => (int) $fund->id,
            'fund_name' => (string) $fund->fund_name,
            'fund_status' => (string) $fund->status,
            'member_scope' => $input->memberScope,
            'member_id' => $input->memberId,
            'month_keys' => $input->monthKeys,
            'payment_date' => $input->paymentDate,
            'close_bond' => $input->closeBond,
            'excluded_member_ids' => $input->excludedMemberIds,
            'invalid_excluded_member_ids' => $invalidExcludedIds,
            'scoped_members_count' => $scopedMembers->count(),
            'included_members_count' => $includedMembersCount,
            'included_vouchers_count' => $includedVouchersCount,
            'manually_excluded_members_count' => $manuallyExcludedMembersCount,
            'auto_excluded_vouchers_count' => $autoExcludedVouchersCount,
            'missing_due_vouchers_count' => $missingDueVouchersCount,
            'total_amount_cents' => $totalAmountCents,
            'total_amount' => RoscaFundCalculator::fromCents($totalAmountCents),
            'member_groups' => $memberGroups,
            'executable_items' => $executableItems,
            'conflicts' => array_values(array_unique($conflicts)),
            'has_conflicts' => $conflicts !== [],
            'can_confirm' => $conflicts === [] && $includedVouchersCount > 0 && $input->paymentDate !== null,
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * Filter and paginate member groups for display only (never affects totals or fingerprint).
     *
     * @param  list<array<string, mixed>>  $memberGroups
     * @return array{
     *     groups: list<array<string, mixed>>,
     *     current_page: int,
     *     last_page: int,
     *     total_groups: int,
     *     filtered_groups: int,
     *     per_page: int
     * }
     */
    public function paginateMemberGroups(
        array $memberGroups,
        ?string $search = null,
        int $page = 1,
        int $perPage = 10,
    ): array {
        $totalGroups = count($memberGroups);
        $needle = mb_strtolower(trim((string) $search));

        if ($needle !== '') {
            $memberGroups = array_values(array_filter(
                $memberGroups,
                fn (array $group): bool => $this->groupMatchesSearch($group, $needle),
            ));
        }

        $filteredCount = count($memberGroups);
        $safePerPage = max(1, $perPage);
        $lastPage = max(1, (int) ceil($filteredCount / $safePerPage));
        $currentPage = max(1, min($page, $lastPage));
        $offset = ($currentPage - 1) * $safePerPage;

        return [
            'groups' => array_slice($memberGroups, $offset, $safePerPage),
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'total_groups' => $totalGroups,
            'filtered_groups' => $filteredCount,
            'per_page' => $safePerPage,
        ];
    }

    /**
     * @param  array<string, mixed>  $group
     */
    private function groupMatchesSearch(array $group, string $needle): bool
    {
        foreach (['full_name', 'national_id', 'phone', 'turn_order'] as $field) {
            $text = (string) ($group[$field] ?? '');
            if ($text !== '' && str_contains(mb_strtolower($text), $needle)) {
                return true;
            }
        }

        foreach ($group['rows'] ?? [] as $row) {
            foreach (['payment_id', 'month_key', 'month_label'] as $field) {
                $val = (string) ($row[$field] ?? '');
                if ($val !== '' && str_contains(mb_strtolower($val), $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $orderedMembers
     * @return list<string>
     */
    private function collectFundAndScopeConflicts(
        RoscaFund $fund,
        RoscaBulkPaymentInput $input,
        Collection $orderedMembers,
        int $crossFundMismatchCount,
    ): array {
        $conflicts = [];

        if (! in_array((string) $fund->status, RoscaBulkPaymentInput::ALLOWED_FUND_STATUSES, true)) {
            $conflicts[] = __('funds.rosca_fund_payments.bulk_payment.validation.fund_status_not_eligible');
        }

        if ($crossFundMismatchCount > 0) {
            $conflicts[] = __('funds.rosca_funds.validation.cross_fund_payment_mismatch', [
                'count' => $crossFundMismatchCount,
            ]);
        }

        if ($input->monthKeys === []) {
            $conflicts[] = __('funds.rosca_fund_payments.bulk_payment.validation.months_required');
        }

        if ($input->memberScope === RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER) {
            if ($input->memberId === null) {
                $conflicts[] = __('funds.rosca_fund_payments.validation.member_required');
            } elseif (! $orderedMembers->contains(static fn (RoscaFundMember $m): bool => (int) $m->id === $input->memberId)) {
                $conflicts[] = __('funds.rosca_fund_payments.validation.member_fund_mismatch');
            }
        }

        return $conflicts;
    }

    /**
     * @param  Collection<int, RoscaFundMember>  $orderedMembers
     * @return array{0: Collection<int, RoscaFundMember>, 1: list<int>}
     */
    private function resolveScopedMembersAndExcluded(
        RoscaBulkPaymentInput $input,
        Collection $orderedMembers,
    ): array {
        if ($input->memberScope === RoscaBulkPaymentInput::SCOPE_SINGLE_MEMBER) {
            $scoped = $input->memberId !== null
                ? $orderedMembers->filter(static fn (RoscaFundMember $m): bool => (int) $m->id === $input->memberId)->values()
                : collect();

            return [$scoped, $input->excludedMemberIds];
        }

        $validIds = $orderedMembers->pluck('id')->map(static fn ($id): int => (int) $id)->flip();
        $invalidExcluded = [];
        foreach ($input->excludedMemberIds as $excludedId) {
            if (! $validIds->has($excludedId)) {
                $invalidExcluded[] = $excludedId;
            }
        }

        return [$orderedMembers, $invalidExcluded];
    }

    /**
     * @param  Collection<int, RoscaFundPayment>  $memberPayments
     * @return array<string, mixed>
     */
    private function evaluateMember(
        RoscaFund $fund,
        RoscaFundMember $member,
        Collection $memberPayments,
        RoscaBulkPaymentInput $input,
        User $actor,
        bool $isRequestedExcluded,
        ?string $fundStartMonthKey,
    ): array {
        $ctx = $this->buildMemberContext($fund, $member, $memberPayments);
        $paymentsByMonth = $memberPayments
            ->sortBy([['installment_order', 'asc'], ['id', 'asc']])
            ->groupBy(static fn (RoscaFundPayment $p): string => $p->period_month?->format('Y-m') ?? '');

        $rows = [];
        $provisionalEligibleIndexes = [];
        $provisionalBatchCents = 0;
        $voucherFingerprints = [];
        $hasUnauthorizedView = false;
        $missingDueCount = 0;
        $remainingGenerationSlots = $ctx['remaining_generation_slots'];

        foreach ($input->monthKeys as $monthKey) {
            /** @var Collection<int, RoscaFundPayment> $monthVouchers */
            $monthVouchers = $paymentsByMonth->get($monthKey, collect());
            $monthLabel = $this->formatMonthLabel($monthKey);

            if ($monthVouchers->isEmpty()) {
                $isDueMissing = $ctx['can_generate_missing']
                    && $remainingGenerationSlots > 0
                    && ($fundStartMonthKey === null || $monthKey >= $fundStartMonthKey);

                if ($isDueMissing) {
                    $missingDueCount++;
                    $remainingGenerationSlots--;
                }

                $rows[] = $this->buildMissingMonthRow($member, $monthKey, $monthLabel, $ctx['monthly_cents'], $isDueMissing);

                continue;
            }

            foreach ($monthVouchers as $payment) {
                $voucherEval = $this->evaluateExistingVoucher($member, $payment, $monthKey, $monthLabel, $ctx, $actor);
                if ($voucherEval === null) {
                    $hasUnauthorizedView = true;

                    continue;
                }

                $voucherFingerprints[] = $voucherEval['fingerprint'];
                $rowIndex = count($rows);
                $rows[] = $voucherEval['row'];

                if ($voucherEval['is_provisional_eligible']) {
                    $provisionalEligibleIndexes[] = $rowIndex;
                    $provisionalBatchCents += $voucherEval['row']['operation_cents'];
                }
            }
        }

        $provisionalEligibleIndexes = $this->applyObligationCapToRows(
            rows: $rows,
            provisionalEligibleIndexes: $provisionalEligibleIndexes,
            provisionalBatchCents: $provisionalBatchCents,
            computedObligationCents: $ctx['computed_obligation_cents'],
            remainingObligationCents: $ctx['remaining_obligation_cents'],
        );

        $settled = $this->applyManualExclusionAndCollectItems(
            rows: $rows,
            member: $member,
            hasEligibleVouchers: $provisionalEligibleIndexes !== [],
            allowManualExclusion: $input->memberScope === RoscaBulkPaymentInput::SCOPE_ALL_MEMBERS,
            isRequestedExcluded: $isRequestedExcluded,
        );

        return [
            'has_unauthorized_view' => $hasUnauthorizedView,
            'is_manually_excluded' => $settled['is_manually_excluded'],
            'included_vouchers_count' => $settled['included_count'],
            'included_amount_cents' => $settled['included_amount_cents'],
            'auto_excluded_count' => $settled['auto_excluded_count'],
            'missing_due_count' => $missingDueCount,
            'executable_items' => $settled['executable_items'],
            'member_fingerprint' => [
                'id' => (int) $member->id,
                'status' => (string) $member->status,
                'monthly_cents' => $ctx['monthly_cents'],
                'installments_count' => $ctx['installments_count'],
                'stored_obligation_cents' => $ctx['stored_obligation_cents'],
                'computed_obligation_cents' => $ctx['computed_obligation_cents'],
                'actual_paid_cents' => $ctx['actual_paid_cents'],
            ],
            'voucher_fingerprints' => $voucherFingerprints,
            'group' => $this->assembleMemberGroup($member, $ctx, $rows, $settled, $provisionalEligibleIndexes !== []),
        ];
    }

    /**
     * @param  Collection<int, RoscaFundPayment>  $memberPayments
     * @return array<string, mixed>
     */
    private function buildMemberContext(RoscaFund $fund, RoscaFundMember $member, Collection $memberPayments): array
    {
        $monthlyCents = RoscaFundCalculator::toCents($member->monthly_installment);
        $installmentsCount = max(1, (int) $member->installments_count);
        $computedObligationCents = RoscaFundCalculator::obligationCents($installmentsCount, $monthlyCents);
        $storedObligationCents = RoscaFundCalculator::toCents($member->total_final_amount);
        $hasObligationMismatch = $storedObligationCents !== $computedObligationCents;

        $actualPaidCents = (int) $memberPayments->sum(
            static fn (RoscaFundPayment $p): int => RoscaFundCalculator::toCents($p->paid_amount)
        );
        $remainingObligationCents = max(0, $computedObligationCents - $actualPaidCents);

        $canGenerateMissing = (string) $fund->status === 'active'
            && (string) $member->status === 'active'
            && $monthlyCents > 0
            && ! $hasObligationMismatch
            && ! ($computedObligationCents > 0 && $actualPaidCents >= $computedObligationCents)
            && $memberPayments->count() < $installmentsCount;

        return [
            'monthly_cents' => $monthlyCents,
            'installments_count' => $installmentsCount,
            'computed_obligation_cents' => $computedObligationCents,
            'stored_obligation_cents' => $storedObligationCents,
            'has_obligation_mismatch' => $hasObligationMismatch,
            'actual_paid_cents' => $actualPaidCents,
            'remaining_obligation_cents' => $remainingObligationCents,
            'member_status_blocker' => $this->resolveMemberStatusBlocker((string) $member->status),
            'can_generate_missing' => $canGenerateMissing,
            'remaining_generation_slots' => max(0, $installmentsCount - $memberPayments->count()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMissingMonthRow(
        RoscaFundMember $member,
        string $monthKey,
        string $monthLabel,
        int $monthlyCents,
        bool $isDueMissing,
    ): array {
        $scheduledCents = $isDueMissing ? $monthlyCents : 0;

        return [
            'row_type' => self::ROW_MISSING_VOUCHER,
            'payment_id' => null,
            'member_id' => (int) $member->id,
            'member_name' => (string) $member->full_name,
            'month_key' => $monthKey,
            'month_label' => $monthLabel,
            'installment_order' => null,
            'scheduled_cents' => $scheduledCents,
            'scheduled_amount' => RoscaFundCalculator::fromCents($scheduledCents),
            'paid_cents' => 0,
            'paid_amount' => 0.0,
            'operation_cents' => 0,
            'operation_amount' => 0.0,
            'is_due_missing' => $isDueMissing,
            'reason_code' => $isDueMissing ? 'missing_due_voucher' : 'no_voucher_for_month',
            'reason' => $isDueMissing
                ? __('funds.rosca_fund_payments.bulk_payment.reasons.missing_due_voucher')
                : __('funds.rosca_fund_payments.bulk_payment.reasons.no_voucher_for_month'),
        ];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array{row: array<string, mixed>, fingerprint: array<string, mixed>, is_provisional_eligible: bool}|null
     */
    private function evaluateExistingVoucher(
        RoscaFundMember $member,
        RoscaFundPayment $payment,
        string $monthKey,
        string $monthLabel,
        array $ctx,
        User $actor,
    ): ?array {
        if (! Gate::forUser($actor)->allows('view', $payment)) {
            return null;
        }

        $canUpdate = Gate::forUser($actor)->allows('update', $payment);
        $scheduledCents = RoscaFundCalculator::toCents($payment->scheduled_amount);
        $paidCents = RoscaFundCalculator::toCents($payment->paid_amount);
        $remainingCents = $scheduledCents - $paidCents;
        $statusValue = $payment->payment_status instanceof FundPaymentStatus
            ? $payment->payment_status->value
            : (string) $payment->payment_status;

        $autoExcludeCode = $this->resolveVoucherAutoExcludeCode(
            memberStatusBlocker: $ctx['member_status_blocker'],
            hasObligationMismatch: $ctx['has_obligation_mismatch'],
            canUpdate: $canUpdate,
            isBondClosed: (bool) $payment->is_bond_closed,
            statusValue: $statusValue,
            scheduledCents: $scheduledCents,
            remainingCents: $remainingCents,
        );

        $reason = match ($autoExcludeCode) {
            null => null,
            'obligation_mismatch' => __('funds.rosca_fund_payments.bulk_payment.reasons.obligation_mismatch', [
                'stored' => number_format(RoscaFundCalculator::fromCents($ctx['stored_obligation_cents']), 2),
                'computed' => number_format(RoscaFundCalculator::fromCents($ctx['computed_obligation_cents']), 2),
            ]),
            default => __('funds.rosca_fund_payments.bulk_payment.reasons.'.$autoExcludeCode),
        };

        $operationCents = $autoExcludeCode === null ? $remainingCents : 0;

        return [
            'is_provisional_eligible' => $autoExcludeCode === null,
            'fingerprint' => [
                'id' => (int) $payment->id,
                'member_id' => (int) $payment->rosca_fund_member_id,
                'period_month' => $payment->period_month?->toDateString(),
                'installment_order' => (int) $payment->installment_order,
                'scheduled_cents' => $scheduledCents,
                'paid_cents' => $paidCents,
                'status' => $statusValue,
                'is_bond_closed' => (bool) $payment->is_bond_closed,
                'payment_date' => $payment->payment_date?->toDateString(),
                'received_by' => $payment->received_by,
                'updated_at' => $payment->getRawOriginal('updated_at'),
            ],
            'row' => [
                'row_type' => $autoExcludeCode === null ? self::ROW_INCLUDED : self::ROW_AUTO_EXCLUDED,
                'payment_id' => (int) $payment->id,
                'member_id' => (int) $member->id,
                'member_name' => (string) $member->full_name,
                'month_key' => $monthKey,
                'month_label' => $monthLabel,
                'installment_order' => (int) $payment->installment_order,
                'scheduled_cents' => $scheduledCents,
                'scheduled_amount' => RoscaFundCalculator::fromCents($scheduledCents),
                'paid_cents' => $paidCents,
                'paid_amount' => RoscaFundCalculator::fromCents($paidCents),
                'operation_cents' => $operationCents,
                'operation_amount' => RoscaFundCalculator::fromCents($operationCents),
                'is_due_missing' => false,
                'reason_code' => $autoExcludeCode,
                'reason' => $reason,
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<int>  $provisionalEligibleIndexes
     * @return list<int>
     */
    private function applyObligationCapToRows(
        array &$rows,
        array $provisionalEligibleIndexes,
        int $provisionalBatchCents,
        int $computedObligationCents,
        int $remainingObligationCents,
    ): array {
        if ($provisionalBatchCents <= 0 || ($computedObligationCents > 0 && $provisionalBatchCents <= $remainingObligationCents)) {
            return $provisionalEligibleIndexes;
        }

        $reason = __('funds.rosca_fund_payments.bulk_payment.reasons.exceeds_member_obligation', [
            'batch' => number_format(RoscaFundCalculator::fromCents($provisionalBatchCents), 2),
            'remaining' => number_format(RoscaFundCalculator::fromCents($remainingObligationCents), 2),
        ]);

        foreach ($provisionalEligibleIndexes as $idx) {
            $rows[$idx]['row_type'] = self::ROW_AUTO_EXCLUDED;
            $rows[$idx]['operation_cents'] = 0;
            $rows[$idx]['operation_amount'] = 0.0;
            $rows[$idx]['reason_code'] = 'exceeds_member_obligation';
            $rows[$idx]['reason'] = $reason;
        }

        return [];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{
     *     is_manually_excluded: bool,
     *     included_count: int,
     *     included_amount_cents: int,
     *     auto_excluded_count: int,
     *     executable_items: list<array<string, mixed>>
     * }
     */
    private function applyManualExclusionAndCollectItems(
        array &$rows,
        RoscaFundMember $member,
        bool $hasEligibleVouchers,
        bool $allowManualExclusion,
        bool $isRequestedExcluded,
    ): array {
        $isManuallyExcluded = $allowManualExclusion && $hasEligibleVouchers && $isRequestedExcluded;
        $executableItems = [];
        $includedAmountCents = 0;
        $includedCount = 0;
        $autoExcludedCount = 0;

        foreach ($rows as $idx => $row) {
            if ($row['row_type'] === self::ROW_AUTO_EXCLUDED) {
                $autoExcludedCount++;
            }

            if ($row['row_type'] !== self::ROW_INCLUDED) {
                continue;
            }

            if ($isManuallyExcluded) {
                $rows[$idx]['row_type'] = self::ROW_MANUALLY_EXCLUDED;
                $rows[$idx]['operation_cents'] = 0;
                $rows[$idx]['operation_amount'] = 0.0;
                $rows[$idx]['reason_code'] = 'manually_excluded';
                $rows[$idx]['reason'] = __('funds.rosca_fund_payments.bulk_payment.reasons.manually_excluded');
            } else {
                $includedCount++;
                $includedAmountCents += $row['operation_cents'];
                $executableItems[] = [
                    'payment_id' => (int) $row['payment_id'],
                    'member_id' => (int) $member->id,
                    'operation_cents' => (int) $row['operation_cents'],
                    'operation_amount' => (float) $row['operation_amount'],
                ];
            }
        }

        return [
            'is_manually_excluded' => $isManuallyExcluded,
            'included_count' => $includedCount,
            'included_amount_cents' => $includedAmountCents,
            'auto_excluded_count' => $autoExcludedCount,
            'executable_items' => $executableItems,
        ];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $settled
     * @return array<string, mixed>
     */
    private function assembleMemberGroup(
        RoscaFundMember $member,
        array $ctx,
        array $rows,
        array $settled,
        bool $hasEligibleVouchers,
    ): array {
        return [
            'member_id' => (int) $member->id,
            'turn_order' => (int) $member->turn_order,
            'full_name' => (string) $member->full_name,
            'national_id' => (string) ($member->national_id ?? ''),
            'phone' => (string) ($member->phone ?? ''),
            'status' => (string) $member->status,
            'obligation_amount' => RoscaFundCalculator::fromCents($ctx['computed_obligation_cents']),
            'actual_paid_amount' => RoscaFundCalculator::fromCents($ctx['actual_paid_cents']),
            'remaining_obligation_amount' => RoscaFundCalculator::fromCents($ctx['remaining_obligation_cents']),
            'has_eligible_vouchers' => $hasEligibleVouchers,
            'is_included' => $hasEligibleVouchers && ! $settled['is_manually_excluded'],
            'is_manually_excluded' => $settled['is_manually_excluded'],
            'included_vouchers_count' => $settled['included_count'],
            'included_amount' => RoscaFundCalculator::fromCents($settled['included_amount_cents']),
            'rows' => $rows,
        ];
    }

    private function formatMonthLabel(string $monthKey): string
    {
        $monthDate = Carbon::createFromFormat('!Y-m', $monthKey);

        return $monthDate instanceof Carbon
            ? FundFilterOptions::formatMonthYearLabel($monthDate)
            : $monthKey;
    }

    private function resolveMemberStatusBlocker(string $status): ?string
    {
        if (in_array($status, RoscaBulkPaymentInput::ALLOWED_MEMBER_STATUSES, true)) {
            return null;
        }

        return $status === 'dropped' ? 'member_dropped' : 'member_status_invalid';
    }

    private function resolveVoucherAutoExcludeCode(
        ?string $memberStatusBlocker,
        bool $hasObligationMismatch,
        bool $canUpdate,
        bool $isBondClosed,
        string $statusValue,
        int $scheduledCents,
        int $remainingCents,
    ): ?string {
        if ($memberStatusBlocker !== null) {
            return $memberStatusBlocker;
        }
        if ($hasObligationMismatch) {
            return 'obligation_mismatch';
        }
        if (! $canUpdate) {
            return 'unauthorized_update';
        }
        if ($isBondClosed) {
            return 'bond_closed';
        }
        if ($statusValue === FundPaymentStatus::PAID->value) {
            return 'already_paid';
        }
        if ($scheduledCents <= 0) {
            return 'non_positive_scheduled';
        }
        if ($remainingCents <= 0) {
            return 'no_remaining_balance';
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $memberFingerprints
     * @param  list<array<string, mixed>>  $voucherFingerprints
     * @param  list<array<string, mixed>>  $executableItems
     */
    private function computeFingerprint(
        RoscaFund $fund,
        RoscaBulkPaymentInput $input,
        User $actor,
        int $crossFundMismatchCount,
        array $memberFingerprints,
        array $voucherFingerprints,
        array $executableItems,
    ): string {
        $payload = [
            'actor_id' => (int) $actor->getKey(),
            'fund' => [
                'id' => (int) $fund->id,
                'status' => (string) $fund->status,
                'installment_type' => $fund->installment_type?->value,
                'monthly_cents' => RoscaFundCalculator::toCents($fund->monthly_installment),
                'start_date' => $fund->start_date?->toDateString(),
                'end_date' => $fund->end_date?->toDateString(),
                'members_count' => (int) $fund->members_count,
            ],
            'member_scope' => $input->memberScope,
            'member_id' => $input->memberId,
            'months' => $input->monthKeys,
            'payment_date' => $input->paymentDate,
            'close_bond' => $input->closeBond,
            'excluded_member_ids' => $input->excludedMemberIds,
            'mismatches' => $crossFundMismatchCount,
            'members' => $memberFingerprints,
            'vouchers' => $voucherFingerprints,
            'executable_items' => array_map(
                static fn (array $item): array => [
                    'payment_id' => $item['payment_id'],
                    'member_id' => $item['member_id'],
                    'operation_cents' => $item['operation_cents'],
                ],
                $executableItems,
            ),
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
