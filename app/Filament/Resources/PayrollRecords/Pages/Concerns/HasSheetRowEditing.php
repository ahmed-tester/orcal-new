<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use App\Enums\Payroll\PayrollRowUpdateStatus;
use App\Filament\Components\PayrollSheetNotification;
use App\Services\Payroll\Sheet\PayrollSheetAmount;
use App\Services\Payroll\Sheet\PayrollSheetCalculations;
use Filament\Notifications\Notification;

trait HasSheetRowEditing
{
    public function toggleEmployeeCheck(int $employeeId): void
    {
        $this->checkedEmployees = PayrollSheetCalculations::toggleEmployeeCheck(
            $this->employeeRows,
            $this->checkedEmployees,
            $employeeId,
            array_keys($this->getConflictedSheetEditsProperty()),
        );
        $this->recalculateSelectionTotals();
    }

    public function toggleCheckAll(bool $checkState): void
    {
        $this->checkedEmployees = PayrollSheetCalculations::toggleCheckAll(
            $this->employeeRows,
            $this->checkedEmployees,
            $checkState,
            array_keys($this->getConflictedSheetEditsProperty()),
        );
        $this->recalculateSelectionTotals();
    }

    public function recalculateSelectionTotals(): void
    {
        $this->treasuryPreviewRows = [];
        $this->previewDeductionCount = 0;
        $this->treasuryPreviewFingerprint = null;

        $selection = PayrollSheetCalculations::calculateSelection(
            $this->employeeRows,
            $this->checkedEmployees,
            array_keys($this->getConflictedSheetEditsProperty()),
        );

        $this->checkedEmployees = $selection->checkedEmployees;
        $this->selectedForActionCount = $selection->selectedForActionCount;
        $this->selectedForActionAmount = $selection->selectedForActionAmount;
    }

    public function applyBulkBasicSalary(): void
    {
        $amount = PayrollSheetAmount::parse($this->bulkBasicSalary);
        if ($amount === null) {
            PayrollSheetNotification::bulkAmountInvalid($this->operationType);

            return;
        }

        $result = PayrollSheetCalculations::applyBulkAmount(
            $this->employeeRows,
            $amount,
            $this->operationType,
            array_keys($this->getConflictedSheetEditsProperty()),
        );

        $this->employeeRows = $result->rows;
        $this->recalculateTotalsFromRows();
        $this->recalculatePagination();

        PayrollSheetNotification::bulkAmountApplied(
            $this->operationType,
            $result->amount,
            $result->updatedCount,
            $result->skippedProtectedCount,
            $result->skippedConflictCount,
        );
    }

    public function updateRowBasicSalary(int $employeeId, mixed $newSalary): void
    {
        $result = PayrollSheetCalculations::updateRowAmount(
            $this->employeeRows,
            $employeeId,
            $newSalary,
            $this->operationType,
            array_keys($this->getConflictedSheetEditsProperty()),
        );

        if ($result['status'] === PayrollRowUpdateStatus::INVALID) {
            PayrollSheetNotification::bulkAmountInvalid($this->operationType);

            return;
        }

        if ($result['status'] === PayrollRowUpdateStatus::NOT_FOUND) {
            return;
        }

        if ($result['status'] === PayrollRowUpdateStatus::CONFLICTED) {
            Notification::make()->title(__('finance.payroll_records.sheet.row_conflict_warning'))->warning()->send();

            return;
        }

        if ($result['status'] === PayrollRowUpdateStatus::PROTECTED_ROW) {
            Notification::make()->title(__('finance.payroll_records.sheet.row_protected_warning'))->warning()->send();

            return;
        }

        $this->employeeRows = $result['rows'];
        $this->recalculateTotalsFromRows();
        $this->recalculatePagination();
    }

    private function applySheetRowAmount(array &$row, float $amount): void
    {
        $row = PayrollSheetCalculations::applyRowAmount($row, $amount, $this->operationType);
    }

    public function recalculateTotalsFromRows(): void
    {
        $totals = PayrollSheetCalculations::calculateTotals($this->employeeRows);

        $this->totalBasicAmount = $totals['totalBasicAmount'];
        $this->totalAdditionalAmount = $totals['totalAdditionalAmount'];
        $this->totalDeductionAmount = $totals['totalDeductionAmount'];
        $this->totalNetAmount = $totals['totalNetAmount'];
        $this->totalPaidAmount = $totals['totalPaidAmount'];
        $this->totalPendingAmount = $totals['totalPendingAmount'];
        $this->totalUnderApprovalAmount = $totals['totalUnderApprovalAmount'];
        $this->recalculateSelectionTotals();
    }
}
