<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\PaymentStatus;
use App\Models\Employee;
use App\Models\Guarantor;
use App\Models\Payroll\PayrollRecord;
use App\Services\HijriDateService;
use App\Services\Payroll\PayrollBeneficiaryCategoryService;
use App\Services\Payroll\PayrollCalculationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class PayrollSheetBuilder
{
    /**
     * Build employee rows and summary metrics for the interactive payroll / collection sheet.
     */
    public static function buildSheetData(
        array $filters,
        array $deletedEmployeeIds = [],
        array $checkedEmployees = [],
        array $notes = []
    ): array {
        $operationType = $filters['operationType'] ?? 'payroll';
        PayrollSheetScope::assertOperationType($operationType);
        $paymentScope = $filters['paymentScope'] ?? 'all';
        $payrollMonth = $filters['payrollMonth'] ?? now()->format('Y-m');
        $category = PayrollBeneficiaryCategoryService::assertValid($filters['nationalityScope'] ?? 'saudi');
        $query = static::employeeQuery($filters);
        $employees = $query->get();

        $monthDate = Carbon::parse($payrollMonth ?: now())->startOfMonth();
        $year = $monthDate->year;
        $month = $monthDate->month;

        $employeeIds = $employees->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $existingRecordsByEmployee = $employeeIds === []
            ? collect()
            : PayrollRecord::query()
                ->with('payments')
                ->when($operationType === 'collection', fn ($query) => $query
                    ->with('financialReceipts:id,source_id,company_id,source_type,payment_method,status,metadata'))
                ->whereIn('employee_id', $employeeIds)
                ->where('operation_type', $operationType)
                ->whereYear('payroll_month', $year)
                ->whereMonth('payroll_month', $month)
                ->get()
                ->keyBy(fn (PayrollRecord $record): string => $record->employee_id.':'.$record->company_id);

        $existingRecordIds = $existingRecordsByEmployee->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $underApprovalByRecordId = $operationType === 'payroll'
            ? PayrollSheetScope::pendingApprovalAmounts($existingRecordIds)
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

            try {
                $payrollData = static::resolveRowData($emp, $existing, $operationType, $payrollMonth);
            } catch (ValidationException $e) {
                $skippedEmployees[] = [
                    'employee_id' => $emp->id,
                    'employee_number' => $emp->employee_number,
                    'name' => $emp->user?->name ?? ('#'.$emp->id),
                    'message' => $e->getMessage(),
                ];

                continue;
            }

            $allRows[] = static::buildRow($emp, $existing, $payrollData, $operationType, $monthDate->toDateString(), $category, $underApprovalByRecordId, $checkedEmployees, $notes);
        }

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

    private static function employeeQuery(array $filters): Builder
    {
        $filterMode = $filters['filterMode'] ?? 'single_company';
        $selectedCompanyId = $filters['selectedCompanyId'] ?? null;
        $selectedCompanyIds = $filters['selectedCompanyIds'] ?? [];
        $selectedGuarantorId = $filters['selectedGuarantorId'] ?? null;
        $selectedGuarantor = $filters['selectedGuarantor'] ?? null;
        $employeeScope = $filters['employeeScope'] ?? 'all';
        $selectedEmployeeId = $filters['selectedEmployeeId'] ?? null;
        $searchQuery = trim($filters['searchQuery'] ?? '');
        $nationalityScope = $filters['nationalityScope'] ?? 'saudi';
        $query = Employee::query()
            ->where('status', 'active')
            ->whereHas('company')
            ->with(['user', 'company', 'branch', 'details.guarantor']);

        // Scope by beneficiary category (Saudi / Owner / Foreign)
        PayrollBeneficiaryCategoryService::applyScope($query, $nationalityScope);

        PayrollSheetScope::apply($query);

        // 1. Filter by Mode
        if ($filterMode === 'single_company') {
            $query->where('company_id', $selectedCompanyId ?: 0);
            if ($employeeScope === 'specific' && $selectedEmployeeId) {
                $query->where('id', $selectedEmployeeId);
            }
        } elseif ($filterMode === 'multiple_companies') {
            $query->whereIn('company_id', $selectedCompanyIds);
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
        } else {
            $query->whereRaw('1 = 0');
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

        return $query;
    }

    private static function resolveRowData(Employee $emp, ?PayrollRecord $existing, string $operationType, string $payrollMonth): array
    {
        if ($operationType === 'collection' && ! $existing) {
            return [
                'basic_salary' => 0.0,
                'additional_amount' => 0.0,
                'deduction_amount' => 0.0,
                'collected_deduction' => 0.0,
                'collection_notes' => '',
                'net_amount' => 0.0,
                'paid_amount' => 0.0,
                'remaining_amount' => 0.0,
                'deduction_reserved' => 0.0,
                'pending_receipts' => 0.0,
                'available_to_settle' => 0.0,
                'payment_status' => PaymentStatus::UNPAID,
                'record_number' => '',
                'notes' => '',
            ];
        }

        return PayrollCalculationService::resolveEmployeePayrollData($emp, $existing, $payrollMonth, true);
    }

    private static function buildRow(Employee $emp, ?PayrollRecord $existing, array $payrollData, string $operationType, string $monthDate, string $category, array $underApprovalByRecordId, array &$checkedEmployees, array &$notes): array
    {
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
        $canRecollect = $operationType === 'collection' && $isProtected && ! $hasActiveApproval
            && $availableForAction > 0 && $underApproval <= 0 && PayrollCollectionPreview::onlyRejectedTransfers($existing);
        $canSelectForAction = $operationType === 'collection'
            ? $availableForAction > 0 && (! $isProtected || $canRecollect)
            : $availableForAction > 0 || ($reservedDeduction > 0 && ! $hasActiveApproval);

        if (! $canSelectForAction || ! array_key_exists($emp->id, $checkedEmployees)) {
            $checkedEmployees[$emp->id] = false;
        }

        $effectivePaid = $paid;
        $effectiveRemaining = $remaining;
        $isRowPaid = $isPaid;

        $otherParts = [];
        if ($additional > 0) {
            $otherParts[] = '+'.number_format($additional, 2);
        }
        if ($deductions > 0) {
            $otherParts[] = '-'.number_format($deductions, 2);
        }
        $otherAmount = ! empty($otherParts) ? implode(' / ', $otherParts) : '—';

        return [
            'employee_id' => $emp->id,
            'company_id' => (int) $emp->company_id,
            'operation_type' => $operationType,
            'payroll_month' => $monthDate,
            'beneficiary_category' => $category,
            ...static::employeeDisplayFields($emp),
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
            'can_recollect' => $canRecollect,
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

    private static function employeeDisplayFields(Employee $emp): array
    {
        $iqamaNumber = $emp->details?->iqama_number ?: $emp->details?->national_id ?: '—';
        $iqamaExpiryGregorian = $emp->details?->iqama_expiry ? Carbon::parse($emp->details->iqama_expiry)->format('Y/m/d') : '—';
        $iqamaExpiryHijri = $emp->details?->iqama_expiry ? HijriDateService::toHijriNumeric($emp->details->iqama_expiry) : '—';
        $phone = $emp->user?->phone ?: ($emp->details?->emergency_contact_phone ?: '—');

        return [
            'name' => $emp->user?->name ?? __('finance.payroll_records.sheet.fallback_employee_name', ['id' => $emp->id]),
            'email' => $emp->user?->email,
            'phone' => $phone,
            'iqama_number' => $iqamaNumber,
            'iqama_expiry_gregorian' => $iqamaExpiryGregorian,
            'iqama_expiry_hijri' => $iqamaExpiryHijri,
            'employee_number' => $emp->employee_number ?? ('EMP-'.$emp->id),
            'company_name' => $emp->company?->trade_name ?? '—',
            'branch_name' => $emp->branch?->name ?? null,
            'sponsor_name' => $emp->details?->guarantor?->name ?? $emp->details?->sponsor_name ?? '—',
        ];
    }
}
