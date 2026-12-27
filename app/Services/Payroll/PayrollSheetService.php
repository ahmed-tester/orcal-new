<?php

namespace App\Services\Payroll;

use App\Enums\FinancialReceiptStatus;
use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FinancialReceipt;
use App\Models\Guarantor;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Services\CompanyAccessScopeService;
use App\Services\Financial\FinancialReceiptService;
use App\Services\HijriDateService;
use App\Services\Panel\FilterBarService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PayrollSheetService
{
    private static function scopePayrollQuery(Builder $query): Builder
    {
        return CompanyAccessScopeService::apply($query, 'view_any_payroll_record');
    }

    private static function pendingApprovalAmounts(array $recordIds, ?int $submitterId = null, ?string $attemptKey = null): array
    {
        if ($recordIds === []) {
            return [];
        }

        return FinancialApprovalRequestItem::query()
            ->whereIn('payroll_record_id', $recordIds)
            ->where('status', FinancialApprovalItemStatus::PENDING->value)
            ->whereHas('request', function ($query) use ($submitterId, $attemptKey) {
                $query->whereIn('status', [
                    FinancialApprovalStatus::PENDING_TREASURY->value,
                    FinancialApprovalStatus::PENDING_MANAGER->value,
                ]);
                if ($submitterId !== null && $attemptKey !== null) {
                    // Do not subtract the current attempt from its own idempotent retry.
                    $query->where(fn ($q) => $q->where('submitted_by', '!=', $submitterId)
                        ->orWhereNull('attempt_key')->orWhere('attempt_key', '!=', $attemptKey));
                }
            })
            ->selectRaw('payroll_record_id, SUM(requested_amount) as total_requested')
            ->groupBy('payroll_record_id')
            ->pluck('total_requested', 'payroll_record_id')
            ->map(fn ($amount): float => round((float) $amount, 2))
            ->all();
    }

    public static function savedRecordsInPeriod(array $filters, array $companyIds): Builder
    {
        $query = static::scopePayrollQuery(PayrollRecord::query())->whereIn('company_id', $companyIds);
        $dates = $filters;
        if (filled($dates['date_from'] ?? null)) {
            $dates['date_from'] = Carbon::parse($dates['date_from'])->startOfMonth()->toDateString();
        }
        if (filled($dates['date_to'] ?? null)) {
            $dates['date_to'] = Carbon::parse($dates['date_to'])->endOfMonth()->toDateString();
        }

        return FilterBarService::applyFilters($query, $dates, [
            'branch' => true,
            'branch_column' => 'employee.branch_id',
            'date_column' => 'payroll_month',
        ]);
    }

    public static function selectSavedAmounts(Builder $query): Builder
    {
        return $query->selectRaw('SUM(net_amount) as total_net, SUM(paid_amount) as total_paid, SUM(remaining_amount) as total_remaining');
    }

    /**
     * Build employee rows and summary metrics for the interactive payroll / collection sheet.
     */
    public static function buildSheetData(
        array $filters,
        array $deletedEmployeeIds = [],
        array $checkedEmployees = [],
        array $notes = []
    ): array {
        $filterMode = $filters['filterMode'] ?? 'single_company';
        $selectedCompanyId = $filters['selectedCompanyId'] ?? null;
        $selectedCompanyIds = $filters['selectedCompanyIds'] ?? [];
        $selectedGuarantorId = $filters['selectedGuarantorId'] ?? null;
        $selectedGuarantor = $filters['selectedGuarantor'] ?? null;
        $operationType = $filters['operationType'] ?? 'payroll';
        $employeeScope = $filters['employeeScope'] ?? 'all';
        $selectedEmployeeId = $filters['selectedEmployeeId'] ?? null;
        $paymentScope = $filters['paymentScope'] ?? 'all';
        $payrollMonth = $filters['payrollMonth'] ?? now()->format('Y-m');
        $searchQuery = trim($filters['searchQuery'] ?? '');
        $nationalityScope = $filters['nationalityScope'] ?? 'saudi';
        $traceId = $filters['traceId'] ?? null;
        $query = Employee::query()
            ->where('status', 'active')
            ->whereHas('company')
            ->with(['user', 'company', 'branch', 'details.guarantor']);

        // Scope by Nationality (Saudi/Owner vs Foreign)
        if ($nationalityScope === 'foreign') {
            $query->foreign();
        } else {
            $query->saudi();
        }

        static::scopePayrollQuery($query);

        // 1. Filter by Mode
        if ($filterMode === 'single_company') {
            if ($selectedCompanyId) {
                $query->where('company_id', $selectedCompanyId);
            }
            if ($employeeScope === 'specific' && $selectedEmployeeId) {
                $query->where('id', $selectedEmployeeId);
            }
        } elseif ($filterMode === 'multiple_companies') {
            if (! empty($selectedCompanyIds)) {
                $query->whereIn('company_id', $selectedCompanyIds);
            }
        } elseif ($filterMode === 'all_companies') {
            // All companies
        } elseif ($filterMode === 'by_guarantor') {
            if ($selectedGuarantorId) {
                $guarId = (int) $selectedGuarantorId;
                $guarObj = Guarantor::find($guarId);
                $guarName = $guarObj?->name;

                $query->whereHas('details', function ($q) use ($guarId, $guarName) {
                    $q->where('guarantor_id', $guarId);
                    if ($guarName) {
                        $q->orWhere('sponsor_name', $guarName);
                    }
                });
            } elseif ($selectedGuarantor) {
                $query->whereHas('details', fn ($q) => $q->where('sponsor_name', $selectedGuarantor));
            } else {
                $query->whereHas('details', fn ($q) => $q->whereNotNull('guarantor_id')->orWhereNotNull('sponsor_name'));
            }
        }

        // 2. Search Query
        if (! empty($searchQuery)) {
            $query->where(function ($q) use ($searchQuery) {
                $q->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$searchQuery}%")->orWhere('email', 'like', "%{$searchQuery}%"))
                    ->orWhere('employee_number', 'like', "%{$searchQuery}%")
                    ->orWhereHas('company', fn ($c) => $c->where('trade_name', 'like', "%{$searchQuery}%"))
                    ->orWhereHas('details', fn ($d) => $d->where('sponsor_name', 'like', "%{$searchQuery}%"));
            });
        }

        $employees = $query->get();

        $monthDate = Carbon::parse($payrollMonth ?: now());
        $year = $monthDate->year;
        $month = $monthDate->month;

        $employeeIds = $employees->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $existingRecordsByEmployee = $employeeIds === []
            ? collect()
            : PayrollRecord::query()
                ->with('payments')
                ->whereIn('employee_id', $employeeIds)
                ->where('operation_type', $operationType)
                ->whereYear('payroll_month', $year)
                ->whereMonth('payroll_month', $month)
                ->get()
                ->keyBy(fn (PayrollRecord $record): string => $record->employee_id.':'.$record->company_id);

        $existingRecordIds = $existingRecordsByEmployee->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $underApprovalByRecordId = $operationType === 'payroll'
            ? static::pendingApprovalAmounts($existingRecordIds)
            : [];

        $allRows = [];
        $skippedEmployees = [];
        $totalBasic = 0.0;
        $totalAdditional = 0.0;
        $totalDeduction = 0.0;
        $totalNet = 0.0;
        $totalPaid = 0.0;
        $totalPending = 0.0;
        $totalUnderApproval = 0.0;

        foreach ($employees as $emp) {
            if (empty($emp->company_id) || empty($emp->company)) {
                continue;
            }

            if (in_array($emp->id, $deletedEmployeeIds)) {
                continue;
            }

            /** @var PayrollRecord|null $existing */
            $existing = $existingRecordsByEmployee->get($emp->id.':'.$emp->company_id);

            if ($operationType === 'collection') {
                if (! $existing && ! ($employeeScope === 'specific' && $selectedEmployeeId == $emp->id)) {
                    continue;
                }
            }

            try {
                $payrollData = PayrollCalculationService::resolveEmployeePayrollData($emp, $existing, $payrollMonth, true);
            } catch (ValidationException $e) {
                $skippedEmployees[] = [
                    'employee_id' => $emp->id,
                    'employee_number' => $emp->employee_number,
                    'name' => $emp->user?->name ?? ('#'.$emp->id),
                    'message' => $e->getMessage(),
                ];

                continue;
            }

            $basic = $payrollData['basic_salary'];
            $additional = $payrollData['additional_amount'];
            $deductions = $payrollData['deduction_amount'];
            $net = $payrollData['net_amount'];
            $paid = $payrollData['paid_amount'];
            $remaining = $payrollData['remaining_amount'];
            $paymentStatus = $payrollData['payment_status'];
            $recordNumber = $payrollData['record_number'];

            $underApproval = 0.0;
            $reservedDeduction = round((float) ($payrollData['deduction_reserved'] ?? 0.0), 2);
            $availableForAction = $remaining;
            if ($existing) {
                if ($operationType === 'payroll') {
                    $underApproval = (float) ($underApprovalByRecordId[$existing->id] ?? 0.0);
                    $baseAvailable = (float) ($payrollData['available_for_disbursement'] ?? $remaining);
                    $availableForAction = round(max(0.0, $baseAvailable - $underApproval), 2);
                } elseif ($existing->isManaged()) {
                    $underApproval = round((float) ($payrollData['pending_receipts'] ?? 0.0), 2);
                    $availableForAction = round((float) ($payrollData['available_to_settle'] ?? $remaining), 2);
                }
            }

            if (! isset($notes[$emp->id])) {
                $notes[$emp->id] = $payrollData['notes'];
            }

            $collectedDeduction = (float) ($payrollData['collected_deduction'] ?? 0.0);
            $isPaid = ($remaining <= 0 && ($paid > 0 || ($paymentStatus === PaymentStatus::PAID && $collectedDeduction > 0)));
            $hasActiveApproval = $existing && ($operationType === 'payroll'
                ? isset($underApprovalByRecordId[$existing->id])
                : $existing->hasActiveApprovalRequest());
            $isProtected = $existing && ($existing->hasFinancialImpact(true) || $hasActiveApproval || $underApproval > 0);
            $canSelectForAction = ($availableForAction > 0) || ($operationType === 'payroll' && $reservedDeduction > 0 && ! $hasActiveApproval);

            if (! $canSelectForAction || ! array_key_exists($emp->id, $checkedEmployees)) {
                $checkedEmployees[$emp->id] = false;
            }

            $effectivePaid = $paid;
            $effectiveRemaining = $remaining;
            $isRowPaid = $isPaid;

            $iqamaNumber = $emp->details?->iqama_number ?: $emp->details?->national_id ?: '—';
            $iqamaExpiryGregorian = $emp->details?->iqama_expiry ? Carbon::parse($emp->details->iqama_expiry)->format('Y/m/d') : '—';
            $iqamaExpiryHijri = $emp->details?->iqama_expiry ? HijriDateService::toHijriNumeric($emp->details->iqama_expiry) : '—';
            $phone = $emp->user?->phone ?: ($emp->details?->emergency_contact_phone ?: '—');

            $otherParts = [];
            if ($additional > 0) {
                $otherParts[] = '+'.number_format($additional, 2);
            }
            if ($deductions > 0) {
                $otherParts[] = '-'.number_format($deductions, 2);
            }
            $otherAmount = ! empty($otherParts) ? implode(' / ', $otherParts) : '—';

            $allRows[] = [
                'employee_id' => $emp->id,
                'company_id' => (int) $emp->company_id,
                'name' => $emp->user?->name ?? 'موظف #'.$emp->id,
                'email' => $emp->user?->email,
                'phone' => $phone,
                'iqama_number' => $iqamaNumber,
                'iqama_expiry_gregorian' => $iqamaExpiryGregorian,
                'iqama_expiry_hijri' => $iqamaExpiryHijri,
                'employee_number' => $emp->employee_number ?? ('EMP-'.$emp->id),
                'company_name' => $emp->company?->trade_name ?? '—',
                'branch_name' => $emp->branch?->name ?? null,
                'sponsor_name' => $emp->details?->guarantor?->name ?? $emp->details?->sponsor_name ?? '—',
                'basic_salary' => $basic,
                'additional_amount' => $additional,
                'deduction_amount' => $deductions,
                'other_amount' => $otherAmount,
                'net_amount' => $net,
                'paid_amount' => $effectivePaid,
                'remaining_amount' => $effectiveRemaining,
                'under_approval_amount' => $underApproval,
                'reserved_deduction_amount' => $reservedDeduction,
                'available_for_action' => $availableForAction,
                'can_select_for_action' => $canSelectForAction,
                'is_protected' => $isProtected,
                'payment_status' => $paymentStatus,
                'original_paid_amount' => $paid,
                'original_remaining_amount' => $remaining,
                'original_payment_status' => $paymentStatus,
                'record_number' => $recordNumber,
                'existing_id' => $existing?->id,
                'is_paid' => $isRowPaid,
            ];
        }

        $allRows = $allRows ?? [];
        $countAll = count($allRows);
        $countPaid = 0;
        $countUnpaid = 0;
        foreach ($allRows as $r) {
            if ($r['is_paid']) {
                $countPaid++;
            } else {
                $countUnpaid++;
            }
        }

        $rows = [];
        foreach ($allRows as $r) {
            if ($paymentScope === 'paid' && ! $r['is_paid']) {
                continue;
            }
            if ($paymentScope === 'unpaid' && $r['is_paid']) {
                continue;
            }

            $rows[] = $r;

            $totalBasic += (float) ($r['basic_salary'] ?? 0);
            $totalAdditional += (float) ($r['additional_amount'] ?? 0);
            $totalDeduction += (float) ($r['deduction_amount'] ?? 0);
            $totalNet += (float) ($r['net_amount'] ?? 0);
            $totalPaid += (float) ($r['paid_amount'] ?? 0);
            $totalPending += (float) ($r['remaining_amount'] ?? 0);
            $totalUnderApproval += (float) ($r['under_approval_amount'] ?? 0);
        }

        $visibleEmployeeIds = array_flip(array_map(fn (array $r): int => (int) $r['employee_id'], $rows));
        $checkedEmployees = array_intersect_key($checkedEmployees, $visibleEmployeeIds);

        return [
            'rows' => $rows,
            'skippedEmployees' => $skippedEmployees,
            'checkedEmployees' => $checkedEmployees,
            'notes' => $notes,
            'counts' => [
                'all' => $countAll,
                'paid' => $countPaid,
                'unpaid' => $countUnpaid,
            ],
            'totals' => [
                'totalEmployees' => count($rows),
                'totalBasicAmount' => round($totalBasic, 2),
                'totalAdditionalAmount' => round($totalAdditional, 2),
                'totalDeductionAmount' => round($totalDeduction, 2),
                'totalNetAmount' => round($totalNet, 2),
                'totalPaidAmount' => round($totalPaid, 2),
                'totalPendingAmount' => round($totalPending, 2),
                'totalUnderApprovalAmount' => round($totalUnderApproval, 2),
            ],
        ];
    }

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
     *   executed: array<int, array<string, mixed>>,
     *   already_executed: array<int, array<string, mixed>>,
     *   pending: array<int, array<string, mixed>>,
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
    ): array {
        $result = [
            'saved_count' => 0,
            'executed' => [],
            'already_executed' => [],
            'pending' => [],
            'failed' => [],
            'save_failed' => [],
        ];

        if (empty($employeeRows)) {
            return $result;
        }

        $monthDate = Carbon::parse($payrollMonth)->startOfMonth()->toDateString();
        $attemptKey = trim($attemptKey) !== '' ? trim($attemptKey) : ('sheet:'.Str::uuid()->toString());
        $savedRecords = [];

        // Phase 1: Save entitlements in short per-row transactions without faking PAID from checkboxes.
        foreach ($employeeRows as $row) {
            $empId = (int) ($row['employee_id'] ?? 0);
            if ($empId <= 0) {
                continue;
            }

            try {
                $record = static::saveSheetRowEntitlement($row, $empId, $notes, $operationType, $payrollMonth, $monthDate);
                if ($record) {
                    $savedRecords[$empId] = $record;
                    $result['saved_count']++;
                }
            } catch (\Throwable $e) {
                $result['save_failed'][] = [
                    'employee_id' => $empId,
                    'reason' => $e->getMessage(),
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
                    static::executeCheckedSheetRow(
                        record: $record,
                        empId: $empId,
                        operationType: $operationType,
                        rowKey: $attemptKey.':'.$operationType.':'.$record->id,
                        paymentMethod: $paymentMethod,
                        collectorEmployeeId: $collectorEmployeeId,
                        result: $result,
                    );
                }
            }

            return $result;
        }

        static::submitCheckedPayrollSheet($savedRecords, $scopedCheckedEmployees, $payrollMonth, $attemptKey, $paymentMethod, $result, $previewOnly, $expectedPreviewFingerprint);

        return $result;
    }

    /**
     * @param  array<int, PayrollRecord>  $savedRecords
     * @param  array<int, bool>  $checkedEmployees
     * @param  array<string, mixed>  $result
     */
    private static function submitCheckedPayrollSheet(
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

        $recordIds = collect($savedRecords)->only($checkedIds)->pluck('id')->all();
        $pendingAmounts = $previewOnly
            ? static::pendingApprovalAmounts($recordIds)
            : static::pendingApprovalAmounts($recordIds, (int) $submitter->id, $attemptKey);
        $batchItems = [];
        $deductions = [];
        foreach ($savedRecords as $empId => $record) {
            if (empty($checkedEmployees[$empId])) {
                continue;
            }

            $fresh = PayrollRecord::findOrFail($record->id);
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

        if ($result['failed'] !== []) {
            return;
        }

        $fingerprint = static::treasurySelectionFingerprint($batchItems, $deductions);
        if ($expectedPreviewFingerprint !== null && ! hash_equals($expectedPreviewFingerprint, $fingerprint)) {
            $result['failed'][] = ['employee_id' => 0, 'record_id' => 0, 'reason' => __('financial.payroll_treasury.selection_changed')];

            return;
        }

        if ($previewOnly) {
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

            return;
        }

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

    private static function saveSheetRowEntitlement(
        array $row,
        int $empId,
        array $notes,
        string $operationType,
        string $payrollMonth,
        string $monthDate,
    ): ?PayrollRecord {
        return DB::transaction(fn () => static::saveLockedSheetRowEntitlement($row, $empId, $notes, $operationType, $payrollMonth, $monthDate));
    }

    private static function saveLockedSheetRowEntitlement(
        array $row,
        int $empId,
        array $notes,
        string $operationType,
        string $payrollMonth,
        string $monthDate,
    ): ?PayrollRecord {
        $actor = auth()->user();
        if ($actor) {
            $targetEmployee = Employee::query()->whereKey($empId)->lockForUpdate()->first();
            if (! $targetEmployee || empty($targetEmployee->company_id)) {
                return null;
            }

            $existingForAuth = PayrollRecord::query()
                ->where('company_id', $targetEmployee->company_id)
                ->where('employee_id', $targetEmployee->id)
                ->where('operation_type', $operationType)
                ->whereDate('payroll_month', $monthDate)
                ->lockForUpdate()
                ->first();

            if ($existingForAuth) {
                $incomingBasic = round((float) ($row['basic_salary'] ?? 0), 2);
                $incomingNet = round((float) ($row['net_amount'] ?? 0), 2);
                $incomingNotes = array_key_exists($empId, $notes) ? $notes[$empId] : $existingForAuth->notes;
                $isModified = $operationType === 'payroll'
                    ? (abs($incomingBasic - round((float) $existingForAuth->basic_salary, 2)) > 0.009 || $incomingNotes !== $existingForAuth->notes)
                    : (abs($incomingNet - round((float) $existingForAuth->net_amount, 2)) > 0.009 || $incomingNotes !== $existingForAuth->notes);

                if (! $isModified && $operationType === 'payroll' && PayrollApprovalScopeService::canSubmitPayrollRecord($actor, $existingForAuth)) {
                    return $existingForAuth;
                }

                if (! Gate::forUser($actor)->allows('update', $existingForAuth)) {
                    if ($isModified) {
                        throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
                    }

                    if (! Gate::forUser($actor)->allows('view', $existingForAuth)) {
                        throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
                    }

                    return $existingForAuth;
                }
            } else {
                $scopedEmployee = static::scopePayrollQuery(
                    Employee::query()
                        ->whereKey($targetEmployee->id)
                        ->where('company_id', $targetEmployee->company_id)
                )->first();
                if (! $scopedEmployee) {
                    throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
                }

                if (! Gate::forUser($actor)->allows('create', PayrollRecord::class)) {
                    throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
                }
            }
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

        return DB::transaction(function () use ($row, $empId, $notes, $operationType, $payrollMonth, $monthDate): ?PayrollRecord {
            $emp = Employee::query()->whereKey($empId)->lockForUpdate()->first();
            if (! $emp || empty($emp->company_id) || ! Company::where('id', $emp->company_id)->exists()) {
                return null;
            }

            $netAmount = round(max(0.0, (float) ($row['net_amount'] ?? 0)), 2);

            $record = PayrollRecord::query()
                ->where('company_id', $emp->company_id)
                ->where('employee_id', $emp->id)
                ->where('operation_type', $operationType)
                ->where('payroll_month', $monthDate)
                ->lockForUpdate()
                ->first();

            if (! $record) {
                $record = new PayrollRecord([
                    'company_id' => $emp->company_id,
                    'employee_id' => $emp->id,
                    'operation_type' => $operationType,
                    'payroll_month' => $monthDate,
                ]);
            }

            $isNew = ! $record->exists;

            if (! $record->hasFinancialImpact()) {
                $financials = PayrollCalculationService::calculateEmployeeFinancials(
                    $emp->id,
                    $payrollMonth,
                    $record->exists ? $record->id : null,
                    $record->exists ? $record : null,
                    ! empty($row['explicit_recalculate'])
                );
                $record->record_date = now()->toDateString();
                $record->basic_salary = (float) ($row['basic_salary'] ?? 0);
                $record->additional_amount = (float) ($row['additional_amount'] ?? 0);
                $record->deduction_amount = (float) ($row['deduction_amount'] ?? 0);
                $record->overtime_amount = (float) ($financials['overtime_amount'] ?? 0);
                $record->rewards_amount = (float) ($financials['rewards_amount'] ?? 0);
                $record->advance_deduction = (float) ($financials['advance_deduction'] ?? 0);
                $record->absence_deduction = (float) ($financials['absence_deduction'] ?? 0);
                $meta = array_merge($record->metadata ?? [], $financials['metadata'] ?? []);
                if ($operationType === 'payroll' && EmployeeSalaryProfileService::isEligibleSaudiEmployee($emp) && empty($meta['calculation_snapshot']['use_new_policy'])) {
                    $meta['calculation_snapshot'] = EmployeeSalaryProfileService::buildCalculationSnapshot($emp, [
                        'basic_salary' => $record->basic_salary,
                    ]);
                }
                if ($record->isManaged()) {
                    $meta['net_amount_snapshot'] = $netAmount;
                }
                $record->metadata = $meta;
                $record->net_amount = $netAmount;
                $record->paid_amount = 0.0;
                $record->remaining_amount = $netAmount;
                $record->payment_status = PaymentStatus::UNPAID;
            }

            $record->notes = $notes[$empId] ?? $record->notes;
            $record->save();

            if ($isNew) {
                PayrollRecordFinancialService::activate($record);
            }

            return $record->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private static function executeCheckedSheetRow(
        PayrollRecord $record,
        int $empId,
        string $operationType,
        string $rowKey,
        string $paymentMethod,
        ?int $collectorEmployeeId,
        array &$result,
    ): void {
        try {
            $fresh = PayrollRecord::findOrFail($record->id);

            if ($operationType === 'collection') {
                $remaining = $fresh->isManaged()
                    ? (float) PayrollRecordFinancialService::collectionSummary($fresh)['available_to_settle']
                    : (float) $fresh->remaining_amount;

                if ($remaining <= 0) {
                    return;
                }

                $existing = FinancialReceipt::where('request_key', $rowKey)->first();
                $receipt = FinancialReceiptService::recordFor(
                    FinancialReceipt::SOURCE_PAYROLL_COLLECTION,
                    (int) $fresh->id,
                    [
                        'request_key' => $rowKey,
                        'amount' => $remaining,
                        'payment_method' => $paymentMethod,
                        'collector_employee_id' => $collectorEmployeeId,
                        'notes' => $fresh->notes,
                    ],
                );

                if ($existing) {
                    $result['already_executed'][] = ['employee_id' => $empId, 'record_id' => $fresh->id, 'receipt_id' => $receipt->id];
                } elseif ($receipt->status === FinancialReceiptStatus::PENDING_CONFIRMATION) {
                    $result['pending'][] = ['employee_id' => $empId, 'record_id' => $fresh->id, 'receipt_id' => $receipt->id];
                } else {
                    $result['executed'][] = ['employee_id' => $empId, 'record_id' => $fresh->id, 'receipt_id' => $receipt->id];
                }

                return;
            }

            $remaining = $fresh->isManaged()
                ? (float) PayrollRecordFinancialService::payrollSummary($fresh)['available_for_disbursement']
                : (float) $fresh->remaining_amount;

            if ($remaining <= 0) {
                $reservedKeys = collect($fresh->metadata['linked_collection_deductions'] ?? [])
                    ->where('status', 'reserved')
                    ->keys()
                    ->all();

                if ($reservedKeys !== []) {
                    PayrollDeductionSettlementService::confirmBatch($fresh, $reservedKeys, null, true);
                    $result['executed'][] = ['employee_id' => $empId, 'record_id' => $fresh->id];
                }

                return;
            }

            $disbursement = PayrollDisbursementService::disburse($fresh, [
                'request_key' => $rowKey,
                'amount' => $remaining,
                'payment_date' => now()->toDateString(),
                'payment_method' => $paymentMethod,
                'notes' => $fresh->notes,
                'confirm_reserved_deductions' => true,
            ]);

            if (! empty($disbursement['already_executed'])) {
                $result['already_executed'][] = ['employee_id' => $empId, 'record_id' => $fresh->id];
            } elseif ($disbursement['status'] === 'pending_confirmation') {
                $result['pending'][] = ['employee_id' => $empId, 'record_id' => $fresh->id];
            } else {
                $result['executed'][] = ['employee_id' => $empId, 'record_id' => $fresh->id];
            }
        } catch (\Throwable $e) {
            $result['failed'][] = [
                'employee_id' => $empId,
                'record_id' => $record->id,
                'reason' => $e->getMessage(),
            ];
        }
    }

    /**
     * Update row and totals when an employee checkbox is toggled.
     */
    public static function applyEmployeeCheck(array &$rows, array $checkedEmployees, int $employeeId): array
    {
        $totalPaid = 0.0;
        $totalPending = 0.0;

        foreach ($rows as $row) {
            $totalPaid += (float) ($row['paid_amount'] ?? 0.0);
            $totalPending += (float) ($row['remaining_amount'] ?? 0.0);
        }

        return [
            'totalPaidAmount' => round($totalPaid, 2),
            'totalPendingAmount' => round($totalPending, 2),
        ];
    }

    /**
     * Recalculate totals without mutating payment status from checkbox selection.
     */
    public static function applyCheckAll(array &$rows, bool $checkState): array
    {
        $totalPaid = 0.0;
        $totalPending = 0.0;

        foreach ($rows as $row) {
            $totalPaid += (float) ($row['paid_amount'] ?? 0.0);
            $totalPending += (float) ($row['remaining_amount'] ?? 0.0);
        }

        return [
            'totalPaidAmount' => round($totalPaid, 2),
            'totalPendingAmount' => round($totalPending, 2),
        ];
    }

    /**
     * Retrieve or instantiate a new PayrollRecord for single employee edit modal.
     */
    public static function findOrCreateEmployeeRecord(
        int $employeeId,
        string $operationType,
        string $payrollMonth,
        ?string $note = null
    ): ?PayrollRecord {
        $c = Carbon::parse($payrollMonth ?: now());
        $actor = auth()->user();

        $recordQuery = PayrollRecord::where('employee_id', $employeeId)
            ->where('operation_type', $operationType)
            ->whereYear('payroll_month', $c->year)
            ->whereMonth('payroll_month', $c->month);

        if ($actor) {
            static::scopePayrollQuery($recordQuery);
        }

        $record = $recordQuery->first();

        if ($record) {
            if ($actor && ! Gate::forUser($actor)->allows('view', $record)) {
                throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
            }

            return $record;
        }

        if ($actor && ! Gate::forUser($actor)->allows('create', PayrollRecord::class)) {
            throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
        }

        $empQuery = Employee::query()->whereKey($employeeId);
        if ($actor) {
            static::scopePayrollQuery($empQuery);
        }

        $emp = $empQuery->first();
        if (! $emp || empty($emp->company_id)) {
            return null;
        }

        if ($operationType === 'collection') {
            return PayrollRecord::create([
                'company_id' => $emp->company_id,
                'employee_id' => $emp->id,
                'operation_type' => 'collection',
                'payroll_month' => $c->copy()->startOfMonth()->toDateString(),
                'record_date' => now()->toDateString(),
                'basic_salary' => 0,
                'overtime_amount' => 0,
                'rewards_amount' => 0,
                'additional_amount' => 0,
                'advance_deduction' => 0,
                'absence_deduction' => 0,
                'deduction_amount' => 0,
                'net_amount' => 0,
                'paid_amount' => 0,
                'remaining_amount' => 0,
                'payment_status' => PaymentStatus::UNPAID,
                'notes' => $note,
                'created_by' => auth()->id(),
            ]);
        }

        if ($operationType === 'payroll') {
            return PayrollEntitlementService::upsertMonthlyPayroll($emp->id, $payrollMonth, [
                'only_if_missing' => true,
                'skip_if_financially_impacted' => true,
                'return_record_when_protected' => true,
                'notes' => $note,
            ]);
        }

        $fin = PayrollCalculationService::resolveEmployeePayrollData($emp, null, $payrollMonth);
        $financials = PayrollCalculationService::calculateEmployeeFinancials($emp->id, $payrollMonth);

        return PayrollRecord::create([
            'company_id' => $emp->company_id,
            'employee_id' => $emp->id,
            'operation_type' => $operationType,
            'payroll_month' => $c->copy()->startOfMonth()->toDateString(),
            'record_date' => now()->toDateString(),
            'basic_salary' => $fin['basic_salary'],
            'overtime_amount' => (float) ($financials['overtime_amount'] ?? 0),
            'rewards_amount' => (float) ($financials['rewards_amount'] ?? 0),
            'additional_amount' => $fin['additional_amount'],
            'advance_deduction' => (float) ($financials['advance_deduction'] ?? 0),
            'absence_deduction' => (float) ($financials['absence_deduction'] ?? 0),
            'deduction_amount' => $fin['deduction_amount'],
            'metadata' => $financials['metadata'] ?? null,
            'net_amount' => $fin['net_amount'],
            'paid_amount' => $fin['paid_amount'],
            'remaining_amount' => $fin['remaining_amount'],
            'payment_status' => $fin['payment_status'],
            'notes' => $note,
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * Delete an employee payroll record and its linked payments.
     */
    public static function deleteEmployeeRecord(
        int $employeeId,
        string $operationType,
        string $payrollMonth,
        ?int $recordId = null
    ): bool {
        $actor = auth()->user();
        $c = Carbon::parse($payrollMonth ?: now());

        $recordQuery = PayrollRecord::query()
            ->where('employee_id', $employeeId)
            ->where('operation_type', $operationType)
            ->whereYear('payroll_month', $c->year)
            ->whereMonth('payroll_month', $c->month);

        if ($recordId) {
            $recordQuery->whereKey($recordId);
        }

        if ($actor) {
            static::scopePayrollQuery($recordQuery);
        }

        return DB::transaction(function () use ($recordQuery, $actor): bool {
            $record = $recordQuery->lockForUpdate()->first();

            if (! $record) {
                return false;
            }

            if ($actor && ! Gate::forUser($actor)->allows('delete', $record)) {
                throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
            }

            return (bool) $record->delete();
        });
    }

    /**
     * Retrieve all available fiscal years present in payroll records.
     */
    public static function getAvailablePayrollYears(?int $companyId = null, ?array $companyIds = null): array
    {
        $query = PayrollRecord::query();

        static::scopePayrollQuery($query);

        if ($companyId) {
            $query->where('company_id', $companyId);
        } elseif (! empty($companyIds)) {
            $query->whereIn('company_id', $companyIds);
        }

        $dbYears = $query->selectRaw('DISTINCT YEAR(payroll_month) as yr')
            ->whereNotNull('payroll_month')
            ->pluck('yr')
            ->map(fn ($y) => (int) $y)
            ->filter(fn ($y) => $y > 2000)
            ->values()
            ->toArray();

        $currentYear = (int) now()->format('Y');

        // Always include a continuous range of years around the current year (e.g. 3 years back, 2 years forward) + all DB years
        $rangeYears = range($currentYear - 3, $currentYear + 2);
        $allYears = array_unique(array_merge($dbYears, $rangeYears));
        rsort($allYears);

        return array_values($allYears);
    }

    /**
     * Retrieve aggregated monthly folder files for a given fiscal year and operation type.
     */
    public static function getArchivedMonthsSummary(
        int $year,
        string $operationType = 'payroll',
        ?int $companyId = null,
        ?array $companyIds = null
    ): array {
        $query = PayrollRecord::query()
            ->where('operation_type', $operationType)
            ->whereYear('payroll_month', $year);

        static::scopePayrollQuery($query);

        if ($companyId) {
            $query->where('company_id', $companyId);
        } elseif (! empty($companyIds)) {
            $query->whereIn('company_id', $companyIds);
        }

        $records = self::selectSavedAmounts($query)->selectRaw('
            MONTH(payroll_month) as m,
            DATE_FORMAT(payroll_month, "%Y-%m") as month_key,
            COUNT(id) as total_employees,
            SUM(CASE WHEN operation_type = ? AND JSON_SEARCH(metadata, \'one\', \'confirmed\', NULL, \'$.linked_collection_deductions.*.status\') IS NOT NULL
                THEN GREATEST(paid_amount, net_amount - remaining_amount) ELSE paid_amount END) as total_settled,
            SUM(CASE WHEN remaining_amount <= 0 AND (
                paid_amount > 0 OR (operation_type = ? AND payment_status = ? AND (
                    JSON_SEARCH(metadata, \'one\', \'confirmed\', NULL, \'$.linked_collection_deductions.*.status\') IS NOT NULL
                    OR CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata, \'$.collected_deduction\')) AS DECIMAL(15,2)) > 0
                ))
            ) THEN 1 ELSE 0 END) as paid_count
        ', ['payroll', 'payroll', PaymentStatus::PAID->value])
            ->groupBy('m', 'month_key')
            ->orderBy('m', 'asc')
            ->get();

        $result = [];
        foreach ($records as $rec) {
            $m = (int) $rec->m;
            $monthKey = $rec->month_key;
            $monthName = self::getArabicMonthName($m);
            $totalEmployees = (int) $rec->total_employees;
            $totalNet = (float) $rec->total_net;
            $totalPaid = (float) $rec->total_paid;
            $totalRemaining = (float) $rec->total_remaining;
            $paidCount = (int) $rec->paid_count;
            $unpaidCount = max(0, $totalEmployees - $paidCount);

            $settledAmount = max(0.0, min($totalNet, (float) $rec->total_settled));
            $completionRate = $totalNet > 0 ? round(($settledAmount / $totalNet) * 100, 1) : ($paidCount > 0 ? 100 : 0);
            $isFullyPaid = $totalRemaining <= 0 && $paidCount > 0;

            $opLabel = $operationType === 'payroll'
                ? __('finance.payroll_records.sheet.op_payroll')
                : __('finance.payroll_records.sheet.op_collection');
            $title = "{$opLabel} {$monthName} {$year}";

            $result[] = [
                'month_num' => $m,
                'month_key' => $monthKey,
                'month_name' => $monthName,
                'year' => $year,
                'title' => $title,
                'operation_type' => $operationType,
                'total_employees' => $totalEmployees,
                'total_net' => $totalNet,
                'total_paid' => $totalPaid,
                'total_remaining' => $totalRemaining,
                'paid_count' => $paidCount,
                'unpaid_count' => $unpaidCount,
                'completion_rate' => $completionRate,
                'is_fully_paid' => $isFullyPaid,
            ];
        }

        return $result;
    }

    /**
     * Map integer month (1..12) to Arabic month name.
     */
    public static function getArabicMonthName(int $month): string
    {
        $months = [
            1 => 'يناير',
            2 => 'فبراير',
            3 => 'مارس',
            4 => 'أبريل',
            5 => 'مايو',
            6 => 'يونيو',
            7 => 'يوليو',
            8 => 'أغسطس',
            9 => 'سبتمبر',
            10 => 'أكتوبر',
            11 => 'نوفمبر',
            12 => 'ديسمبر',
        ];

        return $months[$month] ?? (string) $month;
    }
}
