<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\FinancialPaymentMethod;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Services\Financial\FinancialReceiptService;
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

        return $receipts->isNotEmpty() && $receipts->every(fn (FinancialReceipt $receipt) =>
            (int) $receipt->company_id === (int) $record->company_id && $receipt->isRejectedPayrollBankTransfer());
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

    /** @return array<int, array{method: string, key: string, context: array}> */
    public static function choices(array $rows, array $methods, string $previewId): array
    {
        if (count($rows) !== count($methods) || array_diff_key($rows, $methods)) {
            PayrollSheetScope::invalidContext();
        }

        $choices = [];
        foreach ($rows as $id => $row) {
            $method = $methods[$id];
            self::assertMethod($method);
            $retry = $row['retry'];
            $choices[$id] = [
                'method' => $method,
                'key' => ($retry['method'] ?? null) === $method ? $retry['key'] : 'sheet:'.$previewId.':collection:'.$id,
                'context' => $row['context'],
            ];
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
            $choice = $choices[$id] ?? [];
            if (($choice['context'] ?? null) !== $row['context'] || empty($choice['key'])) {
                PayrollSheetScope::invalidContext();
            }
            self::assertMethod($choice['method'] ?? null);
        }

        return array_filter($rows, fn (array $row): bool => isset($choices[$row['employee_id']]));
    }

    private static function assertMethod(mixed $method): void
    {
        if (! in_array($method, [FinancialPaymentMethod::CASH->value, FinancialPaymentMethod::BANK_TRANSFER->value], true)) {
            throw ValidationException::withMessages(['methods' => __('financial.errors.invalid_payment_method')]);
        }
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
