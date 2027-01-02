<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\Payroll\PayrollRowUpdateStatus;
use App\Services\Payroll\PayrollEntitlementCalculator;

final class PayrollSheetCalculations
{
    /**
     * Recalculate a single interactive sheet row after changing its base/collection amount.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function applyRowAmount(array $row, float $amount, string $operationType): array
    {
        $collection = $operationType === 'collection';
        $paid = (float) ($row['original_paid_amount'] ?? 0);
        if ($collection) {
            $row['basic_salary'] = $row['additional_amount'] = $row['deduction_amount'] = 0.0;
            $row['net_amount'] = $amount;
            $row['remaining_amount'] = max(0.0, round($amount - $paid, 2));
        } else {
            $row['basic_salary'] = $amount;
            $totals = PayrollEntitlementCalculator::computeTotals(
                $amount, (float) ($row['additional_amount'] ?? 0), (float) ($row['deduction_amount'] ?? 0), $paid
            );
            $row['net_amount'] = $totals['net_amount'];
            $row['remaining_amount'] = $totals['remaining_amount'];
        }

        $row['paid_amount'] = $paid;
        $reserved = (float) ($row['reserved_deduction_amount'] ?? 0);
        $pending = (float) ($row['under_approval_amount'] ?? 0);
        $row['available_for_action'] = self::availableAfterApproval($row['remaining_amount'] - $reserved, $pending);
        $row['can_select_for_action'] = self::canSelect(
            $operationType, $row['available_for_action'], $reserved,
            $row['has_active_approval'] ?? ($pending > 0), ! empty($row['is_protected']), ! empty($row['can_recollect'])
        );

        return $row;
    }

    public static function availableAfterApproval(float $unreserved, float $pending): float
    {
        return round(max(0.0, $unreserved - $pending), 2);
    }

    public static function canSelect(string $operationType, float $available, float $reserved, bool $activeApproval, bool $protected, bool $canRecollect): bool
    {
        return $operationType === 'collection'
            ? $available > 0 && (! $protected || $canRecollect)
            : $available > 0 || ($reserved > 0 && ! $activeApproval);
    }

    /**
     * Apply a bulk amount across all eligible (non-conflicted, non-protected) sheet rows.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, int|string>  $conflictedEmployeeIds
     */
    public static function applyBulkAmount(
        array $rows,
        PayrollSheetAmount $amount,
        string $operationType,
        array $conflictedEmployeeIds = [],
    ): PayrollBulkUpdateResult {
        $rounded = $amount->value;
        $conflictedLookup = self::conflictedLookup($conflictedEmployeeIds);
        $updatedCount = 0;
        $skippedProtectedCount = 0;
        $skippedConflictCount = 0;

        foreach ($rows as &$row) {
            if (isset($conflictedLookup[(int) ($row['employee_id'] ?? 0)])) {
                $skippedConflictCount++;

                continue;
            }
            if (! empty($row['is_protected'])) {
                $skippedProtectedCount++;

                continue;
            }

            $row = self::applyRowAmount($row, $rounded, $operationType);
            $updatedCount++;
        }
        unset($row);

        return new PayrollBulkUpdateResult($rows, $rounded, $updatedCount, $skippedProtectedCount, $skippedConflictCount);
    }

    /**
     * Update a single employee row amount unless conflicted or financially protected.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, int|string>  $conflictedEmployeeIds
     * @return array{status: PayrollRowUpdateStatus, rows: array<int, array<string, mixed>>}
     */
    public static function updateRowAmount(
        array $rows,
        int $employeeId,
        mixed $newAmount,
        string $operationType,
        array $conflictedEmployeeIds = [],
    ): array {
        $conflictedLookup = self::conflictedLookup($conflictedEmployeeIds);
        if (isset($conflictedLookup[$employeeId])) {
            return ['status' => PayrollRowUpdateStatus::CONFLICTED, 'rows' => $rows];
        }

        $amount = PayrollSheetAmount::parse($newAmount);
        if ($amount === null) {
            return ['status' => PayrollRowUpdateStatus::INVALID, 'rows' => $rows];
        }
        foreach ($rows as &$row) {
            if ((int) ($row['employee_id'] ?? 0) === $employeeId) {
                if (! empty($row['is_protected'])) {
                    return ['status' => PayrollRowUpdateStatus::PROTECTED_ROW, 'rows' => $rows];
                }

                $row = self::applyRowAmount($row, $amount->value, $operationType);
                unset($row);

                return ['status' => PayrollRowUpdateStatus::UPDATED, 'rows' => $rows];
            }
        }
        unset($row);

        return ['status' => PayrollRowUpdateStatus::NOT_FOUND, 'rows' => $rows];
    }

    /**
     * Toggle selection state for one employee row.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int|string, mixed>  $checkedEmployees
     * @param  array<int, int|string>  $conflictedEmployeeIds
     * @return array<int|string, mixed>
     */
    public static function toggleEmployeeCheck(
        array $rows,
        array $checkedEmployees,
        int $employeeId,
        array $conflictedEmployeeIds = [],
    ): array {
        $conflictedLookup = self::conflictedLookup($conflictedEmployeeIds);
        $row = null;
        foreach ($rows as $item) {
            if ((int) $item['employee_id'] === $employeeId) {
                $row = $item;
                break;
            }
        }
        if (! $row || empty($row['can_select_for_action']) || isset($conflictedLookup[$employeeId])) {
            unset($checkedEmployees[$employeeId]);

            return $checkedEmployees;
        }

        $checkedEmployees[$employeeId] = ! ($checkedEmployees[$employeeId] ?? false);

        return $checkedEmployees;
    }

    /**
     * Toggle selection state across all loaded sheet rows.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int|string, mixed>  $checkedEmployees
     * @param  array<int, int|string>  $conflictedEmployeeIds
     * @return array<int|string, mixed>
     */
    public static function toggleCheckAll(
        array $rows,
        array $checkedEmployees,
        bool $checkState,
        array $conflictedEmployeeIds = [],
    ): array {
        $conflictedLookup = self::conflictedLookup($conflictedEmployeeIds);

        foreach ($rows as $row) {
            $empId = (int) ($row['employee_id'] ?? 0);
            $canSelect = ! empty($row['can_select_for_action']) && ! isset($conflictedLookup[$empId]);
            $checkedEmployees[$empId] = $checkState && $canSelect;
        }

        return $checkedEmployees;
    }

    /**
     * Aggregate summary KPI totals from the current interactive sheet rows as a typed DTO.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public static function totals(array $rows): PayrollSheetTotals
    {
        $totalBasic = 0.0;
        $totalAdditional = 0.0;
        $totalDeduction = 0.0;
        $totalNet = 0.0;
        $totalPaid = 0.0;
        $totalPending = 0.0;
        $totalUnderApproval = 0.0;
        $totalCashCollected = 0.0;
        $totalDeductionReserved = 0.0;
        $totalDeductionSettled = 0.0;
        $totalAvailableForAction = 0.0;

        foreach ($rows as $row) {
            $totalBasic += (float) ($row['basic_salary'] ?? 0);
            $totalAdditional += (float) ($row['additional_amount'] ?? 0);
            $totalDeduction += (float) ($row['deduction_amount'] ?? 0);
            $totalNet += (float) ($row['net_amount'] ?? 0);
            $totalPaid += (float) ($row['paid_amount'] ?? 0);
            $totalPending += (float) ($row['remaining_amount'] ?? 0);
            $totalUnderApproval += (float) ($row['under_approval_amount'] ?? 0);
            $totalCashCollected += (float) ($row['receipt_received_amount'] ?? 0);
            $totalDeductionReserved += (float) ($row['reserved_deduction_amount'] ?? 0);
            $totalDeductionSettled += (float) ($row['deduction_settled_amount'] ?? 0);
            $totalAvailableForAction += (float) ($row['available_for_action'] ?? 0);
        }

        return new PayrollSheetTotals(
            employees: count($rows),
            basic: round($totalBasic, 2),
            additional: round($totalAdditional, 2),
            deduction: round($totalDeduction, 2),
            net: round($totalNet, 2),
            paid: round($totalPaid, 2),
            pending: round($totalPending, 2),
            underApproval: round($totalUnderApproval, 2),
            cashCollected: round($totalCashCollected, 2),
            deductionReserved: round($totalDeductionReserved, 2),
            deductionSettled: round($totalDeductionSettled, 2),
            availableForAction: round($totalAvailableForAction, 2),
        );
    }

    /**
     * Aggregate summary KPI totals from the current interactive sheet rows.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{
     *     totalBasicAmount: float,
     *     totalAdditionalAmount: float,
     *     totalDeductionAmount: float,
     *     totalNetAmount: float,
     *     totalPaidAmount: float,
     *     totalPendingAmount: float,
     *     totalUnderApprovalAmount: float,
     * }
     */
    public static function calculateTotals(array $rows): array
    {
        $totals = self::totals($rows);

        return [
            'totalBasicAmount' => $totals->basic,
            'totalAdditionalAmount' => $totals->additional,
            'totalDeductionAmount' => $totals->deduction,
            'totalNetAmount' => $totals->net,
            'totalPaidAmount' => $totals->paid,
            'totalPendingAmount' => $totals->pending,
            'totalUnderApprovalAmount' => $totals->underApproval,
        ];
    }

    /**
     * Recalculate selected row count and actionable amount while pruning conflicted selections.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int|string, mixed>  $checkedEmployees
     * @param  array<int, int|string>  $conflictedEmployeeIds
     */
    public static function calculateSelection(
        array $rows,
        array $checkedEmployees,
        array $conflictedEmployeeIds = [],
    ): PayrollSelectionResult {
        $conflictedLookup = self::conflictedLookup($conflictedEmployeeIds);
        $selected = [];
        $count = 0;
        $amount = 0.0;

        foreach ($rows as $row) {
            $empId = (int) ($row['employee_id'] ?? 0);
            if ($empId <= 0 || isset($conflictedLookup[$empId])) {
                continue;
            }

            $selected[$empId] = ! empty($checkedEmployees[$empId]) && ! empty($row['can_select_for_action']);
            if (! $selected[$empId]) {
                continue;
            }

            $available = round(max(0.0, (float) ($row['available_for_action'] ?? 0.0)), 2);
            $count++;
            $amount += $available;
        }

        return new PayrollSelectionResult($selected, $count, round($amount, 2));
    }

    /**
     * @param  array<int, int|string>  $employeeIds
     * @return array<int, true>
     */
    private static function conflictedLookup(array $employeeIds): array
    {
        $lookup = [];
        foreach ($employeeIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $lookup[$intId] = true;
            }
        }

        return $lookup;
    }
}
