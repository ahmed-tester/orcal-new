<?php

namespace App\Services\Payroll\Sheet;

use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\PayrollCollectionDeductionService;
use App\Services\Payroll\PayrollCollectionResult;
use App\Services\Payroll\PayrollRecordFinancialService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PayrollCollectionPreview
{
    public static function onlyRejectedTransfers(PayrollRecord $record): bool
    {
        if (! $record->isCollection() || ! empty($record->metadata['linked_payroll_deductions'])
            || ! empty($record->metadata['salary_deduction_allocations'])) {
            return false;
        }

        $receipts = $record->financialReceipts;

        return $receipts->isNotEmpty() && $receipts->every(fn (FinancialReceipt $receipt) => (int) $receipt->company_id === (int) $record->company_id && $receipt->isRejectedPayrollBankTransfer());
    }

    public static function rows(array $rows, array $checked, array $notes, array $retries): array
    {
        $selected = [];
        foreach ($rows as $row) {
            $id = (int) $row['employee_id'];
            if (empty($checked[$id])) {
                continue;
            }

            if (! $row['can_select_for_action'] || ($row['is_protected'] && empty($row['can_recollect'])) || $row['operation_type'] !== 'collection'
                || $row['available_for_action'] <= 0 || isset($selected[$id])) {
                return [];
            }

            $context = [
                'company' => (int) $row['company_id'],
                'month' => $row['payroll_month'],
                'record' => (int) $row['existing_id'],
                'cents' => (int) round($row['available_for_action'] * 100),
                'note' => PayrollSheetRowStateService::normalizeNote($notes[$id] ?? null),
            ];
            $retry = $retries[$id] ?? null;
            $selected[$id] = [
                'name' => $row['name'],
                'company_name' => $row['company_name'],
                'context' => $context,
                'retry' => ($retry['context'] ?? null) === $context ? $retry : null,
            ];
        }

        return count($selected) === count(array_filter($checked)) ? $selected : [];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>|null  $payrollOptions
     * @param  list<PayrollCollectionChoiceType>|null  $allowedTypes
     * @return array<int, array<string, mixed>>
     */
    public static function choices(
        array $rows,
        array $methods,
        string $previewId,
        ?array $payrollOptions = null,
        ?array $allowedTypes = null,
    ): array {
        if (count($rows) !== count($methods) || array_diff_key($rows, $methods)) {
            PayrollSheetScope::invalidContext();
        }

        $choices = [];
        foreach ($rows as $id => $row) {
            $selection = $methods[$id];
            $retry = is_array($row['retry'] ?? null) ? $row['retry'] : null;

            if (is_string($selection)) {
                $type = PayrollCollectionChoiceType::tryFrom($selection);
                if (! $type instanceof PayrollCollectionChoiceType || ! $type->isReceipt()
                    || ($allowedTypes !== null && ! in_array($type, $allowedTypes, true))) {
                    throw ValidationException::withMessages(['methods' => __('financial.errors.invalid_payment_method')]);
                }

                $key = (($retry['kind'] ?? $retry['method'] ?? null) === $type->value && ! empty($retry['key']))
                    ? (string) $retry['key']
                    : 'sheet:'.$previewId.':collection:'.$id;

                $choices[$id] = (new PayrollCollectionChoice(
                    type: $type,
                    key: $key,
                    context: $row['context'],
                    paymentMethod: $type->value,
                ))->toArray();

                continue;
            }

            if (! is_array($selection)) {
                throw ValidationException::withMessages(['methods' => __('financial.errors.invalid_payment_method')]);
            }

            $rawKind = $selection['kind'] ?? $selection['method'] ?? null;
            $type = is_string($rawKind) ? PayrollCollectionChoiceType::tryFrom($rawKind) : null;
            if (! $type instanceof PayrollCollectionChoiceType
                || ($allowedTypes !== null && ! in_array($type, $allowedTypes, true))) {
                throw ValidationException::withMessages(['methods' => __('financial.errors.invalid_payment_method')]);
            }

            if ($type->isReceipt()) {
                if (isset($selection['method']) && $selection['method'] !== null && $selection['method'] !== ''
                    && $selection['method'] !== $type->value) {
                    PayrollSheetScope::invalidContext();
                }
                if (isset($selection['payroll_record_id']) && $selection['payroll_record_id'] !== null && $selection['payroll_record_id'] !== '') {
                    PayrollSheetScope::invalidContext();
                }
                if (isset($selection['amount']) && $selection['amount'] !== null && $selection['amount'] !== '') {
                    PayrollSheetScope::invalidContext();
                }
                if (isset($selection['amount_halalas']) && $selection['amount_halalas'] !== null && $selection['amount_halalas'] !== '') {
                    PayrollSheetScope::invalidContext();
                }

                $key = (($retry['kind'] ?? $retry['method'] ?? null) === $type->value && ! empty($retry['key']))
                    ? (string) $retry['key']
                    : 'sheet:'.$previewId.':collection:'.$id;

                $choices[$id] = (new PayrollCollectionChoice(
                    type: $type,
                    key: $key,
                    context: $row['context'],
                    paymentMethod: $type->value,
                ))->toArray();

                continue;
            }

            if (isset($selection['method']) && $selection['method'] !== null && $selection['method'] !== ''
                && $selection['method'] !== PayrollCollectionChoiceType::SALARY_DEDUCTION->value) {
                PayrollSheetScope::invalidContext();
            }

            $rawPayrollId = $selection['payroll_record_id'] ?? null;
            $payrollRecordId = is_int($rawPayrollId)
                ? $rawPayrollId
                : (is_string($rawPayrollId) && ctype_digit(trim($rawPayrollId)) ? (int) trim($rawPayrollId) : 0);
            if ($payrollRecordId <= 0) {
                throw ValidationException::withMessages([
                    'payroll_record_id' => __('financial.errors.payroll_record_not_found'),
                ]);
            }

            $hasAmount = array_key_exists('amount', $selection) && $selection['amount'] !== null && $selection['amount'] !== '';
            $hasHalalas = array_key_exists('amount_halalas', $selection) && $selection['amount_halalas'] !== null && $selection['amount_halalas'] !== '';
            if ($hasAmount && $hasHalalas) {
                PayrollSheetScope::invalidContext();
            }

            $amountHalalas = $hasHalalas
                ? (is_int($selection['amount_halalas']) && $selection['amount_halalas'] > 0
                    ? $selection['amount_halalas']
                    : throw ValidationException::withMessages(['amount' => __('financial.errors.invalid_amount')]))
                : PayrollCollectionChoice::parseAmountToHalalas($selection['amount'] ?? null);

            $payrollAvailableHalalas = null;
            if ($payrollOptions !== null) {
                $pairKey = $id.':'.(int) $row['context']['company'];
                $matchedOption = collect($payrollOptions[$pairKey] ?? [])
                    ->first(fn (array $opt): bool => (int) ($opt['id'] ?? 0) === $payrollRecordId);

                if (! is_array($matchedOption)) {
                    throw ValidationException::withMessages([
                        'payroll_record_id' => __('financial.errors.payroll_record_not_found'),
                    ]);
                }

                $payrollAvailableHalalas = (int) $matchedOption['available_halalas'];
                $maxHalalas = PayrollCollectionChoice::maxDeductionHalalas((int) $row['context']['cents'], $payrollAvailableHalalas);
                if ($amountHalalas > $maxHalalas) {
                    throw ValidationException::withMessages([
                        'amount' => $amountHalalas > (int) $row['context']['cents']
                            ? __('financial.errors.exceeds_available_collection')
                            : __('financial.errors.exceeds_available_payroll'),
                    ]);
                }
            }

            $isMatchingRetry = $retry !== null
                && ($retry['kind'] ?? null) === PayrollCollectionChoiceType::SALARY_DEDUCTION->value
                && (int) ($retry['payroll_record_id'] ?? 0) === $payrollRecordId
                && (int) ($retry['amount_halalas'] ?? 0) === $amountHalalas
                && ! empty($retry['key']);

            $key = $isMatchingRetry
                ? (string) $retry['key']
                : 'sheet:'.$previewId.':deduction:'.$id;

            $choices[$id] = (new PayrollCollectionChoice(
                type: $type,
                key: $key,
                context: $row['context'],
                paymentMethod: null,
                payrollRecordId: $payrollRecordId,
                amountHalalas: $amountHalalas,
                payrollAvailableHalalas: $payrollAvailableHalalas,
            ))->toArray();
        }

        return $choices;
    }

    public static function selectedRows(array $rows, array $checked, array $choices, array $notes): array
    {
        $expected = self::rows($rows, $checked, $notes, []);
        if ($expected === [] || count($expected) !== count($choices)) {
            PayrollSheetScope::invalidContext();
        }

        foreach ($expected as $id => $row) {
            $rawChoice = $choices[$id] ?? null;
            if (! is_array($rawChoice)) {
                PayrollSheetScope::invalidContext();
            }

            $choice = PayrollCollectionChoice::fromArray($rawChoice);
            if ($choice->context !== $row['context']) {
                PayrollSheetScope::invalidContext();
            }
        }

        return array_filter($rows, fn (array $row): bool => isset($choices[$row['employee_id']]));
    }

    /**
     * Unified execution entry point for a validated collection sheet choice (receipt or salary deduction).
     *
     * @param  array<string, mixed>  $choiceData
     * @return array{bucket: string, payload: array<string, mixed>}
     */
    public static function executeChoice(PayrollRecord $record, array $choiceData): array
    {
        $choice = PayrollCollectionChoice::fromArray($choiceData);

        if ($choice->type->isSalaryDeduction()) {
            $payroll = PayrollRecord::query()->find($choice->payrollRecordId);
            if (! $payroll) {
                throw ValidationException::withMessages([
                    'payroll_record_id' => __('financial.errors.payroll_record_not_found'),
                ]);
            }

            $outcome = PayrollCollectionDeductionService::execute(
                collection: $record,
                payroll: $payroll,
                amount: $choice->amountHalalas,
                requestKey: $choice->key,
                expectedContext: $choice->context,
                expectedPayrollAvailableHalalas: $choice->payrollAvailableHalalas,
            );

            return [
                'bucket' => $outcome['status'],
                'payload' => [
                    'employee_id' => (int) $record->employee_id,
                    'record_id' => (int) $record->id,
                    'payroll_record_id' => $outcome['payroll_id'],
                    'amount_halalas' => $outcome['amount_halalas'],
                    'allocation_status' => $outcome['allocation_status'],
                ],
            ];
        }

        $receipt = self::record($record, $choice->toArray());

        return [
            'bucket' => PayrollCollectionResult::classify($receipt),
            'payload' => [
                'employee_id' => (int) $record->employee_id,
                'record_id' => (int) $record->id,
                'receipt_id' => (int) $receipt->id,
            ],
        ];
    }

    public static function record(PayrollRecord $record, array $choice): FinancialReceipt
    {
        // Keep the same lock order as recordFor, from the final amount check through the receipt write.
        return DB::transaction(function () use ($record, $choice): FinancialReceipt {
            $context = $choice['context'];
            DB::table('companies')->where('id', $context['company'])->lockForUpdate()->firstOrFail();
            $locked = PayrollRecord::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isCollection() || (int) $locked->employee_id !== (int) $record->employee_id
                || (int) $locked->company_id !== $context['company']
                || $locked->payroll_month->toDateString() !== $context['month']) {
                PayrollSheetScope::invalidContext();
            }

            $payload = [
                'request_key' => $choice['key'],
                'payment_method' => $choice['method'],
                'amount' => $context['cents'] / 100,
                'notes' => $locked->notes,
            ];

            $replay = FinancialReceiptService::findVerifiedReplay(
                FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
                (int) $locked->id,
                $payload,
            );
            if ($replay) {
                return $replay;
            }

            if (PayrollSheetRowStateService::normalizeNote($locked->notes) !== $context['note']
                || $locked->hasActiveApprovalRequest()
                || ($locked->hasFinancialImpact() && ! self::onlyRejectedTransfers($locked))) {
                PayrollSheetScope::invalidContext();
            }

            $available = PayrollRecordFinancialService::collectionSummary($locked)['available_to_settle'];
            if ((int) round($available * 100) !== $context['cents'] || $context['cents'] <= 0) {
                PayrollSheetScope::invalidContext();
            }

            return FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $locked->id, $payload);
        });
    }
}
