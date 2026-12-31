<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\PaymentStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Payroll\PayrollRecord;
use App\Services\Financial\FinancialReceiptService;
use App\Services\Payroll\PayrollApprovalScopeService;
use App\Services\Payroll\PayrollCollectionDeductionService;
use App\Services\Payroll\PayrollCollectionResult;
use App\Services\Payroll\PayrollEntitlementService;
use App\Services\Payroll\PayrollRecordFinancialService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PayrollSheetSaver
{
    /**
     * Save/update batch payroll or collection records and process checked rows
     * with independent per-row transactions and stable retry keys.
     */
    public static function saveSheet(
        array $employeeRows,
        array $checkedEmployees,
        array $notes,
        string $operationType,
        string $payrollMonth,
        string $attemptKey = '',
        string $paymentMethod = 'cash',
        ?int $collectorEmployeeId = null,
    ): int {
        $result = static::saveSheetDetailed(
            employeeRows: $employeeRows,
            checkedEmployees: $checkedEmployees,
            notes: $notes,
            operationType: $operationType,
            payrollMonth: $payrollMonth,
            attemptKey: $attemptKey,
            paymentMethod: $paymentMethod,
            collectorEmployeeId: $collectorEmployeeId,
        );

        return (int) $result['saved_count'];
    }

    /**
     * @return array{
     *   saved_count: int,
     *   saved_edit_ids: list<int>,
     *   executed: array<int, array<string, mixed>>,
     *   already_executed: array<int, array<string, mixed>>,
     *   pending: array<int, array<string, mixed>>,
     *   skipped: int,
     *   failed: array<int, array<string, mixed>>,
     *   save_failed: array<int, array<string, mixed>>
     * }
     */
    public static function saveSheetDetailed(
        array $employeeRows,
        array $checkedEmployees,
        array $notes,
        string $operationType,
        string $payrollMonth,
        string $attemptKey = '',
        string $paymentMethod = 'cash',
        ?int $collectorEmployeeId = null,
        bool $previewOnly = false,
        ?string $expectedPreviewFingerprint = null,
        ?string $beneficiaryCategory = null,
        array $draftEdits = [],
        ?array $collectionChoices = null,
    ): array {
        PayrollSheetScope::assertOperationType($operationType);
        $result = [
            'saved_count' => 0,
            'saved_edit_ids' => [],
            'executed' => [],
            'deduction_reserved' => [],
            'deduction_settled' => [],
            'already_executed' => [],
            'pending' => [],
            'skipped' => 0,
            'failed' => [],
            'save_failed' => [],
        ];

        if (empty($employeeRows)) {
            return $result;
        }

        $notes = array_map(static fn ($note) => $note === null ? null : PayrollSheetRowStateService::normalizeNote($note), $notes);
        $monthDate = Carbon::parse($payrollMonth)->startOfMonth()->toDateString();
        $attemptKey = trim($attemptKey) !== '' ? trim($attemptKey) : ('sheet:'.Str::uuid()->toString());
        $savedRecords = [];
        if ($collectionChoices !== null) {
            if ($operationType !== 'collection' || $previewOnly || $collectorEmployeeId !== null) {
                PayrollSheetScope::invalidContext();
            }
            $employeeRows = PayrollCollectionPreview::selectedRows($employeeRows, $checkedEmployees, $collectionChoices, $notes);
        }

        // Phase 1: Save entitlements in short per-row transactions without faking PAID from checkboxes.
        foreach ($employeeRows as $row) {
            $empId = (int) ($row['employee_id'] ?? 0);
            if ($empId <= 0) {
                continue;
            }

            try {
                $edit = $draftEdits[$empId] ?? null;
                if ($collectionChoices !== null && $edit === null) {
                    // Check unchanged rows under the same lock as edited drafts.
                    $context = $collectionChoices[$empId]['context'];
                    $values = $context + ['amount' => number_format((float) $row['net_amount'], 2, '.', '')];
                    $edit = ['baseline' => $values, 'current' => $values];
                }
                $record = static::saveSheetRowEntitlement($row, $empId, $notes, $operationType, $monthDate, $beneficiaryCategory, $edit, $collectionChoices[$empId] ?? null);
                if ($record) {
                    $savedRecords[$empId] = $record;
                    $result['saved_count']++;
                    if ($edit !== null) {
                        $result['saved_edit_ids'][] = $empId;
                    }
                } elseif ($operationType === 'collection' && ! empty($checkedEmployees[$empId])) {
                    $result['skipped']++;
                }
            } catch (\Throwable $e) {
                $result['save_failed'][] = [
                    'employee_id' => $empId,
                    'reason' => $operationType === 'collection' ? PayrollCollectionResult::failureReason($e) : $e->getMessage(),
                ];
            }
        }

        $sheetEmployeeIds = array_flip(array_values(array_filter(array_map(
            fn (array $row): int => (int) ($row['employee_id'] ?? 0),
            $employeeRows
        ))));
        $scopedCheckedEmployees = array_intersect_key($checkedEmployees, $sheetEmployeeIds);

        if ($previewOnly && $operationType !== 'payroll') {
            return $result;
        }

        // Phase 2: Collection executes immediately per checked row; payroll submits a single approval batch.
        if ($operationType === 'collection') {
            foreach ($savedRecords as $empId => $record) {
                if (! empty($scopedCheckedEmployees[$empId])) {
                    PayrollSheetSubmissionService::executeCheckedCollectionRow(
                        record: $record,
                        empId: $empId,
                        rowKey: $attemptKey.':'.$operationType.':'.$record->id,
                        paymentMethod: $paymentMethod,
                        collectorEmployeeId: $collectorEmployeeId,
                        result: $result,
                        choice: $collectionChoices[$empId] ?? null,
                    );
                }
            }

            return $result;
        }

        PayrollSheetSubmissionService::submitCheckedPayrollSheet($savedRecords, $scopedCheckedEmployees, $payrollMonth, $attemptKey, $paymentMethod, $result, $previewOnly, $expectedPreviewFingerprint);

        return $result;
    }

    private static function saveSheetRowEntitlement(
        array $row,
        int $empId,
        array $notes,
        string $operationType,
        string $monthDate,
        ?string $beneficiaryCategory,
        ?array $edit,
        ?array $collectionChoice = null,
    ): ?PayrollRecord {
        $candidateCompanyId = ($operationType === 'collection' && $collectionChoice !== null)
            ? (int) ($collectionChoice['context']['company'] ?? 0)
            : (int) (Employee::query()->whereKey($empId)->value('company_id') ?? ($row['company_id'] ?? 0));

        return DB::transaction(function () use ($row, $empId, $notes, $operationType, $monthDate, $beneficiaryCategory, $edit, $collectionChoice, $candidateCompanyId): ?PayrollRecord {
            // Preserve canonical lock order (companies -> employees -> payroll_records -> financial_receipts).
            $companyLocked = $candidateCompanyId > 0
                && DB::table('companies')->where('id', $candidateCompanyId)->lockForUpdate()->first() !== null;

            $employee = Employee::query()->whereKey($empId)->lockForUpdate()->first();
            if (! $employee || empty($employee->company_id)) {
                if ($beneficiaryCategory !== null || $edit !== null) {
                    PayrollSheetScope::invalidContext();
                }

                return null;
            }

            if (! $companyLocked || (int) $employee->company_id !== $candidateCompanyId) {
                PayrollSheetScope::invalidContext();
            }

            $record = PayrollRecord::query()
                ->where('company_id', $employee->company_id)
                ->where('employee_id', $employee->id)
                ->where('operation_type', $operationType)
                ->whereDate('payroll_month', $monthDate)
                ->lockForUpdate()
                ->first();

            // Establish non-locking reads only after acquiring the entitlement lock.
            if (! Company::whereKey($employee->company_id)->exists()) {
                if ($beneficiaryCategory !== null || $edit !== null) {
                    PayrollSheetScope::invalidContext();
                }

                return null;
            }

            PayrollSheetScope::assertRowContext($employee, $record, $row, $operationType, $monthDate, $beneficiaryCategory);

            // Allow an authorized idempotent replay (receipt or salary deduction) to pass through Phase 1 without mutating the entitlement.
            if ($operationType === 'collection' && $collectionChoice !== null && $record !== null) {
                $parsedChoice = PayrollCollectionChoice::fromArray($collectionChoice);
                if ($parsedChoice->type->isSalaryDeduction()) {
                    $replay = PayrollCollectionDeductionService::findVerifiedReplay($record, $parsedChoice);
                    if ($replay !== null) {
                        return $record;
                    }
                } else {
                    $replay = FinancialReceiptService::findVerifiedReplay(
                        FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
                        (int) $record->id,
                        [
                            'request_key' => $parsedChoice->key,
                            'payment_method' => $parsedChoice->paymentMethod,
                            'amount' => $parsedChoice->context['cents'] / 100,
                        ],
                    );
                    if ($replay) {
                        return $record;
                    }
                }
            }

            // Recollect a rejected transfer without reopening or rewriting the original entitlement.
            if ($operationType === 'collection' && ! empty($row['can_recollect']) && $edit !== null) {
                if (! $record || ! empty($edit['conflicted']) || $edit['baseline'] !== $edit['current']
                    || ! static::matchesDraftValues($record, $edit['baseline'], $operationType)
                    || $record->hasActiveApprovalRequest() || ! PayrollCollectionPreview::onlyRejectedTransfers($record)) {
                    static::draftConflict();
                }
                Gate::authorize('view', $record);

                return $record;
            }

            if ($edit !== null) {
                static::assertDraftBaseline($record, $edit, $operationType);
            }

            $saved = static::saveLockedSheetRowEntitlement($employee, $record, $row, $notes, $operationType, $monthDate);

            if ($edit !== null && (! $saved || ! static::matchesDraftValues($saved, $edit['current'], $operationType))) {
                static::draftConflict();
            }

            return $saved;
        });
    }

    private static function assertDraftBaseline(?PayrollRecord $record, array $edit, string $operationType): void
    {
        if (! empty($edit['conflicted'])) {
            static::draftConflict();
        }

        $baseline = $edit['baseline'];
        if ((int) ($record?->id ?? 0) !== (int) $baseline['record']) {
            static::draftConflict();
        }

        if ($record && (! static::matchesDraftValues($record, $baseline, $operationType)
            || $record->hasFinancialImpact() || $record->hasActiveApprovalRequest())) {
            static::draftConflict();
        }
    }

    private static function matchesDraftValues(PayrollRecord $record, array $values, string $operationType): bool
    {
        $amount = number_format((float) ($operationType === 'collection' ? $record->net_amount : $record->basic_salary), 2, '.', '');

        return (int) $record->company_id === (int) $values['company']
            && $amount === $values['amount']
            && PayrollSheetRowStateService::normalizeNote($record->notes) === PayrollSheetRowStateService::normalizeNote($values['note']);
    }

    private static function draftConflict(): never
    {
        throw ValidationException::withMessages([
            'payroll_record' => __('finance.payroll_records.sheet.draft_conflict'),
        ]);
    }

    private static function saveLockedSheetRowEntitlement(
        Employee $employee,
        ?PayrollRecord $record,
        array $row,
        array $notes,
        string $operationType,
        string $monthDate,
    ): ?PayrollRecord {
        $empId = (int) $employee->id;
        if (! $record && $operationType === 'collection'
            && round(max(0.0, (float) ($row['net_amount'] ?? 0)), 2) <= 0
            && ($notes[$empId] ?? '') === '') {
            return null;
        }

        if (! static::mayUpdateEntitlement($employee, $record, $row, $notes, $operationType)) {
            return $record;
        }

        if ($operationType === 'payroll') {
            $options = [
                'explicit_recalculate' => ! empty($row['explicit_recalculate']),
                'skip_if_financially_impacted' => true,
                'return_record_when_protected' => true,
                'activate_if_new' => true,
                'overrides' => [
                    'basic_salary' => (float) ($row['basic_salary'] ?? 0),
                ],
            ];
            if (array_key_exists($empId, $notes)) {
                $options['notes'] = $notes[$empId];
            }

            return PayrollEntitlementService::upsertMonthlyPayroll($empId, $monthDate, $options);
        }

        return static::saveCollectionEntitlement($employee, $record, $row, $notes, $monthDate);
    }

    private static function mayUpdateEntitlement(Employee $employee, ?PayrollRecord $record, array $row, array $notes, string $operationType): bool
    {
        $actor = auth()->user();
        if (! $actor) {
            return true;
        }

        if (! $record) {
            if (! PayrollSheetScope::apply(Employee::query()->whereKey($employee->id)->where('company_id', $employee->company_id))->exists()) {
                throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
            }
            if (! Gate::forUser($actor)->allows('create', PayrollRecord::class)) {
                throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
            }

            return true;
        }

        $empId = (int) $employee->id;
        $incomingBasic = round((float) ($row['basic_salary'] ?? 0), 2);
        $incomingNet = round((float) ($row['net_amount'] ?? 0), 2);
        $incomingNotes = array_key_exists($empId, $notes) ? $notes[$empId] : $record->notes;
        $notesChanged = PayrollSheetRowStateService::normalizeNote($incomingNotes) !== PayrollSheetRowStateService::normalizeNote($record->notes);
        $isModified = $operationType === 'payroll'
            ? (abs($incomingBasic - round((float) $record->basic_salary, 2)) > 0.009 || $notesChanged)
            : (abs($incomingNet - round((float) $record->net_amount, 2)) > 0.009 || $notesChanged);

        if (! $isModified && $operationType === 'payroll' && PayrollApprovalScopeService::canSubmitPayrollRecord($actor, $record)) {
            return false;
        }
        if (Gate::forUser($actor)->allows('update', $record)) {
            return true;
        }
        if ($isModified) {
            throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
        }
        if (! Gate::forUser($actor)->allows('view', $record)) {
            throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
        }

        return false;
    }

    private static function saveCollectionEntitlement(Employee $employee, ?PayrollRecord $record, array $row, array $notes, string $monthDate): PayrollRecord
    {
        $record ??= new PayrollRecord([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'operation_type' => 'collection',
            'payroll_month' => $monthDate,
        ]);

        $isNew = ! $record->exists;
        if (! $record->hasFinancialImpact()) {
            $netAmount = round(max(0.0, (float) ($row['net_amount'] ?? 0)), 2);
            $record->record_date = now()->toDateString();
            if ($record->isManaged()) {
                $meta = $record->metadata ?? [];
                $meta['net_amount_snapshot'] = $netAmount;
                $record->metadata = $meta;
            }
            $record->net_amount = $netAmount;
            $record->paid_amount = 0.0;
            $record->remaining_amount = $netAmount;
            $record->payment_status = PaymentStatus::UNPAID;
        }

        $record->notes = $notes[$employee->id] ?? $record->notes;
        $record->save();

        if ($isNew) {
            PayrollRecordFinancialService::activate($record);
        }

        return $record->refresh();
    }
}
