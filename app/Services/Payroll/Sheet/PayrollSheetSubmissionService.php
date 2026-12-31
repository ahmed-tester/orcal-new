<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\PaymentStatus;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\FinancialApprovalService;
use App\Services\Payroll\PayrollApprovalScopeService;
use App\Services\Payroll\PayrollCollectionResult;
use App\Services\Payroll\PayrollDeductionSettlementService;
use App\Services\Payroll\PayrollRecordFinancialService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PayrollSheetSubmissionService
{
    /**
     * @param  array<int, PayrollRecord>  $savedRecords
     * @param  array<int, bool>  $checkedEmployees
     * @param  array<string, mixed>  $result
     */
    public static function submitCheckedPayrollSheet(
        array $savedRecords,
        array $checkedEmployees,
        string $payrollMonth,
        string $attemptKey,
        string $paymentMethod,
        array &$result,
        bool $previewOnly = false,
        ?string $expectedPreviewFingerprint = null,
    ): void {
        $checkedIds = collect($checkedEmployees)
            ->filter(fn ($checked) => (bool) $checked)
            ->keys()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($checkedIds === []) {
            if ($expectedPreviewFingerprint !== null) {
                $result['failed'][] = ['employee_id' => 0, 'record_id' => 0, 'reason' => __('financial.payroll_treasury.selection_changed')];
            }

            return;
        }

        $failedCheckedIds = collect($result['save_failed'] ?? [])
            ->pluck('employee_id')
            ->map(fn ($id) => (int) $id)
            ->intersect($checkedIds)
            ->values()
            ->all();

        $missingCheckedIds = array_values(array_diff($checkedIds, array_keys($savedRecords)));

        if ($failedCheckedIds !== [] || $missingCheckedIds !== []) {
            $result['failed'][] = [
                'employee_id' => $failedCheckedIds[0] ?? $missingCheckedIds[0] ?? 0,
                'record_id' => 0,
                'reason' => __('financial.errors.approval_items_required'),
            ];

            return;
        }

        $submitter = auth()->user();
        if (! $submitter) {
            $result['failed'][] = ['employee_id' => 0, 'record_id' => 0, 'reason' => __('financial.errors.unauthenticated')];

            return;
        }

        [$batchItems, $deductions] = static::preparePayrollItems($savedRecords, $checkedEmployees, $checkedIds, $submitter, $payrollMonth, $attemptKey, $paymentMethod, $previewOnly, $result);

        if ($result['failed'] !== []) {
            return;
        }

        $fingerprint = static::treasurySelectionFingerprint($batchItems, $deductions);
        if ($expectedPreviewFingerprint !== null && ! hash_equals($expectedPreviewFingerprint, $fingerprint)) {
            $result['failed'][] = ['employee_id' => 0, 'record_id' => 0, 'reason' => __('financial.payroll_treasury.selection_changed')];

            return;
        }

        if ($previewOnly) {
            static::previewPayrollItems($batchItems, $deductions, $submitter, $payrollMonth, $fingerprint, $result);

            return;
        }

        static::executePayrollSubmission($batchItems, $deductions, $submitter, $payrollMonth, $attemptKey, $result);
    }

    private static function preparePayrollItems(array $savedRecords, array $checkedEmployees, array $checkedIds, User $submitter, string $payrollMonth, string $attemptKey, string $paymentMethod, bool $previewOnly, array &$result): array
    {
        $recordIds = collect($savedRecords)->only($checkedIds)->pluck('id')->all();
        $pendingAmounts = $previewOnly
            ? PayrollSheetScope::pendingApprovalAmounts($recordIds)
            : PayrollSheetScope::pendingApprovalAmounts($recordIds, (int) $submitter->id, $attemptKey);
        $month = Carbon::parse($payrollMonth)->format('Y-m');
        $batchItems = [];
        $deductions = [];
        foreach ($savedRecords as $empId => $record) {
            if (empty($checkedEmployees[$empId])) {
                continue;
            }

            $fresh = PayrollRecord::findOrFail($record->id);
            if ($fresh->operation_type !== 'payroll' || (int) $fresh->employee_id !== (int) $empId
                || (int) $fresh->company_id !== (int) $record->company_id
                || $fresh->payroll_month->format('Y-m') !== $month) {
                $result['failed'][] = ['employee_id' => $empId, 'record_id' => $fresh->id, 'reason' => __('finance.payroll_records.sheet.stale_row_context')];

                continue;
            }
            $remaining = $fresh->isManaged()
                ? (float) PayrollRecordFinancialService::payrollSummary($fresh)['available_for_disbursement']
                : (float) $fresh->remaining_amount;

            if ($remaining <= 0) {
                $reservedKeys = collect($fresh->metadata['linked_collection_deductions'] ?? [])
                    ->where('status', 'reserved')
                    ->keys()
                    ->all();

                if ($reservedKeys !== [] && ! $fresh->hasActiveApprovalRequest()) {
                    $deductions[] = [$empId, $fresh, $reservedKeys];
                }

                continue;
            }

            $available = round(max(0.0, $remaining - ($pendingAmounts[$fresh->id] ?? 0.0)), 2);
            if ($available <= 0) {
                $result['failed'][] = [
                    'employee_id' => $empId,
                    'record_id' => $fresh->id,
                    'reason' => __('financial.errors.exceeds_unreserved_salary', [
                        'employee' => $fresh->employee?->user?->name ?? ('#'.$empId),
                        'amount' => '0.00',
                    ]),
                ];

                continue;
            }

            $batchItems[] = [
                'payroll_record_id' => $fresh->id,
                'expected_company_id' => (int) $fresh->company_id,
                'amount' => $available,
                'payment_method' => $paymentMethod,
                'notes' => $fresh->notes,
            ];
        }

        return [$batchItems, $deductions];
    }

    private static function previewPayrollItems(array $batchItems, array $deductions, User $submitter, string $payrollMonth, string $fingerprint, array &$result): void
    {
        try {
            foreach ($deductions as [, $record]) {
                PayrollApprovalScopeService::authorizeSubmitterForRecord($submitter, $record);
            }
            $result['treasury_preview'] = $batchItems === [] ? [] : FinancialApprovalService::previewPayrollBatch($batchItems, $submitter, $payrollMonth);
            $result['preview_deduction_count'] = count($deductions);
            $result['preview_fingerprint'] = $fingerprint;
        } catch (\Throwable $e) {
            $result['failed'][] = ['employee_id' => 0, 'record_id' => 0, 'reason' => $e->getMessage()];
        }
    }

    private static function executePayrollSubmission(array $batchItems, array $deductions, User $submitter, string $payrollMonth, string $attemptKey, array &$result): void
    {
        try {
            if ($batchItems !== []) {
                $approvalRequest = FinancialApprovalService::submitPayrollBatch(
                    items: $batchItems,
                    submitter: $submitter,
                    payrollMonth: $payrollMonth,
                    attemptKey: $attemptKey,
                );
                $result['approval_request'] = $approvalRequest;
                foreach ($approvalRequest->items as $item) {
                    $result['pending'][] = [
                        'employee_id' => $item->employee_id,
                        'record_id' => $item->payroll_record_id,
                        'approval_request_id' => $approvalRequest->id,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $result['failed'][] = ['employee_id' => 0, 'record_id' => 0, 'reason' => $e->getMessage()];

            return;
        }

        // Non-cash settlements are independent, but must not run when the cash request was rejected.
        foreach ($deductions as [$empId, $record, $reservedKeys]) {
            try {
                PayrollApprovalScopeService::authorizeSubmitterForRecord($submitter, $record);
                PayrollDeductionSettlementService::confirmBatch($record, $reservedKeys, $submitter, true);
                $result['executed'][] = ['employee_id' => $empId, 'record_id' => $record->id];
            } catch (\Throwable $e) {
                $result['failed'][] = ['employee_id' => $empId, 'record_id' => $record->id, 'reason' => $e->getMessage()];
            }
        }
    }

    private static function treasurySelectionFingerprint(array $batchItems, array $deductions): string
    {
        $cash = collect($batchItems)->map(fn ($item) => [
            'id' => (int) $item['payroll_record_id'],
            'company_id' => (int) $item['expected_company_id'],
            'amount' => round((float) $item['amount'], 2),
            'method' => $item['payment_method'],
        ])->sortBy('id')->values()->all();

        $nonCash = collect($deductions)->map(function ($entry): array {
            [, $record, $keys] = $entry;
            $allocations = collect($record->metadata['linked_collection_deductions'] ?? [])->only($keys)
                ->map(fn ($allocation) => round((float) $allocation['amount'], 2))->sortKeys()->all();

            return ['id' => (int) $record->id, 'company_id' => (int) $record->company_id, 'allocations' => $allocations];
        })->sortBy('id')->values()->all();

        return hash('sha256', json_encode([$cash, $nonCash], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public static function executeCheckedCollectionRow(
        PayrollRecord $record,
        int $empId,
        string $rowKey,
        string $paymentMethod,
        ?int $collectorEmployeeId,
        array &$result,
        ?array $choice = null,
    ): void {
        try {
            $fresh = $choice === null ? PayrollRecord::findOrFail($record->id) : $record;

            if ($fresh->operation_type !== 'collection' || (int) $fresh->employee_id !== $empId) {
                PayrollSheetScope::invalidContext();
            }

            if ($choice !== null) {
                $outcome = PayrollCollectionPreview::executeChoice($fresh, $choice);
                $result[$outcome['bucket']][] = $outcome['payload'];

                return;
            }

            $receipt = self::recordAvailable($fresh, $rowKey, $paymentMethod, $fresh->notes, $collectorEmployeeId);
            if (! $receipt) {
                $result['skipped']++;

                return;
            }

            $result[PayrollCollectionResult::classify($receipt)][] = [
                'employee_id' => $empId,
                'record_id' => $fresh->id,
                'receipt_id' => $receipt->id,
            ];
        } catch (\Throwable $e) {
            $result['failed'][] = [
                'employee_id' => $empId,
                'record_id' => $record->id,
                'reason' => PayrollCollectionResult::failureReason($e),
            ];
        }
    }

    public static function collectRecords(Collection $records, array $data): array
    {
        $key = trim((string) ($data['request_key'] ?? ''));
        $key = $key !== '' ? $key : FinancialReceiptService::newRequestKey();
        $result = ['executed' => 0, 'pending' => 0, 'already_executed' => 0, 'skipped' => 0, 'failed' => []];

        foreach ($records as $record) {
            if (! $record instanceof PayrollRecord || ! $record->isCollection()) {
                $result['skipped']++;

                continue;
            }

            try {
                $receipt = self::recordAvailable(
                    $record,
                    $key.':collection:'.$record->id,
                    $data['payment_method'] ?? 'cash',
                    $data['notes'] ?? null,
                    skipPaid: true,
                );
                $result[$receipt ? PayrollCollectionResult::classify($receipt) : 'skipped']++;
            } catch (\Throwable $e) {
                $result['failed'][] = [
                    'record_id' => (int) $record->id,
                    'reason' => PayrollCollectionResult::failureReason($e),
                ];
            }
        }

        // Preserve the legacy count of accepted requests for existing callers.
        $result['succeeded'] = $result['executed'] + $result['pending'] + $result['already_executed'];

        return $result;
    }

    private static function recordAvailable(
        PayrollRecord $record,
        string $key,
        string $method,
        ?string $notes,
        ?int $collectorEmployeeId = null,
        bool $skipPaid = false,
    ): ?FinancialReceipt {
        $amount = $record->isManaged()
            ? (float) PayrollRecordFinancialService::collectionSummary($record)['available_to_settle']
            : (float) $record->remaining_amount;

        $payload = ['request_key' => $key, 'payment_method' => $method, 'notes' => $notes];
        if ($collectorEmployeeId !== null) {
            $payload['collector_employee_id'] = $collectorEmployeeId;
        }

        if ($amount <= 0 || ($skipPaid && $record->payment_status === PaymentStatus::PAID)) {
            // A previous attempt may have consumed the entire balance; verify auth and replay fingerprint under lock.
            return FinancialReceiptService::findVerifiedReplay(
                FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
                (int) $record->id,
                $payload,
                matchAmount: false,
            );
        }

        $payload['amount'] = $amount;

        return FinancialReceiptService::recordFor(FinancialReceipt::SOURCE_PAYROLL_COLLECTION, (int) $record->id, $payload);
    }
}
