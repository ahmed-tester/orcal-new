<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\FinancialPaymentMethod;
use Illuminate\Validation\ValidationException;

final readonly class PayrollCollectionChoice
{
    /**
     * @param  array{company: int, month: string, record: int, cents: int, note: ?string}  $context
     */
    public function __construct(
        public PayrollCollectionChoiceType $type,
        public string $key,
        public array $context,
        public ?string $paymentMethod = null,
        public ?int $payrollRecordId = null,
        public ?int $amountHalalas = null,
        public ?int $payrollAvailableHalalas = null,
    ) {}

    public static function parseAmountToHalalas(mixed $raw): int
    {
        if (is_bool($raw) || is_array($raw) || is_object($raw) || $raw === null) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.invalid_amount'),
            ]);
        }

        if (is_int($raw)) {
            $normalized = (string) $raw;
        } elseif (is_float($raw)) {
            if (! is_finite($raw)) {
                throw ValidationException::withMessages([
                    'amount' => __('financial.errors.invalid_amount'),
                ]);
            }
            $normalized = rtrim(rtrim(sprintf('%.6f', $raw), '0'), '.');
        } else {
            $normalized = trim((string) $raw);
        }

        if ($normalized === '' || ! preg_match('/^\d+(?:\.(\d{1,2}))?$/', $normalized, $matches)) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.invalid_amount_precision'),
            ]);
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        $maxWholeStr = (string) intdiv(PHP_INT_MAX - 99, 100);
        $wholeTrimmed = ltrim($whole, '0');
        $wholeTrimmed = $wholeTrimmed === '' ? '0' : $wholeTrimmed;

        if (strlen($wholeTrimmed) > strlen($maxWholeStr)
            || (strlen($wholeTrimmed) === strlen($maxWholeStr) && strcmp($wholeTrimmed, $maxWholeStr) > 0)) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.invalid_amount'),
            ]);
        }

        $wholeInt = (int) $wholeTrimmed;
        $fractionInt = (int) str_pad($fraction, 2, '0', STR_PAD_RIGHT);
        $halalas = ($wholeInt * 100) + $fractionInt;

        if ($halalas <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.invalid_amount'),
            ]);
        }

        return $halalas;
    }

    public static function maxDeductionHalalas(int $collectionAvailableHalalas, int $payrollAvailableHalalas): int
    {
        return max(0, min($collectionAvailableHalalas, $payrollAvailableHalalas));
    }

    /**
     * @return array{
     *     collection_after_halalas: int,
     *     payroll_after_halalas: int,
     *     triggers_zero_cash_settlement: bool,
     * }
     */
    public static function previewAfterReservation(
        int $collectionAvailableHalalas,
        int $payrollAvailableHalalas,
        int $amountHalalas,
    ): array {
        $collectionAfter = max(0, $collectionAvailableHalalas - $amountHalalas);
        $payrollAfter = max(0, $payrollAvailableHalalas - $amountHalalas);

        return [
            'collection_after_halalas' => $collectionAfter,
            'payroll_after_halalas' => $payrollAfter,
            'triggers_zero_cash_settlement' => $amountHalalas > 0 && $payrollAfter === 0,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $rawType = $data['kind'] ?? $data['method'] ?? null;
        if (! is_string($rawType)) {
            throw ValidationException::withMessages([
                'methods' => __('financial.errors.invalid_payment_method'),
            ]);
        }

        $type = PayrollCollectionChoiceType::tryFrom($rawType);
        if (! $type instanceof PayrollCollectionChoiceType) {
            throw ValidationException::withMessages([
                'methods' => __('financial.errors.invalid_payment_method'),
            ]);
        }

        $key = trim((string) ($data['key'] ?? ''));
        $context = $data['context'] ?? null;
        if ($key === '' || ! is_array($context)) {
            PayrollSheetScope::invalidContext();
        }

        if ($type->isReceipt()) {
            if (isset($data['payroll_record_id']) && $data['payroll_record_id'] !== null && $data['payroll_record_id'] !== '') {
                PayrollSheetScope::invalidContext();
            }
            if (isset($data['amount_halalas']) && $data['amount_halalas'] !== null && $data['amount_halalas'] !== '') {
                PayrollSheetScope::invalidContext();
            }

            $method = $data['method'] ?? $type->value;
            if (! in_array($method, [FinancialPaymentMethod::CASH->value, FinancialPaymentMethod::BANK_TRANSFER->value], true)
                || $method !== $type->value) {
                throw ValidationException::withMessages([
                    'methods' => __('financial.errors.invalid_payment_method'),
                ]);
            }

            return new self(
                type: $type,
                key: $key,
                context: $context,
                paymentMethod: $method,
            );
        }

        if (isset($data['method']) && $data['method'] !== null && $data['method'] !== '' && $data['method'] !== PayrollCollectionChoiceType::SALARY_DEDUCTION->value) {
            PayrollSheetScope::invalidContext();
        }

        $rawPayrollId = $data['payroll_record_id'] ?? null;
        $payrollRecordId = is_int($rawPayrollId)
            ? $rawPayrollId
            : (is_string($rawPayrollId) && ctype_digit(trim($rawPayrollId)) ? (int) trim($rawPayrollId) : 0);
        $amountHalalas = isset($data['amount_halalas']) && is_int($data['amount_halalas'])
            ? $data['amount_halalas']
            : (isset($data['amount_halalas']) && is_string($data['amount_halalas']) && ctype_digit($data['amount_halalas'])
                ? (int) $data['amount_halalas']
                : 0);
        $payrollAvailableHalalas = isset($data['payroll_available_halalas']) && is_numeric($data['payroll_available_halalas'])
            ? (int) $data['payroll_available_halalas']
            : null;

        if ($payrollRecordId <= 0 || $amountHalalas <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('financial.errors.invalid_amount'),
            ]);
        }

        return new self(
            type: $type,
            key: $key,
            context: $context,
            paymentMethod: null,
            payrollRecordId: $payrollRecordId,
            amountHalalas: $amountHalalas,
            payrollAvailableHalalas: $payrollAvailableHalalas,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->type->isReceipt()) {
            return [
                'method' => $this->paymentMethod,
                'key' => $this->key,
                'context' => $this->context,
            ];
        }

        return [
            'kind' => $this->type->value,
            'key' => $this->key,
            'context' => $this->context,
            'payroll_record_id' => $this->payrollRecordId,
            'amount_halalas' => $this->amountHalalas,
            'payroll_available_halalas' => $this->payrollAvailableHalalas,
        ];
    }

    public function amountDecimal(): float
    {
        if ($this->amountHalalas !== null) {
            return $this->amountHalalas / 100;
        }

        return ((int) ($this->context['cents'] ?? 0)) / 100;
    }
}
