<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use App\Services\Payroll\EligiblePayrollQuery;
use App\Services\Payroll\Sheet\PayrollCollectionChoiceType;
use App\Services\Payroll\Sheet\PayrollCollectionPreview;
use App\Services\Payroll\Sheet\PayrollSheetAccessService;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait HasCollectionPreview
{
    #[Locked]
    public array $collectionPreview = [];

    #[Locked]
    public array $collectionRetries = [];

    private function previewCollection(): void
    {
        $rows = $this->selectedCollectionRows();
        if ($rows === []) {
            $this->invalidateCollectionPreview();

            return;
        }

        $user = auth()->user();
        $canCash = PayrollSheetAccessService::canExecuteCashCollection($user, 'collection');
        $canDeduction = PayrollSheetAccessService::canExecuteSalaryDeduction($user, 'collection');

        if (! $canCash && ! $canDeduction) {
            $this->invalidateCollectionPreview();

            return;
        }

        $targets = [];
        foreach ($rows as $employeeId => $row) {
            $targets[] = [
                'employee_id' => (int) $employeeId,
                'company_id' => (int) $row['context']['company'],
            ];
        }

        $payrollOptions = $canDeduction
            ? EligiblePayrollQuery::forTargets($targets, $user)
            : [];

        $this->collectionPreview = [
            'id' => (string) Str::uuid(),
            'view' => $this->sheetView(),
            'rows' => $rows,
            'payroll_options' => $payrollOptions,
            'capabilities' => [
                'cash' => $canCash,
                'salary_deduction' => $canDeduction,
                'collector_linked' => (bool) ($this->currentCollectorDisplay['linked'] ?? false),
            ],
        ];
        $this->dispatch('open-modal', id: 'collection-methods');
    }

    public function confirmCollectionMethods(string $previewId, array $methods): void
    {
        $preview = $this->collectionPreview;
        if ($preview === [] || $previewId !== $preview['id'] || $preview['view'] !== $this->sheetView()
            || $preview['rows'] !== $this->selectedCollectionRows()) {
            $this->invalidateCollectionPreview();

            return;
        }

        $user = auth()->user();
        $allowedTypes = [];
        if (PayrollSheetAccessService::canExecuteCashCollection($user, 'collection')) {
            $allowedTypes[] = PayrollCollectionChoiceType::CASH;
        }
        if (PayrollSheetAccessService::canExecuteSalaryDeduction($user, 'collection')) {
            $allowedTypes[] = PayrollCollectionChoiceType::SALARY_DEDUCTION;
        }

        if ($allowedTypes === []) {
            $this->invalidateCollectionPreview();

            return;
        }

        try {
            $choices = PayrollCollectionPreview::choices(
                $preview['rows'],
                $methods,
                $previewId,
                $preview['payroll_options'] ?? [],
                $allowedTypes,
            );
        } catch (ValidationException $e) {
            Notification::make()
                ->title($e->validator->errors()->first() ?: __('finance.payroll_records.sheet.collection_refresh'))
                ->danger()
                ->send();

            return;
        }

        $this->cancelCollectionPreview();
        $this->persistPayrollSheet('submit', collectionChoices: $choices);
    }

    public function cancelCollectionPreview(): void
    {
        $this->collectionPreview = [];
        $this->dispatch('close-modal', id: 'collection-methods');
    }

    private function selectedCollectionRows(): array
    {
        $user = auth()->user();
        if (! $user || $this->operationType !== 'collection' || $this->pageViewTab !== 'sheet'
            || $this->sheetView() !== $this->loadedSheetView
            || ! PayrollSheetAccessService::canExecuteCollection($user, 'collection')) {
            return [];
        }

        $this->captureSheetDraftEdits();
        if ($this->getConflictedSheetEditsProperty() !== [] || $this->hasHiddenSheetEdits()) {
            return [];
        }

        return PayrollCollectionPreview::rows(
            $this->employeeRows, $this->checkedEmployees, $this->notes, $this->collectionRetries,
        );
    }

    private function rememberCollectionFailures(array $choices, array $result): void
    {
        $this->collectionRetries = array_diff_key($this->collectionRetries, $choices);
        foreach ([...$result['save_failed'], ...$result['failed']] as $failure) {
            $id = $failure['employee_id'];
            if (! isset($choices[$id])) {
                continue;
            }
            $choice = $choices[$id];
            if (isset($failure['record_id'])) {
                $choice['context']['record'] = (int) $failure['record_id'];
            }
            $this->collectionRetries[$id] = $choice;
        }
    }

    private function invalidateCollectionPreview(): void
    {
        $this->cancelCollectionPreview();
        Notification::make()->title(__('finance.payroll_records.sheet.collection_refresh'))->warning()->send();
    }
}
