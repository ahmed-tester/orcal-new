<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use Filament\Notifications\Notification;
use Livewire\Attributes\Locked;

trait HasPayrollSheetDraftState
{
    #[Locked]
    public array $loadedSheetView = [];

    #[Locked]
    public ?array $pendingSheetView = null;

    #[Locked]
    public array $sheetRowBaselines = [];

    #[Locked]
    public array $sheetDraftEdits = [];

    private function sheetView(): array
    {
        $keys = ['filterMode', 'selectedCompanyId', 'selectedCompanyIds', 'selectedGuarantorId',
            'selectedGuarantor', 'operationType', 'nationalityScope', 'payrollMonth', 'dateFrom',
            'dateTo', 'employeeScope', 'selectedEmployeeId', 'paymentScope', 'searchQuery',
            'pageViewTab', 'printReportType', 'sheetPerPage', 'sheetPage'];

        return array_combine($keys, array_map(fn (string $key) => $this->{$key}, $keys));
    }

    private function sheetScope(array $view): array
    {
        $companies = array_map('intval', $view['selectedCompanyIds']);
        sort($companies);

        return [$view['payrollMonth'], $view['operationType'], $view['nationalityScope'], $view['filterMode'],
            match ($view['filterMode']) {
                'single_company' => (int) $view['selectedCompanyId'],
                'multiple_companies' => $companies,
                'by_guarantor' => [(int) $view['selectedGuarantorId'], $view['selectedGuarantor']],
                default => null,
            }];
    }

    private function restoreSheetView(array $view): void
    {
        foreach ($view as $key => $value) {
            $this->{$key} = $value;
        }

        $this->form->fill(['selectedCompanyIds' => $this->selectedCompanyIds]);
    }

    private function prepareSheetReload(bool $print): bool
    {
        $this->captureSheetDraftEdits();
        $requested = $this->sheetView();

        if ($this->loadedSheetView === [] || $this->sheetScope($requested) === $this->sheetScope($this->loadedSheetView)) {
            return true;
        }

        if ($this->sheetDraftEdits !== []) {
            $this->pendingSheetView = ['view' => $requested, 'print' => $print];
            $this->restoreSheetView($this->loadedSheetView);
            $this->recalculatePagination();
            $this->dispatch('open-modal', id: 'payroll-sheet-unsaved');

            return false;
        }

        $this->resetSheetContextState();

        return true;
    }

    private function resetSheetContextState(): void
    {
        $this->checkedEmployees = [];
        $this->notes = [];
        $this->deletedEmployeeIds = [];
        $this->sheetAttemptKey = '';
        $this->bulkBasicSalary = null;
        $this->sheetRowBaselines = [];
        $this->sheetDraftEdits = [];
        $this->sheetPage = 1;
        $this->treasuryPreviewRows = [];
        $this->previewDeductionCount = 0;
        $this->treasuryPreviewFingerprint = null;
    }

    private function sheetRowBaseline(array $row, array $notes): array
    {
        return [
            'company' => (int) $row['company_id'],
            'record' => (int) ($row['existing_id'] ?? 0),
            'amount' => number_format((float) $row[$row['operation_type'] === 'collection' ? 'net_amount' : 'basic_salary'], 2, '.', ''),
            'note' => (string) ($notes[$row['employee_id']] ?? ''),
        ];
    }

    private function captureSheetDraftEdits(): void
    {
        foreach ($this->employeeRows as $row) {
            $id = (int) $row['employee_id'];
            $baseline = $this->sheetRowBaselines[$id] ?? null;
            if ($baseline === null) {
                continue;
            }

            $current = $this->sheetRowBaseline($row, $this->notes);
            if ($current === $baseline) {
                unset($this->sheetDraftEdits[$id]);
            } else {
                $this->sheetDraftEdits[$id] = ['baseline' => $baseline, 'current' => $current];
            }
        }
    }

    private function restoreSheetDraftEdits(array $previousChecked): void
    {
        $this->sheetRowBaselines = [];
        $conflicts = [];
        foreach ($this->employeeRows as &$row) {
            $id = (int) $row['employee_id'];
            $baseline = $this->sheetRowBaseline($row, $this->notes);
            $this->sheetRowBaselines[$id] = $baseline;
            $edit = $this->sheetDraftEdits[$id] ?? null;
            if ($edit === null) {
                continue;
            }

            if (! empty($row['is_protected']) || $baseline !== $edit['baseline']) {
                unset($this->sheetDraftEdits[$id], $this->checkedEmployees[$id]);
                $conflicts[] = $row['employee_name'] ?? $row['name'] ?? '#'.$id;

                continue;
            }

            if ($edit['current']['amount'] !== $baseline['amount']) {
                $this->applySheetRowAmount($row, (float) $edit['current']['amount']);
            }
            $this->notes[$id] = $edit['current']['note'];
            $this->checkedEmployees[$id] = ! empty($previousChecked[$id]) && ! empty($row['can_select_for_action']);
        }
        unset($row);

        if ($conflicts !== []) {
            Notification::make()->title(__('finance.payroll_records.sheet.draft_conflict'))
                ->body(implode(' | ', $conflicts))->warning()->persistent()->send();
        }
    }

    private function hasHiddenSheetEdits(): bool
    {
        return array_diff_key($this->sheetDraftEdits, $this->sheetRowBaselines) !== [];
    }

    private function forgetSavedSheetEdits(array $failures): void
    {
        $failedIds = array_flip(array_column($failures, 'employee_id'));
        foreach ($this->employeeRows as $row) {
            $id = (int) $row['employee_id'];
            if (! isset($failedIds[$id])) {
                unset($this->sheetRowBaselines[$id], $this->sheetDraftEdits[$id]);
            }
        }
    }

    public function cancelSheetContextChange(): void
    {
        $this->pendingSheetView = null;
        $this->dispatch('close-modal', id: 'payroll-sheet-unsaved');
    }

    public function discardAndChangeSheetContext(): void
    {
        $this->completeSheetContextChange();
    }

    public function saveAndChangeSheetContext(): void
    {
        if ($this->pendingSheetView === null) {
            return;
        }

        $this->captureSheetDraftEdits();
        $expected = $this->sheetDraftEdits;
        if (! $this->persistPayrollSheet('draft')) {
            return;
        }

        // Even a protected record returned by the saver must not be mistaken for a saved edit.
        foreach ($expected as $id => $edit) {
            $saved = $this->sheetRowBaselines[$id] ?? null;
            if ($saved === null || $saved['company'] !== $edit['current']['company']
                || $saved['amount'] !== $edit['current']['amount'] || $saved['note'] !== $edit['current']['note']) {
                Notification::make()->title(__('finance.payroll_records.sheet.draft_conflict'))->warning()->persistent()->send();

                return;
            }
        }

        $this->completeSheetContextChange();
    }

    private function completeSheetContextChange(): void
    {
        if ($this->pendingSheetView === null) {
            return;
        }

        $pending = $this->pendingSheetView;
        $this->cancelSheetContextChange();
        $this->resetSheetContextState();
        $this->restoreSheetView($pending['view']);
        $this->loadSheetWithTrace(null, $pending['print']);
    }
}
