<?php

namespace App\Services\Payroll\Sheet;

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
        return self::paymentTotals($rows);
    }

    /**
     * Recalculate totals without mutating payment status from checkbox selection.
     */
    public static function applyCheckAll(array &$rows, bool $checkState): array
    {
        return self::paymentTotals($rows);
    }

    private static function paymentTotals(array $rows): array
    {
        $totals = PayrollSheetCalculations::calculateTotals($rows);

        return [
            'totalPaidAmount' => $totals['totalPaidAmount'],
            'totalPendingAmount' => $totals['totalPendingAmount'],
        ];
    }
}
