<?php

namespace App\Services\Financial\Funds\BulkPayment;

use App\Services\Financial\Funds\FundFilterOptions;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Immutable, normalized input value object for ROSCA bulk payment preview and execution.
 * Display-only state (preview search and page) is intentionally excluded.
 */
final readonly class RoscaBulkPaymentInput
{
    public const SCOPE_SINGLE_MEMBER = 'single_member';

    public const SCOPE_ALL_MEMBERS = 'all_members';

    /** @var list<string> */
    public const ALLOWED_FUND_STATUSES = ['active', 'completed'];

    /** @var list<string> */
    public const ALLOWED_MEMBER_STATUSES = ['active', 'completed'];

    /**
     * @param  list<string>  $monthKeys
     * @param  list<int>  $excludedMemberIds
     */
    public function __construct(
        public int $fundId,
        public string $memberScope,
        public ?int $memberId,
        public array $monthKeys,
        public ?string $paymentDate,
        public bool $closeBond,
        public array $excludedMemberIds,
    ) {}

    /**
     * Normalize raw form values for preview building without throwing on incomplete selections.
     */
    public static function fromRaw(
        mixed $fundId,
        mixed $memberScope,
        mixed $memberId,
        mixed $monthKeys,
        mixed $paymentDate,
        mixed $closeBond = false,
        mixed $excludedMemberIds = [],
    ): ?self {
        if (! is_numeric($fundId) || (int) $fundId <= 0) {
            return null;
        }

        $normalizedScope = $memberScope === self::SCOPE_SINGLE_MEMBER
            ? self::SCOPE_SINGLE_MEMBER
            : self::SCOPE_ALL_MEMBERS;

        $normalizedMemberId = ($normalizedScope === self::SCOPE_SINGLE_MEMBER && is_numeric($memberId) && (int) $memberId > 0)
            ? (int) $memberId
            : null;

        $normalizedExcluded = $normalizedScope === self::SCOPE_ALL_MEMBERS
            ? self::normalizePositiveIntList($excludedMemberIds)
            : [];

        return new self(
            fundId: (int) $fundId,
            memberScope: $normalizedScope,
            memberId: $normalizedMemberId,
            monthKeys: self::normalizeMonthKeys($monthKeys),
            paymentDate: self::normalizeDateString($paymentDate),
            closeBond: filter_var($closeBond, FILTER_VALIDATE_BOOLEAN),
            excludedMemberIds: $normalizedExcluded,
        );
    }

    /**
     * Strictly validate raw values prior to executing a transactional bulk payment.
     */
    public static function validated(
        mixed $fundId,
        mixed $memberScope,
        mixed $memberId,
        mixed $monthKeys,
        mixed $paymentDate,
        mixed $closeBond = false,
        mixed $excludedMemberIds = [],
    ): self {
        if (! is_numeric($fundId) || (int) $fundId <= 0) {
            throw ValidationException::withMessages([
                'rosca_fund_id' => __('funds.rosca_fund_members.validation.fund_required'),
            ]);
        }

        if (! in_array($memberScope, [self::SCOPE_SINGLE_MEMBER, self::SCOPE_ALL_MEMBERS], true)) {
            throw ValidationException::withMessages([
                'member_scope' => __('funds.rosca_fund_payments.bulk_payment.validation.invalid_member_scope'),
            ]);
        }

        $normalizedMemberId = null;
        if ($memberScope === self::SCOPE_SINGLE_MEMBER) {
            if (! is_numeric($memberId) || (int) $memberId <= 0) {
                throw ValidationException::withMessages([
                    'member_id' => __('funds.rosca_fund_payments.validation.member_required'),
                ]);
            }
            $normalizedMemberId = (int) $memberId;
        }

        $normalizedMonths = self::normalizeMonthKeys($monthKeys);
        if ($normalizedMonths === []) {
            throw ValidationException::withMessages([
                'month_keys' => __('funds.rosca_fund_payments.bulk_payment.validation.months_required'),
            ]);
        }

        if (blank($paymentDate)) {
            throw ValidationException::withMessages([
                'payment_date' => __('funds.rosca_fund_payments.validation.payment_date_required'),
            ]);
        }

        $normalizedDate = self::normalizeDateString($paymentDate);
        if ($normalizedDate === null) {
            throw ValidationException::withMessages([
                'payment_date' => __('funds.rosca_fund_payments.validation.payment_date_invalid'),
            ]);
        }

        $rawExcluded = self::normalizeRawExcludedIds($excludedMemberIds);
        if ($memberScope === self::SCOPE_SINGLE_MEMBER && $rawExcluded !== []) {
            throw ValidationException::withMessages([
                'excluded_member_ids' => __('funds.rosca_fund_payments.bulk_payment.validation.excluded_member_out_of_scope'),
            ]);
        }

        return new self(
            fundId: (int) $fundId,
            memberScope: $memberScope,
            memberId: $normalizedMemberId,
            monthKeys: $normalizedMonths,
            paymentDate: $normalizedDate,
            closeBond: filter_var($closeBond, FILTER_VALIDATE_BOOLEAN),
            excludedMemberIds: $rawExcluded,
        );
    }

    public function cacheKey(int $actorId): string
    {
        return hash('sha256', json_encode([
            'actor_id' => $actorId,
            'fund_id' => $this->fundId,
            'member_scope' => $this->memberScope,
            'member_id' => $this->memberId,
            'month_keys' => $this->monthKeys,
            'payment_date' => $this->paymentDate,
            'close_bond' => $this->closeBond,
            'excluded_member_ids' => $this->excludedMemberIds,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    public static function normalizeMonthKeys(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = [$raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $keys = [];
        foreach ($raw as $value) {
            $bounds = FundFilterOptions::parseMonthBounds(is_scalar($value) ? (string) $value : null);
            if ($bounds !== null) {
                $keys[$bounds['month_key']] = true;
            }
        }

        $sorted = array_keys($keys);
        sort($sorted, SORT_STRING);

        return array_values($sorted);
    }

    /**
     * @return list<int>
     */
    public static function normalizePositiveIntList(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : array_filter(explode(',', $raw), static fn (string $v): bool => trim($v) !== '');
        }

        if (! is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) {
                $intVal = (int) $value;
                if ($intVal > 0) {
                    $ids[$intVal] = true;
                }
            }
        }

        $sorted = array_keys($ids);
        sort($sorted, SORT_NUMERIC);

        return array_values($sorted);
    }

    /**
     * @return list<int>
     */
    private static function normalizeRawExcludedIds(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
                    'excluded_member_ids' => __('funds.rosca_fund_payments.bulk_payment.validation.excluded_member_out_of_scope'),
                ]);
            }
            $raw = $decoded;
        }

        if (! is_array($raw)) {
            throw ValidationException::withMessages([
                'excluded_member_ids' => __('funds.rosca_fund_payments.bulk_payment.validation.excluded_member_out_of_scope'),
            ]);
        }

        $ids = [];
        foreach ($raw as $value) {
            if (! (is_int($value) || (is_string($value) && ctype_digit(trim($value)))) || (int) $value <= 0) {
                throw ValidationException::withMessages([
                    'excluded_member_ids' => __('funds.rosca_fund_payments.bulk_payment.validation.excluded_member_out_of_scope'),
                ]);
            }
            $ids[(int) $value] = true;
        }

        $sorted = array_keys($ids);
        sort($sorted, SORT_NUMERIC);

        return array_values($sorted);
    }

    private static function normalizeDateString(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            return ($value instanceof DateTimeInterface
                ? Carbon::instance($value)
                : Carbon::parse((string) $value))->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
