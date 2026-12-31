<?php

namespace App\Services\Payroll;

use App\Enums\PaymentStatus;
use App\Enums\Payroll\FinancialApprovalItemStatus;
use App\Enums\Payroll\FinancialApprovalStatus;
use App\Models\Payroll\FinancialApprovalRequestItem;
use App\Models\Payroll\PayrollRecord;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

final class EligiblePayrollQuery
{
    /**
     * Batch-load eligible payroll records for selected collection sheet rows without N+1 queries.
     *
     * @param  array<int, array{employee_id: int, company_id: int}>  $targets
     * @return array<string, list<array{
     *     id: int,
     *     record_number: string,
     *     payroll_month: string,
     *     available_halalas: int,
     *     available_formatted: string,
     *     existing_reserved_count: int,
     *     existing_reserved_halalas: int,
     *     label: string,
     * }>>
     */
    public static function forTargets(array $targets, ?User $user = null): array
    {
        $user = $user ?? auth()->user();
        if (! $user || $targets === []) {
            return [];
        }

        $auth = app(CompanyAuthorizationService::class);
        if (! $auth->canAccessAnyCompanyFor($user, 'disburse_payroll_salary', fresh: true)) {
            return [];
        }

        $freshUser = $user->fresh();
        if (! $freshUser) {
            return [];
        }

        $employeeIds = [];
        $companyIds = [];
        $pairLookup = [];
        foreach ($targets as $target) {
            $empId = (int) ($target['employee_id'] ?? 0);
            $compId = (int) ($target['company_id'] ?? 0);
            if ($empId <= 0 || $compId <= 0) {
                continue;
            }
            $employeeIds[$empId] = $empId;
            $companyIds[$compId] = $compId;
            $pairLookup[$empId.':'.$compId] = true;
        }

        if ($pairLookup === []) {
            return [];
        }

        /** @var Collection<int, PayrollRecord> $candidates */
        $candidates = PayrollRecord::query()
            ->with(['payments', 'employee:id,company_id,branch_id'])
            ->where('operation_type', 'payroll')
            ->whereIn('employee_id', array_values($employeeIds))
            ->whereIn('company_id', array_values($companyIds))
            ->where('payment_status', '!=', PaymentStatus::PAID->value)
            ->orderByDesc('payroll_month')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (PayrollRecord $record): bool => isset($pairLookup[$record->employee_id.':'.$record->company_id]))
            ->values();

        if ($candidates->isEmpty()) {
            return [];
        }

        $activeApprovalIds = FinancialApprovalRequestItem::query()
            ->whereIn('payroll_record_id', $candidates->pluck('id')->all())
            ->where('status', FinancialApprovalItemStatus::PENDING->value)
            ->whereHas('request', fn ($query) => $query->whereIn('status', [
                FinancialApprovalStatus::PENDING_TREASURY->value,
                FinancialApprovalStatus::PENDING_MANAGER->value,
            ]))
            ->pluck('payroll_record_id')
            ->map(fn ($id): int => (int) $id)
            ->flip()
            ->all();

        $grouped = [];
        $authCache = [];
        foreach ($candidates as $payroll) {
            if (isset($activeApprovalIds[(int) $payroll->id])) {
                continue;
            }

            if (! self::isManagedEligible($payroll)) {
                continue;
            }

            $meta = is_array($payroll->metadata) ? $payroll->metadata : [];
            $snapshot = $meta['branch_id_snapshot'] ?? null;
            $resolvedBranchId = (is_numeric($snapshot) && (int) $snapshot > 0)
                ? (int) $snapshot
                : ($payroll->employee?->branch_id !== null ? (int) $payroll->employee->branch_id : null);
            $authKey = $payroll->company_id.':'.($resolvedBranchId ?? 'null');
            if (! array_key_exists($authKey, $authCache)) {
                $authCache[$authKey] = $auth->can($freshUser, 'disburse_payroll_salary', $payroll);
            }

            if (! $authCache[$authKey]) {
                continue;
            }

            $summary = PayrollRecordFinancialService::payrollSummary($payroll, useLoadedRelations: true);
            $availableHalalas = (int) round(((float) $summary['available_for_disbursement']) * 100);
            if ($availableHalalas <= 0) {
                continue;
            }

            $linkedReserved = collect($payroll->metadata['linked_collection_deductions'] ?? [])
                ->where('status', 'reserved');
            $existingReservedCount = $linkedReserved->count();
            $existingReservedHalalas = (int) round(((float) $linkedReserved->sum('amount')) * 100);

            $monthStr = Carbon::parse($payroll->payroll_month)->format('Y-m');
            $formatted = number_format($availableHalalas / 100, 2);
            $pairKey = $payroll->employee_id.':'.$payroll->company_id;

            $grouped[$pairKey][] = [
                'id' => (int) $payroll->id,
                'record_number' => (string) $payroll->record_number,
                'payroll_month' => $monthStr,
                'available_halalas' => $availableHalalas,
                'available_formatted' => $formatted,
                'existing_reserved_count' => $existingReservedCount,
                'existing_reserved_halalas' => $existingReservedHalalas,
                'label' => $payroll->record_number.' ('.$monthStr.') — '.__('financial.payroll_actions.available_for_disbursement_label', ['amount' => $formatted]),
            ];
        }

        return $grouped;
    }

    /**
     * Load eligible payroll select options for a single collection record (used by Historical Archive actions).
     *
     * @return array<int, string>
     */
    public static function optionsForCollection(PayrollRecord $collection, ?User $user = null): array
    {
        if (! $collection->isCollection()) {
            return [];
        }

        $pairKey = $collection->employee_id.':'.$collection->company_id;
        $rows = self::forTargets([
            [
                'employee_id' => (int) $collection->employee_id,
                'company_id' => (int) $collection->company_id,
            ],
        ], $user)[$pairKey] ?? [];

        $options = [];
        foreach ($rows as $row) {
            $options[$row['id']] = $row['label'];
        }

        return $options;
    }

    public static function isManagedEligible(PayrollRecord $payroll): bool
    {
        if ($payroll->isManaged()) {
            return true;
        }

        $meta = $payroll->metadata ?? [];
        $hasPayments = $payroll->relationLoaded('payments')
            ? $payroll->payments->isNotEmpty()
            : $payroll->payments()->exists();

        return ! ((float) $payroll->paid_amount > 0
            || $hasPayments
            || $payroll->payment_status === PaymentStatus::PAID
            || $payroll->payment_status === PaymentStatus::PARTIALLY_PAID
            || ! empty($meta['reversed_at'])
            || ! empty($meta['salary_deduction_allocations'])
            || ! empty($meta['linked_collection_deductions'])
            || ! empty($meta['pending_bank_transfers']));
    }
}
