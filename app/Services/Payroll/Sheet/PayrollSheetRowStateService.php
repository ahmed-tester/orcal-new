<?php

namespace App\Services\Payroll\Sheet;

use App\Models\Employee;

class PayrollSheetRowStateService
{
    public static function normalizeNote(mixed $note): string
    {
        $note = (string) ($note ?? '');

        return trim($note) === '' ? '' : $note;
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
}
