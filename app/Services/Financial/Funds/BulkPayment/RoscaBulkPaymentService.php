<?php

namespace App\Services\Financial\Funds\BulkPayment;

use App\Models\RoscaFund;
use App\Models\RoscaFundMember;
use App\Models\RoscaFundPayment;
use App\Models\User;
use App\Services\Financial\Funds\FundFilterOptions;
use App\Services\Financial\Funds\RoscaFundCalculator;
use App\Services\Financial\Funds\RoscaFundService;
use App\Services\Financial\Funds\RoscaPaymentBatchService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Orchestrates ROSCA bulk payment preview loading, permission verification,
 * unified fund-first locking, fingerprint verification, and transactional settlement.
 */
class RoscaBulkPaymentService
{
    private const FUND_COLUMNS = [
        'id',
        'fund_name',
        'status',
        'installment_type',
        'monthly_installment',
        'start_date',
        'end_date',
        'members_count',
    ];

    private const MEMBER_COLUMNS = [
        'id',
        'rosca_fund_id',
        'full_name',
        'national_id',
        'phone',
        'turn_order',
        'status',
        'monthly_installment',
        'installments_count',
        'total_final_amount',
        'paid_amount',
        'remaining_amount',
    ];

    private const PAYMENT_COLUMNS = [
        'id',
        'rosca_fund_id',
        'rosca_fund_member_id',
        'period_month',
        'installment_order',
        'scheduled_amount',
        'paid_amount',
        'payment_status',
        'is_bond_closed',
        'payment_date',
        'received_by',
        'notes',
        'metadata',
        'updated_at',
    ];

    /** @var array<string, array<string, mixed>|null> */
    private array $previewCache = [];

    public function __construct(
        private readonly RoscaBulkPaymentPreviewBuilder $previewBuilder,
    ) {}

    public function previewBuilder(): RoscaBulkPaymentPreviewBuilder
    {
        return $this->previewBuilder;
    }

    public function clearPreviewCache(): void
    {
        $this->previewCache = [];
    }

    /**
     * Eligible funds for bulk payment: active and completed (closed is excluded).
     *
     * @return array<int, string>
     */
    public function eligibleFundsOptions(?User $actor = null): array
    {
        $resolvedActor = $actor ?? auth()->user();
        if (! $resolvedActor || ! Gate::forUser($resolvedActor)->allows('viewAny', RoscaFundPayment::class)) {
            return [];
        }

        return RoscaFund::query()
            ->whereIn('status', RoscaBulkPaymentInput::ALLOWED_FUND_STATUSES)
            ->orderBy('fund_name')
            ->pluck('fund_name', 'id')
            ->all();
    }

    /**
     * @param  array<int, mixed>  $selectedFundIds
     */
    public function resolveSingleEligibleFundId(array $selectedFundIds, ?User $actor = null): ?int
    {
        $resolvedActor = $actor ?? auth()->user();
        if (! $resolvedActor || ! Gate::forUser($resolvedActor)->allows('viewAny', RoscaFundPayment::class)) {
            return null;
        }

        if (count($selectedFundIds) !== 1 || ! is_numeric($selectedFundIds[0])) {
            return null;
        }

        $fundId = (int) $selectedFundIds[0];

        return RoscaFund::query()
            ->whereKey($fundId)
            ->whereIn('status', RoscaBulkPaymentInput::ALLOWED_FUND_STATUSES)
            ->exists()
            ? $fundId
            : null;
    }

    /**
     * Search members inside a specific fund by name, national ID, phone, or turn order.
     *
     * @return array<int, string>
     */
    public function searchFundMembers(int $fundId, ?string $search = null, int $limit = 50, ?User $actor = null): array
    {
        $resolvedActor = $actor ?? auth()->user();
        if ($fundId <= 0 || ! $resolvedActor || ! Gate::forUser($resolvedActor)->allows('viewAny', RoscaFundPayment::class)) {
            return [];
        }

        $query = RoscaFundMember::query()
            ->select(['id', 'full_name', 'national_id', 'phone', 'turn_order'])
            ->where('rosca_fund_id', $fundId)
            ->orderBy('turn_order')
            ->orderBy('id');

        $term = trim((string) $search);
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(function (Builder $q) use ($term, $like): void {
                $q->where('full_name', 'like', $like)
                    ->orWhere('national_id', 'like', $like)
                    ->orWhere('phone', 'like', $like);

                if (ctype_digit($term)) {
                    $q->orWhere('turn_order', (int) $term);
                }
            });
        }

        return $query->limit(max(1, $limit))
            ->get()
            ->mapWithKeys(fn (RoscaFundMember $member): array => [
                (int) $member->id => $this->formatMemberOptionLabel($member),
            ])
            ->all();
    }

    public function memberOptionLabel(int $fundId, mixed $memberId): ?string
    {
        if ($fundId <= 0 || ! is_numeric($memberId) || (int) $memberId <= 0) {
            return null;
        }

        $member = RoscaFundMember::query()
            ->select(['id', 'full_name', 'national_id', 'phone', 'turn_order'])
            ->where('rosca_fund_id', $fundId)
            ->whereKey((int) $memberId)
            ->first();

        return $member ? $this->formatMemberOptionLabel($member) : null;
    }

    /**
     * @return array<string, string>
     */
    public function monthOptionsForFund(mixed $fundId): array
    {
        if (! is_numeric($fundId) || (int) $fundId <= 0) {
            return [];
        }

        return FundFilterOptions::roscaMonths((int) $fundId, FundFilterOptions::ROSCA_MONTH_CONTEXT_PAYMENTS);
    }

    /**
     * Build a preview using bulk queries and an in-request cache keyed by actor and input options.
     *
     * @return array<string, mixed>|null
     */
    public function preview(?RoscaBulkPaymentInput $input, ?User $actor = null): ?array
    {
        if ($input === null) {
            return null;
        }

        $resolvedActor = $this->authorizeAccess($actor);
        $cacheKey = $input->cacheKey((int) $resolvedActor->getKey());

        if (array_key_exists($cacheKey, $this->previewCache)) {
            return $this->previewCache[$cacheKey];
        }

        $fund = RoscaFund::query()
            ->select(self::FUND_COLUMNS)
            ->find($input->fundId);

        if (! $fund) {
            return $this->previewCache[$cacheKey] = null;
        }

        $members = RoscaFundMember::query()
            ->select(self::MEMBER_COLUMNS)
            ->where('rosca_fund_id', $fund->id)
            ->orderBy('turn_order')
            ->orderBy('id')
            ->get();

        $payments = RoscaFundPayment::query()
            ->select(self::PAYMENT_COLUMNS)
            ->where('rosca_fund_id', $fund->id)
            ->orderBy('id')
            ->get();

        $mismatches = RoscaFundCalculator::countCrossFundPaymentMismatches($fund->id);

        return $this->previewCache[$cacheKey] = $this->previewBuilder->build(
            fund: $fund,
            input: $input,
            actor: $resolvedActor,
            members: $members,
            fundPayments: $payments,
            crossFundMismatchCount: $mismatches,
        );
    }

    /**
     * Execute bulk payment inside one transaction under fund -> member -> payment locks.
     * Never reads from the in-request preview cache.
     *
     * @return array{
     *     batch_id: string,
     *     fund_id: int,
     *     fund_name: string,
     *     included_members_count: int,
     *     included_vouchers_count: int,
     *     manually_excluded_members_count: int,
     *     total_amount_cents: int,
     *     total_amount: float,
     *     confirmed_payment_ids: list<int>,
     *     payment_date: string,
     *     close_bond: bool
     * }
     */
    public function execute(
        RoscaBulkPaymentInput $input,
        string $expectedFingerprint,
        ?User $actor = null,
    ): array {
        $this->clearPreviewCache();
        $resolvedActor = $this->authorizeAccess($actor);

        if (trim($expectedFingerprint) === '') {
            throw ValidationException::withMessages([
                'fingerprint' => __('funds.rosca_funds.validation.preview_fingerprint_required'),
            ]);
        }

        if ($input->paymentDate === null) {
            throw ValidationException::withMessages([
                'payment_date' => __('funds.rosca_fund_payments.validation.payment_date_required'),
            ]);
        }

        return DB::transaction(function () use ($input, $expectedFingerprint, $resolvedActor): array {
            $lockedFund = RoscaFund::query()
                ->select(self::FUND_COLUMNS)
                ->whereKey($input->fundId)
                ->lockForUpdate()
                ->first();

            if (! $lockedFund) {
                throw ValidationException::withMessages([
                    'rosca_fund_id' => __('funds.rosca_fund_members.validation.fund_required'),
                ]);
            }

            $lockedMembers = RoscaFundMember::query()
                ->select(self::MEMBER_COLUMNS)
                ->where('rosca_fund_id', $lockedFund->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $lockedPayments = RoscaFundPayment::query()
                ->select(self::PAYMENT_COLUMNS)
                ->where('rosca_fund_id', $lockedFund->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $mismatches = RoscaFundCalculator::countCrossFundPaymentMismatches($lockedFund->id, forUpdate: true);

            $plan = $this->previewBuilder->build(
                fund: $lockedFund,
                input: $input,
                actor: $resolvedActor,
                members: $lockedMembers,
                fundPayments: $lockedPayments,
                crossFundMismatchCount: $mismatches,
            );

            $this->assertPlanExecutable($plan, $expectedFingerprint);

            $membersById = $lockedMembers->keyBy('id');
            $paymentsById = $lockedPayments->keyBy('id');
            $batchId = (string) Str::uuid();
            $confirmedPaymentIds = [];
            $includedMemberIds = [];

            foreach ($plan['executable_items'] as $item) {
                /** @var RoscaFundMember|null $member */
                $member = $membersById->get($item['member_id']);
                /** @var RoscaFundPayment|null $payment */
                $payment = $paymentsById->get($item['payment_id']);

                if (! $member || ! $payment) {
                    throw ValidationException::withMessages([
                        'fingerprint' => __('funds.rosca_funds.validation.preview_stale'),
                    ]);
                }

                RoscaPaymentBatchService::confirmLockedVoucherForBulkPayment(
                    lockedFund: $lockedFund,
                    lockedMember: $member,
                    lockedPayment: $payment,
                    addedCents: (int) $item['operation_cents'],
                    confirmedDate: (string) $input->paymentDate,
                    closeBond: $input->closeBond,
                    batchId: $batchId,
                    actor: $resolvedActor,
                );

                $confirmedPaymentIds[] = (int) $payment->id;
                $includedMemberIds[(int) $member->id] = true;
            }

            $memberIdsToReaggregate = array_keys($includedMemberIds);
            sort($memberIdsToReaggregate, SORT_NUMERIC);

            foreach ($memberIdsToReaggregate as $memberId) {
                /** @var RoscaFundMember $member */
                $member = $membersById->get($memberId);
                RoscaFundService::reaggregateMemberPaid($member, forUpdate: true);
            }

            return [
                'batch_id' => $batchId,
                'fund_id' => (int) $lockedFund->id,
                'fund_name' => (string) $lockedFund->fund_name,
                'included_members_count' => (int) $plan['included_members_count'],
                'included_vouchers_count' => count($confirmedPaymentIds),
                'manually_excluded_members_count' => (int) $plan['manually_excluded_members_count'],
                'total_amount_cents' => (int) $plan['total_amount_cents'],
                'total_amount' => (float) $plan['total_amount'],
                'confirmed_payment_ids' => $confirmedPaymentIds,
                'payment_date' => (string) $input->paymentDate,
                'close_bond' => $input->closeBond,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function assertPlanExecutable(array $plan, string $expectedFingerprint): void
    {
        if (! empty($plan['invalid_excluded_member_ids'])) {
            throw ValidationException::withMessages([
                'excluded_member_ids' => __('funds.rosca_fund_payments.bulk_payment.validation.excluded_member_out_of_scope'),
            ]);
        }

        if ($plan['has_conflicts']) {
            throw ValidationException::withMessages([
                'rosca_fund_id' => $plan['conflicts'][0],
            ]);
        }

        if (! hash_equals($expectedFingerprint, (string) $plan['fingerprint'])) {
            throw ValidationException::withMessages([
                'fingerprint' => __('funds.rosca_funds.validation.preview_stale'),
            ]);
        }

        if (empty($plan['executable_items'])) {
            throw ValidationException::withMessages([
                'rosca_fund_id' => __('funds.rosca_fund_payments.bulk_payment.validation.no_eligible_vouchers'),
            ]);
        }
    }

    private function authorizeAccess(?User $actor): User
    {
        $resolved = $actor ?? auth()->user();
        if (! $resolved || ! $resolved->exists) {
            throw new AuthorizationException(__('funds.rosca_fund_payments.validation.unauthorized_confirm'));
        }

        if (! Gate::forUser($resolved)->allows('viewAny', RoscaFundPayment::class)
            || ! Gate::forUser($resolved)->allows('update', new RoscaFundPayment)) {
            throw new AuthorizationException(__('funds.rosca_fund_payments.validation.unauthorized_confirm'));
        }

        return $resolved;
    }

    private function formatMemberOptionLabel(RoscaFundMember $member): string
    {
        $parts = [(string) $member->full_name];

        if ((int) $member->turn_order > 0) {
            $parts[] = __('funds.rosca_fund_payments.bulk_payment.member_turn_badge', ['turn' => (int) $member->turn_order]);
        }

        if (filled($member->national_id)) {
            $parts[] = (string) $member->national_id;
        } elseif (filled($member->phone)) {
            $parts[] = (string) $member->phone;
        }

        return implode(' — ', $parts);
    }
}
