<?php

namespace App\Services\Installments;

use App\Enums\InstallmentPaymentSource;
use App\Models\Employee;
use App\Models\Installment;
use App\Models\InstallmentSchedule;
use App\Models\Payroll\FinancialApprovalRequest;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class InstallmentApprovalData
{
    public const SCHEMA_VERSION = 1;

    public const OPERATION_ADVANCE_DISBURSEMENT = 'advance_disbursement';

    public const OPERATION_REPAYMENT = 'repayment';

    public const PAYMENT_METHOD_CASH = 'cash';

    public const DIRECT_CASH = 'direct_treasury_v1';

    public function isDirectCash(): bool
    {
        return $this->isRepayment() && $this->isCash() && ($this->details['cash_flow'] ?? null) === self::DIRECT_CASH;
    }

    public static function isDirectRequest(FinancialApprovalRequest $request): bool
    {
        return $request->isInstallment() && ($request->metadata['installment']['details']['cash_flow'] ?? null) === self::DIRECT_CASH;
    }

    public const PAYMENT_METHOD_BANK = 'bank';

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly int $schemaVersion,
        public readonly string $operationType,
        public readonly int $companyId,
        public readonly string $beneficiaryType,
        public readonly ?int $employeeId,
        public readonly string $beneficiaryName,
        public readonly int $amountHalalas,
        public readonly string $paymentMethod,
        public readonly string $transactionDate,
        public readonly ?string $description,
        public readonly ?int $installmentId,
        public readonly ?int $installmentScheduleId,
        public readonly array $details,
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
     * Normalize bank reference while preserving meaningful leading zeros.
     */
    public static function normalizeBankReference(?string $reference): ?string
    {
        if ($reference === null) {
            return null;
        }

        $normalized = preg_replace('/\s+/u', ' ', trim($reference));
        if ($normalized === null || $normalized === '') {
            return null;
        }

        return mb_strtoupper($normalized, 'UTF-8');
    }

    /**
     * Split total halalas evenly across months, placing any rounding difference on the final installment.
     *
     * @return list<int>
     */
    public static function buildScheduleAmountsHalalas(int $totalHalalas, int $monthsCount): array
    {
        $months = max(1, $monthsCount);
        $base = intdiv($totalHalalas, $months);
        $remainder = $totalHalalas - ($base * $months);

        $amounts = array_fill(0, $months, $base);
        $amounts[$months - 1] += $remainder;

        return $amounts;
    }

    /**
     * Build validated data for a new advance disbursement request.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromAdvanceSubmission(array $input, ?Employee $employee = null): self
    {
        $downPaymentHalalas = static::toHalalas($input['down_payment'] ?? 0);
        if ($downPaymentHalalas !== 0) {
            throw ValidationException::withMessages([
                'down_payment' => __('finance.installments.approval.errors.new_advance_down_payment_forbidden'),
            ]);
        }

        $amountHalalas = static::parsePositiveAmountHalalas($input['total_amount'] ?? ($input['amount'] ?? 0));
        $monthsCount = (int) ($input['months_count'] ?? 1);
        if ($monthsCount < 1) {
            throw ValidationException::withMessages([
                'months_count' => __('finance.installments.approval.errors.invalid_months_count'),
            ]);
        }

        $beneficiaryType = (string) ($input['beneficiary_type'] ?? 'internal');
        if (! in_array($beneficiaryType, ['internal', 'external'], true)) {
            throw ValidationException::withMessages([
                'beneficiary_type' => __('finance.installments.approval.errors.invalid_beneficiary_type'),
            ]);
        }

        $companyId = (int) ($input['company_id'] ?? 0);
        $employeeId = null;
        $beneficiaryName = '';
        $externalData = [];

        if ($beneficiaryType === 'internal') {
            if (! $employee) {
                throw ValidationException::withMessages([
                    'employee_id' => __('finance.installments.approval.errors.employee_required'),
                ]);
            }

            $employeeId = (int) $employee->id;
            $empCompanyId = (int) ($employee->company_id ?? 0);
            if ($empCompanyId <= 0) {
                throw ValidationException::withMessages([
                    'company_id' => __('finance.installments.approval.errors.company_required'),
                ]);
            }

            if ($companyId > 0 && $companyId !== $empCompanyId) {
                throw ValidationException::withMessages([
                    'company_id' => __('finance.installments.approval.errors.employee_company_mismatch'),
                ]);
            }

            $companyId = $empCompanyId;
            $beneficiaryName = (string) ($employee->user?->name ?? ('#'.$employee->id));
        } else {
            if ($companyId <= 0) {
                throw ValidationException::withMessages([
                    'company_id' => __('finance.installments.approval.errors.external_company_required'),
                ]);
            }

            $externalName = static::normalizeNullableString($input['external_name'] ?? null);
            $externalNationalId = static::normalizeNullableString($input['external_national_id'] ?? null);
            $externalPhone = static::normalizeNullableString($input['external_phone'] ?? null);

            if (! $externalName || ! $externalNationalId || ! $externalPhone) {
                throw ValidationException::withMessages([
                    'external_name' => __('finance.installments.approval.errors.external_identity_required'),
                ]);
            }

            $beneficiaryName = $externalName;
            $externalData = [
                'external_name' => $externalName,
                'external_national_id' => $externalNationalId,
                'external_phone' => $externalPhone,
                'external_email' => static::normalizeNullableString($input['external_email'] ?? null),
                'external_address' => static::normalizeNullableString($input['external_address'] ?? null),
            ];
        }

        $paymentMethod = static::parsePaymentMethod($input['payment_method'] ?? ($input['payment_source'] ?? self::PAYMENT_METHOD_CASH));
        $transactionDate = static::parseDateString($input['installment_date'] ?? ($input['transaction_date'] ?? now()->toDateString()));
        $startDueDate = static::parseDateString($input['start_due_date'] ?? $transactionDate);
        $finalDueDate = ! empty($input['final_due_date']) ? static::parseDateString($input['final_due_date']) : null;
        $description = static::normalizeNullableString($input['description'] ?? null);

        $referenceNumber = static::normalizeBankReference($input['reference_number'] ?? null);
        $destinationReference = static::normalizeNullableString($input['destination_reference'] ?? null);
        $proofPath = static::normalizeNullableString($input['proof_path'] ?? null);

        if ($paymentMethod === self::PAYMENT_METHOD_BANK && (! $referenceNumber || ! $destinationReference || ! $proofPath)) {
            throw ValidationException::withMessages([
                'reference_number' => __('finance.installments.approval.errors.bank_evidence_required'),
            ]);
        }

        $scheduleAmounts = static::buildScheduleAmountsHalalas($amountHalalas, $monthsCount);

        $details = [
            'transaction_type' => 'advance',
            'snapshot_branch_id' => $employee?->branch_id ? (int) $employee->branch_id : null,
            'installment_type_id' => ! empty($input['installment_type_id']) ? (int) $input['installment_type_id'] : null,
            'guarantor_id' => ! empty($input['guarantor_id']) ? (int) $input['guarantor_id'] : null,
            'months_count' => $monthsCount,
            'monthly_amount_halalas' => $scheduleAmounts[0],
            'start_due_date' => $startDueDate,
            'final_due_date' => $finalDueDate,
            'notify_employee_id' => ! empty($input['notify_employee_id']) ? (int) $input['notify_employee_id'] : null,
            'notification_notes' => static::normalizeNullableString($input['notification_notes'] ?? null),
            'external' => $externalData,
            'reference_number' => $referenceNumber,
            'destination_reference' => $destinationReference,
            'proof_path' => $proofPath,
        ];

        $fingerprint = static::computeFingerprint(
            self::OPERATION_ADVANCE_DISBURSEMENT,
            $companyId,
            $beneficiaryType,
            $employeeId,
            $amountHalalas,
            $paymentMethod,
            $transactionDate,
            $description,
            null,
            null,
            $details,
        );

        return new self(
            self::SCHEMA_VERSION,
            self::OPERATION_ADVANCE_DISBURSEMENT,
            $companyId,
            $beneficiaryType,
            $employeeId,
            $beneficiaryName,
            $amountHalalas,
            $paymentMethod,
            $transactionDate,
            $description,
            null,
            null,
            $details,
            $fingerprint,
        );
    }

    /**
     * Build validated data for a repayment request against an existing installment contract.
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromRepaymentSubmission(
        array $input,
        Installment $installment,
        ?InstallmentSchedule $schedule,
        int $contractRemainingHalalas,
        ?int $scheduleRemainingHalalas,
        bool $legacyCash = false,
    ): self {
        $rawSource = $input['payment_source'] ?? ($input['payment_method'] ?? self::PAYMENT_METHOD_CASH);
        $sourceValue = $rawSource instanceof InstallmentPaymentSource ? $rawSource->value : (string) $rawSource;

        if ($sourceValue === InstallmentPaymentSource::PAYROLL_DEDUCTION->value || ! empty($input['payroll_record_id'])) {
            throw ValidationException::withMessages([
                'payment_source' => __('finance.installments.approval.errors.payroll_deduction_disabled'),
            ]);
        }

        $companyId = (int) ($installment->company_id ?? 0);
        if ($companyId <= 0) {
            throw ValidationException::withMessages([
                'company_id' => __('finance.installments.approval.errors.legacy_contract_missing_company'),
            ]);
        }

        if (! empty($input['company_id']) && (int) $input['company_id'] !== $companyId) {
            throw ValidationException::withMessages([
                'company_id' => __('finance.installments.approval.errors.repayment_company_override_forbidden'),
            ]);
        }

        $amountHalalas = static::parsePositiveAmountHalalas($input['amount'] ?? 0);
        $paymentMethod = static::parsePaymentMethod($sourceValue);
        $transactionDate = static::parseDateString($input['payment_date'] ?? ($input['transaction_date'] ?? now()->toDateString()));
        $description = static::normalizeNullableString($input['description'] ?? null);

        $direct = $paymentMethod === self::PAYMENT_METHOD_CASH && ! $legacyCash;
        $collectorEmployeeId = ! $direct && ! empty($input['collector_employee_id']) ? (int) $input['collector_employee_id'] : null;
        $payerName = static::normalizeNullableString($input['payer_name'] ?? null) ?? $installment->beneficiary_name;
        $receivedAt = $direct ? null : (! empty($input['received_at'])
            ? Carbon::parse((string) $input['received_at'])->toDateTimeString()
            : now()->toDateTimeString());

        $referenceNumber = static::normalizeBankReference($input['reference_number'] ?? null);
        $destinationType = static::normalizeNullableString($input['destination_type'] ?? null);
        $destinationReference = static::normalizeNullableString($input['destination_reference'] ?? null);
        $proofPath = static::normalizeNullableString($input['proof_path'] ?? null);

        if ($paymentMethod === self::PAYMENT_METHOD_CASH) {
            if (! $direct && ! $collectorEmployeeId) {
                throw ValidationException::withMessages([
                    'collector_employee_id' => __('financial.errors.collector_required'),
                ]);
            }
            if (! $payerName) {
                throw ValidationException::withMessages([
                    'payer_name' => __('financial.errors.payer_required'),
                ]);
            }
        } else {
            if (! $referenceNumber || ! $destinationType || ! $destinationReference || ! $proofPath) {
                throw ValidationException::withMessages([
                    'reference_number' => __('finance.installments.approval.errors.bank_evidence_required'),
                ]);
            }
        }

        $beneficiaryType = $installment->beneficiary_type ?: ($installment->external_name ? 'external' : 'internal');
        $employeeId = $installment->employee_id ? (int) $installment->employee_id : null;
        $beneficiaryName = $installment->beneficiary_name;

        $details = [
            'installment_number' => $installment->installment_number,
            'payment_type' => $installment->transaction_type ?? 'installment',
            'schedule_order' => $schedule?->installment_order,
            'schedule_due_date' => $schedule?->due_date?->toDateString(),
            'snapshot_remaining_halalas' => $contractRemainingHalalas,
            'snapshot_schedule_remaining_halalas' => $scheduleRemainingHalalas,
            'collector_employee_id' => $collectorEmployeeId,
            'payer_name' => $payerName,
            'received_at' => $receivedAt,
            'reference_number' => $referenceNumber,
            'destination_type' => $destinationType,
            'destination_reference' => $destinationReference,
            'proof_path' => $proofPath,
        ];
        if ($direct) {
            $details = [
                'cash_flow' => self::DIRECT_CASH,
                'payer_name' => $payerName,
                'installment_number' => $installment->installment_number,
                'payment_type' => $installment->transaction_type ?? 'installment',
                'schedule_order' => $schedule?->installment_order,
                'schedule_due_date' => $schedule?->due_date?->toDateString(),
                'snapshot_remaining_halalas' => $contractRemainingHalalas,
                'snapshot_schedule_remaining_halalas' => $scheduleRemainingHalalas,
            ];
        }

        $fingerprint = static::computeFingerprint(
            self::OPERATION_REPAYMENT,
            $companyId,
            $beneficiaryType,
            $employeeId,
            $amountHalalas,
            $paymentMethod,
            $transactionDate,
            $description,
            (int) $installment->id,
            $schedule ? (int) $schedule->id : null,
            $details,
        );

        return new self(
            self::SCHEMA_VERSION,
            self::OPERATION_REPAYMENT,
            $companyId,
            $beneficiaryType,
            $employeeId,
            $beneficiaryName,
            $amountHalalas,
            $paymentMethod,
            $transactionDate,
            $description,
            (int) $installment->id,
            $schedule ? (int) $schedule->id : null,
            $details,
            $fingerprint,
        );
    }

    public static function fromRequest(FinancialApprovalRequest $request): self
    {
        $payload = $request->metadata['installment'] ?? null;
        if (! is_array($payload)) {
            throw ValidationException::withMessages([
                'request' => __('finance.installments.approval.errors.invalid_payload'),
            ]);
        }

        $schemaVersion = (int) ($payload['schema_version'] ?? 0);
        if ($schemaVersion !== self::SCHEMA_VERSION) {
            throw ValidationException::withMessages([
                'request' => __('finance.installments.approval.errors.invalid_payload'),
            ]);
        }

        $operationType = (string) ($payload['operation_type'] ?? '');
        if (! in_array($operationType, [self::OPERATION_ADVANCE_DISBURSEMENT, self::OPERATION_REPAYMENT], true)) {
            throw ValidationException::withMessages([
                'request' => __('finance.installments.approval.errors.invalid_payload'),
            ]);
        }

        $companyId = (int) ($payload['company_id'] ?? 0);
        $beneficiaryType = (string) ($payload['beneficiary_type'] ?? 'internal');
        $employeeId = isset($payload['employee_id']) && $payload['employee_id'] !== null ? (int) $payload['employee_id'] : null;
        $beneficiaryName = (string) ($payload['beneficiary_name'] ?? '');
        $amountHalalas = (int) ($payload['amount_halalas'] ?? 0);
        $paymentMethod = (string) ($payload['payment_method'] ?? self::PAYMENT_METHOD_CASH);
        $transactionDate = (string) ($payload['transaction_date'] ?? '');
        $description = isset($payload['description']) ? (string) $payload['description'] : null;
        $installmentId = isset($payload['installment_id']) && $payload['installment_id'] !== null ? (int) $payload['installment_id'] : null;
        $installmentScheduleId = isset($payload['installment_schedule_id']) && $payload['installment_schedule_id'] !== null ? (int) $payload['installment_schedule_id'] : null;
        $details = is_array($payload['details'] ?? null) ? $payload['details'] : [];
        if (array_key_exists('cash_flow', $details)
            && ($details['cash_flow'] !== self::DIRECT_CASH || $operationType !== self::OPERATION_REPAYMENT || $paymentMethod !== self::PAYMENT_METHOD_CASH)) {
            throw ValidationException::withMessages(['request' => __('direct_cash.invalid')]);
        }
        $storedFingerprint = (string) ($payload['fingerprint'] ?? '');

        $expectedFingerprint = static::computeFingerprint(
            $operationType,
            $companyId,
            $beneficiaryType,
            $employeeId,
            $amountHalalas,
            $paymentMethod,
            $transactionDate,
            $description,
            $installmentId,
            $installmentScheduleId,
            $details,
        );

        if ($storedFingerprint === '' || ! hash_equals($expectedFingerprint, $storedFingerprint)) {
            throw ValidationException::withMessages([
                'request' => __('finance.installments.approval.errors.payload_corrupted'),
            ]);
        }

        return new self(
            $schemaVersion,
            $operationType,
            $companyId,
            $beneficiaryType,
            $employeeId,
            $beneficiaryName,
            $amountHalalas,
            $paymentMethod,
            $transactionDate,
            $description,
            $installmentId,
            $installmentScheduleId,
            $details,
            $storedFingerprint,
        );
    }

    public function isAdvanceDisbursement(): bool
    {
        return $this->operationType === self::OPERATION_ADVANCE_DISBURSEMENT;
    }

    public function isRepayment(): bool
    {
        return $this->operationType === self::OPERATION_REPAYMENT;
    }

    public function isCash(): bool
    {
        return $this->paymentMethod === self::PAYMENT_METHOD_CASH;
    }

    public function isBank(): bool
    {
        return $this->paymentMethod === self::PAYMENT_METHOD_BANK;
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
            'operation_type' => $this->operationType,
            'company_id' => $this->companyId,
            'beneficiary_type' => $this->beneficiaryType,
            'employee_id' => $this->employeeId,
            'beneficiary_name' => $this->beneficiaryName,
            'amount_halalas' => $this->amountHalalas,
            'amount' => number_format($this->amountDecimal(), 2, '.', ''),
            'payment_method' => $this->paymentMethod,
            'transaction_date' => $this->transactionDate,
            'description' => $this->description,
            'installment_id' => $this->installmentId,
            'installment_schedule_id' => $this->installmentScheduleId,
            'details' => $this->details,
            'fingerprint' => $this->fingerprint,
        ];
    }

    protected static function parsePaymentMethod(mixed $raw): string
    {
        $val = $raw instanceof InstallmentPaymentSource ? $raw->value : strtolower(trim((string) $raw));
        if ($val === 'bank_transfer') {
            $val = self::PAYMENT_METHOD_BANK;
        }

        if ($val === InstallmentPaymentSource::PAYROLL_DEDUCTION->value) {
            throw ValidationException::withMessages([
                'payment_source' => __('finance.installments.approval.errors.payroll_deduction_disabled'),
            ]);
        }

        if (! in_array($val, [self::PAYMENT_METHOD_CASH, self::PAYMENT_METHOD_BANK], true)) {
            throw ValidationException::withMessages([
                'payment_method' => __('financial.errors.invalid_payment_method'),
            ]);
        }

        return $val;
    }

    protected static function parsePositiveAmountHalalas(mixed $amount): int
    {
        $halalas = static::toHalalas($amount);
        if ($halalas <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.invalid_amount'),
            ]);
        }

        return $halalas;
    }

    protected static function parseDateString(mixed $raw): string
    {
        try {
            return Carbon::parse((string) $raw)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'date' => __('finance.installments.approval.errors.invalid_date'),
            ]);
        }
    }

    protected static function normalizeNullableString(mixed $value): ?string
    {
        $trimmed = $value !== null ? trim((string) $value) : '';

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    protected static function computeFingerprint(
        string $operationType,
        int $companyId,
        string $beneficiaryType,
        ?int $employeeId,
        int $amountHalalas,
        string $paymentMethod,
        string $transactionDate,
        ?string $description,
        ?int $installmentId,
        ?int $installmentScheduleId,
        array $details,
    ): string {
        // MySQL JSON can reorder object keys. Preserve the old payload format for existing flows.
        if (($details['cash_flow'] ?? null) === self::DIRECT_CASH) {
            ksort($details);
        }

        return hash('sha256', json_encode([
            'schema_version' => self::SCHEMA_VERSION,
            'operation_type' => $operationType,
            'company_id' => $companyId,
            'beneficiary_type' => $beneficiaryType,
            'employee_id' => $employeeId,
            'amount_halalas' => $amountHalalas,
            'payment_method' => $paymentMethod,
            'transaction_date' => $transactionDate,
            'description' => $description,
            'installment_id' => $installmentId,
            'installment_schedule_id' => $installmentScheduleId,
            'details' => $details,
        ], JSON_THROW_ON_ERROR));
    }
}
