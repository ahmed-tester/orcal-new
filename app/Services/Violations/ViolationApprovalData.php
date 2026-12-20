<?php

namespace App\Services\Violations;

use App\Enums\ViolationTransactionType;
use App\Models\Payroll\FinancialApprovalRequest;
use App\Models\Violation;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ViolationApprovalData
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param  array<int, array{violation_id: int, violation_number: ?string, remaining_halalas: int, allocated_halalas: int}>  $allocations
     * @param  array<string, mixed>|null  $receiptEvidence
     */
    public function __construct(
        public readonly int $schemaVersion,
        public readonly int $companyId,
        public readonly ViolationTransactionType $transactionType,
        public readonly string $linkType,
        public readonly string $transactionDate,
        public readonly int $amountHalalas,
        public readonly ?string $description,
        public readonly ?int $violationId,
        public readonly array $allocations,
        public readonly ?array $receiptEvidence,
        public readonly string $fingerprint,
    ) {}

    public static function toHalalas(float|int|string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromHalalas(int $halalas): float
    {
        return round($halalas / 100, 2);
    }

    /**
     * Build validated, normalized approval data from raw submission input and locked violations.
     *
     * @param  array<string, mixed>  $input
     * @param  Collection<int, Violation>  $lockedViolations
     */
    public static function fromSubmission(array $input, Collection $lockedViolations): self
    {
        $companyId = static::parseCompanyId($input);
        $transactionType = static::parseTransactionType($input['transaction_type'] ?? null);
        $linkType = static::parseLinkType($input);
        $transactionDate = Carbon::parse((string) ($input['transaction_date'] ?? now()->toDateString()))->toDateString();
        $description = static::normalizeNullableString($input['description'] ?? null);
        $amountHalalas = static::parsePositiveAmountHalalas($input['amount'] ?? 0);

        [$violationId, $allocations] = match ($linkType) {
            ViolationTransactionFormService::LINK_SINGLE => static::buildSingleAllocation($input, $lockedViolations, $companyId, $transactionType, $amountHalalas),
            ViolationTransactionFormService::LINK_MULTIPLE => [null, static::buildMultipleAllocations($input, $lockedViolations, $companyId, $transactionType, $amountHalalas)],
            default => [null, []],
        };

        $receiptEvidence = static::extractReceiptEvidence($input, $transactionType);
        $fingerprint = static::computeFingerprint(
            $companyId,
            $transactionType,
            $linkType,
            $transactionDate,
            $amountHalalas,
            $description,
            $violationId,
            $allocations,
            $receiptEvidence,
        );

        return new self(
            self::SCHEMA_VERSION,
            $companyId,
            $transactionType,
            $linkType,
            $transactionDate,
            $amountHalalas,
            $description,
            $violationId,
            $allocations,
            $receiptEvidence,
            $fingerprint,
        );
    }

    public static function fromRequest(FinancialApprovalRequest $request): self
    {
        $payload = $request->metadata['violation'] ?? null;
        if (! is_array($payload)) {
            throw ValidationException::withMessages(['request' => __('violations.transactions.errors.invalid_approval_payload')]);
        }

        $schemaVersion = (int) ($payload['schema_version'] ?? 0);
        if ($schemaVersion !== self::SCHEMA_VERSION) {
            throw ValidationException::withMessages(['request' => __('violations.transactions.errors.unsupported_approval_payload_version')]);
        }

        $transactionType = static::parseTransactionType($payload['transaction_type'] ?? null);
        $allocations = static::hydrateAllocations($payload['allocations'] ?? []);
        $companyId = (int) ($payload['company_id'] ?? 0);
        $linkType = (string) ($payload['link_type'] ?? ViolationTransactionFormService::LINK_SINGLE);
        $transactionDate = (string) ($payload['transaction_date'] ?? '');
        $amountHalalas = (int) ($payload['amount_halalas'] ?? 0);
        $description = isset($payload['description']) ? (string) $payload['description'] : null;
        $violationId = isset($payload['violation_id']) && $payload['violation_id'] !== null ? (int) $payload['violation_id'] : null;
        $receiptEvidence = is_array($payload['receipt_evidence'] ?? null) ? $payload['receipt_evidence'] : null;
        $storedFingerprint = (string) ($payload['fingerprint'] ?? '');

        $expectedFingerprint = static::computeFingerprint(
            $companyId,
            $transactionType,
            $linkType,
            $transactionDate,
            $amountHalalas,
            $description,
            $violationId,
            $allocations,
            $receiptEvidence,
        );

        if ($storedFingerprint === '' || ! hash_equals($expectedFingerprint, $storedFingerprint)) {
            throw ValidationException::withMessages(['request' => __('violations.transactions.errors.approval_payload_corrupted')]);
        }

        return new self(
            $schemaVersion,
            $companyId,
            $transactionType,
            $linkType,
            $transactionDate,
            $amountHalalas,
            $description,
            $violationId,
            $allocations,
            $receiptEvidence,
            $storedFingerprint,
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<int>
     */
    public static function extractSelectedViolationIds(array $input): array
    {
        $raw = $input['selected_violation_ids'] ?? ($input['metadata']['selected_violation_ids'] ?? []);
        if (! is_array($raw)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), fn (int $id): bool => $id > 0)));
        sort($ids);

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<int>
     */
    public static function extractAllReferencedViolationIds(array $input): array
    {
        $linkType = (string) ($input['link_type'] ?? ($input['metadata']['link_type'] ?? ViolationTransactionFormService::LINK_SINGLE));

        if ($linkType === ViolationTransactionFormService::LINK_SINGLE) {
            $id = (int) ($input['violation_id'] ?? 0);

            return $id > 0 ? [$id] : [];
        }

        return $linkType === ViolationTransactionFormService::LINK_MULTIPLE
            ? static::extractSelectedViolationIds($input)
            : [];
    }

    /**
     * @return list<int>
     */
    public function violationIds(): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(fn (array $row): int => (int) $row['violation_id'], $this->allocations),
            fn (int $id): bool => $id > 0
        )));
        sort($ids);

        return $ids;
    }

    public function amountDecimal(): float
    {
        return static::fromHalalas($this->amountHalalas);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'company_id' => $this->companyId,
            'transaction_type' => $this->transactionType->value,
            'link_type' => $this->linkType,
            'transaction_date' => $this->transactionDate,
            'amount_halalas' => $this->amountHalalas,
            'amount' => number_format($this->amountDecimal(), 2, '.', ''),
            'description' => $this->description,
            'violation_id' => $this->violationId,
            'allocations' => $this->allocations,
            'receipt_evidence' => $this->receiptEvidence,
            'fingerprint' => $this->fingerprint,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Collection<int, Violation>  $lockedViolations
     * @return array{0: int, 1: array<int, array{violation_id: int, violation_number: ?string, remaining_halalas: int, allocated_halalas: int}>}
     */
    protected static function buildSingleAllocation(
        array $input,
        Collection $lockedViolations,
        int $companyId,
        ViolationTransactionType $transactionType,
        int $amountHalalas,
    ): array {
        $violationId = (int) ($input['violation_id'] ?? 0);
        $violation = $lockedViolations->get($violationId);
        if (! $violation) {
            throw ValidationException::withMessages(['violation_id' => __('violations.transactions.errors.violation_not_found')]);
        }

        if ((int) $violation->company_id !== $companyId) {
            throw ValidationException::withMessages(['violation_id' => __('violations.transactions.errors.violation_company_mismatch')]);
        }

        $remainingHalalas = static::toHalalas($violation->remaining_amount);
        if ($transactionType === ViolationTransactionType::OUTGOING && ($remainingHalalas <= 0 || $amountHalalas > $remainingHalalas)) {
            throw ValidationException::withMessages([
                'amount' => __('violations.transactions.errors.exceeds_violation_remaining', [
                    'amount' => number_format(static::fromHalalas($remainingHalalas), 2),
                ]),
            ]);
        }

        return [
            $violationId,
            [[
                'violation_id' => (int) $violation->id,
                'violation_number' => $violation->violation_number,
                'remaining_halalas' => $remainingHalalas,
                'allocated_halalas' => $transactionType === ViolationTransactionType::OUTGOING ? $amountHalalas : 0,
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Collection<int, Violation>  $lockedViolations
     * @return array<int, array{violation_id: int, violation_number: ?string, remaining_halalas: int, allocated_halalas: int}>
     */
    protected static function buildMultipleAllocations(
        array $input,
        Collection $lockedViolations,
        int $companyId,
        ViolationTransactionType $transactionType,
        int $amountHalalas,
    ): array {
        $selectedIds = static::extractSelectedViolationIds($input);
        if ($selectedIds === []) {
            throw ValidationException::withMessages(['selected_violation_ids' => __('violations.transactions.errors.violations_required')]);
        }

        $allocations = [];
        $expectedTotalHalalas = 0;

        foreach ($selectedIds as $id) {
            $violation = $lockedViolations->get($id);
            if (! $violation) {
                throw ValidationException::withMessages(['selected_violation_ids' => __('violations.transactions.errors.violation_not_found')]);
            }
            if ((int) $violation->company_id !== $companyId) {
                throw ValidationException::withMessages(['selected_violation_ids' => __('violations.transactions.errors.violation_company_mismatch')]);
            }

            $remainingHalalas = static::toHalalas($violation->remaining_amount);
            $allocatableHalalas = min(static::toHalalas($violation->violation_amount), max(0, $remainingHalalas));

            if ($transactionType === ViolationTransactionType::OUTGOING && $allocatableHalalas <= 0) {
                throw ValidationException::withMessages(['selected_violation_ids' => __('violations.transactions.errors.violation_already_settled')]);
            }

            $expectedTotalHalalas += $allocatableHalalas;
            $allocations[] = [
                'violation_id' => (int) $violation->id,
                'violation_number' => $violation->violation_number,
                'remaining_halalas' => $remainingHalalas,
                'allocated_halalas' => $transactionType === ViolationTransactionType::OUTGOING ? $allocatableHalalas : 0,
            ];
        }

        if ($transactionType === ViolationTransactionType::OUTGOING
            && ($expectedTotalHalalas <= 0 || abs($amountHalalas - $expectedTotalHalalas) > 1)) {
            throw ValidationException::withMessages([
                'amount' => __('violations.transactions.errors.multiple_amount_mismatch', [
                    'expected' => number_format(static::fromHalalas($expectedTotalHalalas), 2),
                ]),
            ]);
        }

        return $allocations;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected static function parseCompanyId(array $input): int
    {
        $companyId = (int) ($input['company_id'] ?? 0);
        if ($companyId <= 0) {
            throw ValidationException::withMessages(['company_id' => __('violations.transactions.errors.company_required')]);
        }

        return $companyId;
    }

    protected static function parseTransactionType(mixed $raw): ViolationTransactionType
    {
        $type = $raw instanceof ViolationTransactionType
            ? $raw
            : ViolationTransactionType::tryFrom((string) $raw);

        if (! $type instanceof ViolationTransactionType) {
            throw ValidationException::withMessages(['transaction_type' => __('violations.transactions.errors.invalid_transaction_type')]);
        }

        return $type;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    protected static function parseLinkType(array $input): string
    {
        $linkType = (string) ($input['link_type'] ?? ($input['metadata']['link_type'] ?? ViolationTransactionFormService::LINK_SINGLE));
        if (! in_array($linkType, [
            ViolationTransactionFormService::LINK_SINGLE,
            ViolationTransactionFormService::LINK_MULTIPLE,
            ViolationTransactionFormService::LINK_UNLINKED,
        ], true)) {
            throw ValidationException::withMessages(['link_type' => __('violations.transactions.errors.invalid_link_type')]);
        }

        return $linkType;
    }

    protected static function parsePositiveAmountHalalas(mixed $amount): int
    {
        $halalas = static::toHalalas($amount);
        if ($halalas <= 0) {
            throw ValidationException::withMessages(['amount' => __('financial.errors.invalid_amount')]);
        }

        return $halalas;
    }

    protected static function normalizeNullableString(mixed $value): ?string
    {
        $trimmed = $value !== null ? trim((string) $value) : '';

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return array<int, array{violation_id: int, violation_number: ?string, remaining_halalas: int, allocated_halalas: int}>
     */
    protected static function hydrateAllocations(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_map(fn (array $row): array => [
            'violation_id' => (int) ($row['violation_id'] ?? 0),
            'violation_number' => isset($row['violation_number']) ? (string) $row['violation_number'] : null,
            'remaining_halalas' => (int) ($row['remaining_halalas'] ?? 0),
            'allocated_halalas' => (int) ($row['allocated_halalas'] ?? 0),
        ], $raw));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null
     */
    protected static function extractReceiptEvidence(array $input, ViolationTransactionType $transactionType): ?array
    {
        if ($transactionType !== ViolationTransactionType::INCOMING || ! is_array($input['receipt_evidence'] ?? null)) {
            return null;
        }

        $raw = $input['receipt_evidence'];
        $receivedCash = (bool) ($raw['received_cash'] ?? false);
        $collectorUserId = isset($raw['collector_user_id']) && $raw['collector_user_id'] !== '' ? (int) $raw['collector_user_id'] : null;
        $collectorName = static::normalizeNullableString($raw['collector_name'] ?? null);
        $receivedAt = static::normalizeNullableString($raw['received_at'] ?? null);
        $proofPath = static::normalizeNullableString($raw['proof_path'] ?? null);
        $referenceNumber = static::normalizeNullableString($raw['reference_number'] ?? null);

        if (! $receivedCash && $collectorUserId === null && ! $proofPath && ! $referenceNumber) {
            return null;
        }

        return [
            'received_cash' => $receivedCash,
            'collector_user_id' => $collectorUserId,
            'collector_name' => $collectorName,
            'received_at' => $receivedAt ? Carbon::parse($receivedAt)->toDateTimeString() : null,
            'proof_path' => $proofPath,
            'reference_number' => $referenceNumber,
        ];
    }

    /**
     * @param  array<int, array{violation_id: int, violation_number: ?string, remaining_halalas: int, allocated_halalas: int}>  $allocations
     * @param  array<string, mixed>|null  $receiptEvidence
     */
    protected static function computeFingerprint(
        int $companyId,
        ViolationTransactionType $transactionType,
        string $linkType,
        string $transactionDate,
        int $amountHalalas,
        ?string $description,
        ?int $violationId,
        array $allocations,
        ?array $receiptEvidence,
    ): string {
        $normalizedAllocations = $allocations;
        usort($normalizedAllocations, fn (array $a, array $b): int => $a['violation_id'] <=> $b['violation_id']);

        return hash('sha256', json_encode([
            'schema_version' => self::SCHEMA_VERSION,
            'company_id' => $companyId,
            'transaction_type' => $transactionType->value,
            'link_type' => $linkType,
            'transaction_date' => $transactionDate,
            'amount_halalas' => $amountHalalas,
            'description' => $description,
            'violation_id' => $violationId,
            'allocations' => $normalizedAllocations,
            'receipt_evidence' => $receiptEvidence,
        ], JSON_THROW_ON_ERROR));
    }
}
