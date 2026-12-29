<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use App\Services\CompanyAuthorizationService;
use App\Services\Payroll\Sheet\PayrollCollectionPreview;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;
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

        $this->collectionPreview = [
            'id' => (string) Str::uuid(),
            'view' => $this->sheetView(),
            'rows' => $rows,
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

        $choices = PayrollCollectionPreview::choices($preview['rows'], $methods, $previewId);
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
            || ! app(CompanyAuthorizationService::class)->canAccessAnyCompanyFor($user, 'record_service_receipt', fresh: true)) {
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
