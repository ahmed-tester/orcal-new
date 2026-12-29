<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use App\Services\Payroll\Sheet\PayrollSheetRowStateService;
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
            $this->restoreSheetView(array_replace($this->loadedSheetView, ['pageViewTab' => 'sheet']));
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
        if ($this->collectionPreview !== []) {
            $this->cancelCollectionPreview();
        }
        $this->collectionRetries = [];
        $this->hasSheetCustody = false;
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
            'note' => PayrollSheetRowStateService::normalizeNote($notes[$row['employee_id']] ?? null),
        ];
    }

    private function captureSheetDraftEdits(): void
    {
        foreach ($this->employeeRows as $row) {
            $id = (int) $row['employee_id'];
            $baseline = $this->sheetRowBaselines[$id] ?? null;
            if ($baseline === null || $this->isSheetRowConflicted($id)) {
                continue;
            }

            $current = $this->sheetRowBaseline($row, $this->notes);
            if ($current === $baseline) {
                unset($this->sheetDraftEdits[$id]);
            } else {
                $this->sheetDraftEdits[$id] = [
                    'baseline' => $baseline,
                    'current' => $current,
                    'name' => $row['employee_name'] ?? $row['name'] ?? '#'.$id,
                ];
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

            if (! empty($edit['conflicted'])) {
                unset($this->checkedEmployees[$id]);

                continue;
            }

            if (! empty($row['is_protected']) || $baseline !== $edit['baseline']) {
                $this->sheetDraftEdits[$id]['conflicted'] = true;
                unset($this->checkedEmployees[$id]);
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

        if (! $this->isSheetViewFiltered()) {
            foreach (array_diff_key($this->sheetDraftEdits, $this->sheetRowBaselines) as $missingId => $missingEdit) {
                if (empty($missingEdit['conflicted'])) {
                    $this->sheetDraftEdits[$missingId]['conflicted'] = true;
                    unset($this->checkedEmployees[$missingId]);
                    $conflicts[] = $missingEdit['name'] ?? '#'.$missingId;
                }
            }
        }

        if ($conflicts !== []) {
            Notification::make()->title(__('finance.payroll_records.sheet.draft_conflict'))
                ->body(implode(' | ', $conflicts))->warning()->persistent()->send();
        }
    }

    private function isSheetViewFiltered(): bool
    {
        if (trim($this->searchQuery) !== '') {
            return true;
        }

        if (in_array($this->paymentScope, ['paid', 'unpaid'], true)) {
            return true;
        }

        return $this->filterMode === 'single_company'
            && $this->employeeScope === 'specific'
            && ! empty($this->selectedEmployeeId);
    }

    private function hasHiddenSheetEdits(): bool
    {
        return array_diff_key(array_filter($this->sheetDraftEdits, fn (array $edit): bool => empty($edit['conflicted'])), $this->sheetRowBaselines) !== [];
    }

    public function getHasHiddenSheetEditsProperty(): bool
    {
        return $this->hasHiddenSheetEdits();
    }

    public function getConflictedSheetEditsProperty(): array
    {
        return array_filter($this->sheetDraftEdits, fn (array $edit): bool => ! empty($edit['conflicted']));
    }

    private function isSheetRowConflicted(int $employeeId): bool
    {
        return ! empty($this->sheetDraftEdits[$employeeId]['conflicted']);
    }

    public function discardConflictedSheetEdit(int $employeeId): void
    {
        if (! $this->isSheetRowConflicted($employeeId)) {
            return;
        }

        unset($this->sheetDraftEdits[$employeeId], $this->sheetRowBaselines[$employeeId], $this->checkedEmployees[$employeeId]);
        $this->loadSheet();
    }

    private function forgetSavedSheetEdits(array $savedEditIds, array $failures): void
    {
        $savedIds = array_flip($savedEditIds);
        $failedIds = array_flip(array_column($failures, 'employee_id'));
        foreach ($this->employeeRows as $row) {
            $id = (int) $row['employee_id'];
            if (! isset($failedIds[$id]) && (! isset($this->sheetDraftEdits[$id]) || isset($savedIds[$id]))) {
                unset($this->sheetRowBaselines[$id], $this->sheetDraftEdits[$id]);
            }
        }
    }

    public function cancelSheetContextChange(): void
    {
        if ($this->pendingSheetView !== null) {
            $this->pageViewTab = 'sheet';
        }
        $this->pendingSheetView = null;
        $this->dispatch('close-modal', id: 'payroll-sheet-unsaved');
    }

    public function discardAndChangeSheetContext(): void
    {
        $this->completeSheetContextChange(discard: true);
    }

    public function saveAndChangeSheetContext(): void
    {
        if ($this->pendingSheetView === null) {
            return;
        }

        if (! $this->persistPayrollSheet('draft')) {
            $this->cancelSheetContextChange();

            return;
        }

        $this->completeSheetContextChange();
    }

    private function completeSheetContextChange(bool $discard = false): void
    {
        if ($this->pendingSheetView === null) {
            return;
        }

        $pending = $this->pendingSheetView;
        $this->cancelSheetContextChange();

        if (isset($pending['employee_id'])) {
            if ($discard) {
                $this->resetSheetContextState();
                $this->restoreSheetView($pending['view']);
                $this->loadSheet();
            }

            $this->redirectToEmployeeRecord((int) $pending['employee_id']);

            return;
        }

        $this->resetSheetContextState();
        $this->restoreSheetView($pending['view']);
        $this->loadSheetWithTrace(null, $pending['print']);
    }
}
