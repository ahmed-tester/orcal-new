<?php

namespace App\Filament\Resources\PayrollRecords\Pages;

use App\Filament\Components\PayrollCollectionNotification;
use App\Filament\Components\PayrollSheetNotification;
use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasCollectionPreview;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasPayrollArchive;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasPayrollSheetDraftState;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasSheetFilters;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasSheetHandover;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasSheetPagination;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasSheetRowEditing;
use App\Filament\Resources\PayrollRecords\PayrollRecordResource;
use App\Models\Guarantor;
use App\Models\User;
use App\Services\Payroll\PayrollBeneficiaryCategoryService;
use App\Services\Payroll\PayrollSheetService;
use App\Services\Payroll\Sheet\PayrollSheetAccessService;
use Filament\Actions\CreateAction;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ListPayrollRecords extends ListRecords
{
    use HasCollectionPreview;
    use HasPayrollArchive;
    use HasPayrollSheetDraftState;
    use HasSheetFilters;
    use HasSheetHandover;
    use HasSheetPagination;
    use HasSheetRowEditing;

    protected static string $resource = PayrollRecordResource::class;

    protected string $view = 'filament.resources.payroll-records.pages.list-payroll-records';

    // Active view tab: 'sheet' (Interactive Payroll & Collection Sheet) or 'records' (History Table)
    public string $pageViewTab = 'sheet';

    // Filter Mode: 'single_company' | 'multiple_companies' | 'all_companies' | 'by_guarantor'
    public string $filterMode = 'single_company';

    // Mode 1: Single Company
    public int|string|null $selectedCompanyId = null;

    // Mode 2: Multiple Companies
    public array $selectedCompanyIds = [];

    // Mode 4: By Guarantor / Sponsor (Guarantor Table)
    public int|string|null $selectedGuarantorId = null;

    public ?string $selectedGuarantor = null;

    // Operation Type: 'payroll' or 'collection'
    public string $operationType = 'payroll';

    // Beneficiary Category Scope: 'saudi' | 'owner' | 'foreign'
    public string $nationalityScope = PayrollBeneficiaryCategoryService::CATEGORY_SAUDI;

    // Bulk Basic Salary tool
    public int|float|string|null $bulkBasicSalary = null;

    public string $printReportType = 'payroll';

    // Employee Scope: 'all' or 'specific'
    public string $employeeScope = 'all';

    public int|string|null $selectedEmployeeId = null;

    // Payment Scope: 'all' | 'paid' | 'unpaid'
    public string $paymentScope = 'all';

    public int $countAll = 0;

    public int $countPaid = 0;

    public int $countUnpaid = 0;

    // Date & Search Filters
    public string $payrollMonth;

    public ?string $dateFrom = null;

    public ?string $dateTo = null;

    public string $searchQuery = '';

    // Sheet Data
    #[Locked]
    public array $employeeRows = [];

    #[Locked]
    public ?string $skippedEmployeesWarningFingerprint = null;

    public array $checkedEmployees = []; // [emp_id => bool] - Checkbox (collected / paid)

    public array $notes = [];            // [emp_id => string]

    public array $deletedEmployeeIds = []; // [emp_id] - Employees deleted from this sheet

    public string $sheetAttemptKey = '';

    #[Locked]
    public array $treasuryPreviewRows = [];

    #[Locked]
    public int $previewDeductionCount = 0;

    #[Locked]
    public ?string $treasuryPreviewFingerprint = null;

    // Summary Statistics
    public int $totalEmployees = 0;

    public float $totalBasicAmount = 0.0;

    public float $totalAdditionalAmount = 0.0;

    public float $totalDeductionAmount = 0.0;

    public float $totalNetAmount = 0.0;

    public float $totalPaidAmount = 0.0;

    public float $totalPendingAmount = 0.0;

    public float $totalUnderApprovalAmount = 0.0;

    public int $selectedForActionCount = 0;

    public float $selectedForActionAmount = 0.0;

    // Pagination for Custom Sheet
    public int $sheetPage = 1;

    public int|string $sheetPerPage = 25;

    public int $totalSheetPages = 1;

    public array $paginatedRows = [];

    // Historical Archive Properties
    public int $archiveYear = 2026;

    public string $archiveViewMode = 'folders'; // 'folders' | 'table'

    public string $archiveOperationType = 'all'; // 'all' | 'payroll' | 'collection'

    public ?int $archiveCompanyId = null;

    public function mount(): void
    {
        parent::mount();

        $this->payrollMonth = now()->format('Y-m');
        $this->archiveYear = (int) now()->format('Y');
        $this->dateFrom = now()->startOfMonth()->toDateString();
        $this->dateTo = now()->endOfMonth()->toDateString();

        $requestedOp = request()->query('op');
        if (in_array($requestedOp, ['payroll', 'collection'])) {
            $this->operationType = $requestedOp;
        }

        $requestedCompanyId = (int) request()->query('company_id');
        $authorizedCompanyIds = $this->scopedPayrollCompaniesQuery()
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($requestedCompanyId > 0 && in_array($requestedCompanyId, $authorizedCompanyIds, true)) {
            $this->selectedCompanyId = $requestedCompanyId;
            $this->selectedCompanyIds = [(string) $requestedCompanyId];
        } elseif ($authorizedCompanyIds !== []) {
            $firstCompanyId = reset($authorizedCompanyIds);
            $this->selectedCompanyId = $firstCompanyId;
            $this->selectedCompanyIds = [(string) $firstCompanyId];
        }

        $firstGuarantor = Guarantor::where('status', 'active')->first();
        if ($firstGuarantor) {
            $this->selectedGuarantorId = $firstGuarantor->id;
            $this->selectedGuarantor = $firstGuarantor->name;
        }

        $this->selectedCompanyIds = $this->normalizeSelectedCompanyIds($this->selectedCompanyIds);

        $this->form->fill([
            'selectedCompanyIds' => $this->selectedCompanyIds,
        ]);

        $this->loadSheet();
    }

    public function loadSheet(): void
    {
        $this->loadSheetWithTrace(null);
    }

    private function loadSheetWithTrace(?string $traceId, bool $print = false): void
    {
        if (! $this->prepareSheetReload($print)) {
            return;
        }

        if ($this->collectionPreview !== []) {
            $this->cancelCollectionPreview();
        }
        if ($this->sheetHandover !== []) {
            $this->dismissSheetHandover();
        }
        $previousChecked = $this->checkedEmployees;
        $result = PayrollSheetService::buildSheetData(
            filters: [
                'filterMode' => $this->filterMode,
                'selectedCompanyId' => $this->selectedCompanyId,
                'selectedCompanyIds' => $this->selectedCompanyIds,
                'selectedGuarantorId' => $this->selectedGuarantorId,
                'selectedGuarantor' => $this->selectedGuarantor,
                'operationType' => $this->operationType,
                'nationalityScope' => $this->nationalityScope,
                'traceId' => $traceId,
                'employeeScope' => $this->employeeScope,
                'selectedEmployeeId' => $this->selectedEmployeeId,
                'paymentScope' => $this->paymentScope,
                'payrollMonth' => $this->payrollMonth,
                'searchQuery' => $this->searchQuery,
            ],
            deletedEmployeeIds: $this->deletedEmployeeIds,
            checkedEmployees: $this->checkedEmployees,
            notes: [],
        );

        $this->employeeRows = $result['rows'];
        $this->checkedEmployees = $result['checkedEmployees'];
        $this->notes = $result['notes'];
        $this->countAll = $result['counts']['all'] ?? count($result['rows']);
        $this->countPaid = $result['counts']['paid'] ?? 0;
        $this->countUnpaid = $result['counts']['unpaid'] ?? 0;
        $this->totalEmployees = $result['totals']['totalEmployees'];
        $this->restoreSheetDraftEdits($previousChecked);
        $this->recalculateTotalsFromRows();

        $this->notifySkippedEmployees($result['skippedEmployees'] ?? []);
        $this->recalculatePagination();
        $this->loadedSheetView = $this->sheetView();
        $this->refreshSheetCustodyAvailability();

        if ($print) {
            $this->js('window.print()');
        }
    }

    private function notifySkippedEmployees(array $skippedEmployees): void
    {
        $notificationId = 'payroll-skipped-employees-'.$this->getId();
        $fingerprint = PayrollSheetNotification::skippedEmployeesFingerprint($skippedEmployees);

        if ($fingerprint === null) {
            if ($this->skippedEmployeesWarningFingerprint !== null) {
                $this->skippedEmployeesWarningFingerprint = null;
                $this->dispatch('notificationClosed', id: $notificationId)->to(Notifications::class);
            }

            return;
        }

        if ($this->skippedEmployeesWarningFingerprint === $fingerprint) {
            return;
        }

        $this->skippedEmployeesWarningFingerprint = $fingerprint;
        PayrollSheetNotification::skippedEmployees($notificationId, $skippedEmployees);
    }

    public function printWithScope(string $paymentScope = 'all'): void
    {
        $this->paymentScope = in_array($paymentScope, ['all', 'paid', 'unpaid']) ? $paymentScope : 'all';
        $this->printReportType = $this->operationType;
        $this->sheetPerPage = 'all';
        $this->pageViewTab = 'sheet';
        $this->loadSheetWithTrace(null, true);
    }

    public function setOperationTypeAndPrint(string $type, string $paymentScope = 'all'): void
    {
        $this->operationType = in_array($type, ['payroll', 'collection']) ? $type : 'payroll';
        $this->paymentScope = in_array($paymentScope, ['all', 'paid', 'unpaid']) ? $paymentScope : 'all';
        $this->printReportType = $this->operationType;
        $this->sheetPerPage = 'all';
        $this->pageViewTab = 'sheet';
        $this->loadSheetWithTrace(null, true);
    }

    public function savePayrollSheet(): void
    {
        if ($this->operationType === 'collection') {
            $this->previewCollection();

            return;
        }

        $this->persistPayrollSheet('submit');
    }

    public function submitPreviewedPayrollSheet(): void
    {
        if ($this->operationType !== 'payroll' || $this->treasuryPreviewFingerprint === null) {
            Notification::make()->title(__('financial.payroll_treasury.selection_changed'))->warning()->send();

            return;
        }

        $this->dispatch('close-modal', id: 'payroll-treasury-preview');
        $this->persistPayrollSheet('submit', $this->treasuryPreviewFingerprint);
    }

    public function savePayrollDraft(): void
    {
        $this->persistPayrollSheet('draft');
    }

    public function previewPayrollTreasury(): void
    {
        if (! PayrollSheetAccessService::canPreviewTreasury(auth()->user(), $this->operationType)) {
            return;
        }

        $this->recalculateSelectionTotals();
        if ($this->selectedForActionCount === 0) {
            Notification::make()->title(__('financial.payroll_treasury.select_employees'))->warning()->send();

            return;
        }

        $this->persistPayrollSheet('preview');
    }

    private function persistPayrollSheet(string $mode, ?string $expectedPreviewFingerprint = null, ?array $collectionChoices = null): bool
    {
        if (! $this->prepareSheetSave($mode, $collectionChoices)) {
            return false;
        }

        if ($this->sheetAttemptKey === '') {
            $this->sheetAttemptKey = 'sheet:'.Str::uuid()->toString();
        }

        $result = PayrollSheetService::saveSheetDetailed(
            employeeRows: $this->employeeRows,
            checkedEmployees: $mode === 'draft' ? [] : $this->checkedEmployees,
            notes: $this->notes,
            operationType: $this->operationType,
            payrollMonth: $this->payrollMonth,
            attemptKey: $this->sheetAttemptKey,
            previewOnly: $mode === 'preview',
            expectedPreviewFingerprint: $expectedPreviewFingerprint,
            beneficiaryCategory: $this->nationalityScope,
            draftEdits: $this->sheetDraftEdits,
            collectionChoices: $collectionChoices,
        );

        $this->refreshAfterSheetSave($result, $collectionChoices);

        if ($mode === 'preview') {
            return $this->showTreasuryPreview($result);
        }

        $hasFailures = $result['failed'] !== [] || $result['save_failed'] !== [];
        if (! $hasFailures && $mode === 'submit') {
            $this->sheetAttemptKey = 'sheet:'.Str::uuid()->toString();
        }

        if ($this->operationType === 'collection' && $mode === 'submit') {
            PayrollCollectionNotification::summary($result, $this->payrollMonth);

            return ! $hasFailures;
        }

        PayrollSheetNotification::payrollSummary($result, $this->operationType, $this->payrollMonth);

        return ! $hasFailures;
    }

    private function prepareSheetSave(string $mode, ?array $collectionChoices): bool
    {
        $user = auth()->user();
        if ($mode === 'submit' && $this->operationType === 'collection' && ! $collectionChoices) {
            $this->invalidateCollectionPreview();

            return false;
        }

        if (! $this->canPersistCurrentSheet($user, $mode)) {
            Notification::make()
                ->title(__('financial.errors.unauthorized_submit_request'))
                ->danger()
                ->send();

            return false;
        }

        $this->captureSheetDraftEdits();
        $conflictedEdits = $this->getConflictedSheetEditsProperty();
        if ($conflictedEdits !== []) {
            Notification::make()->title(__('finance.payroll_records.sheet.draft_conflict'))
                ->body(implode(' | ', array_column($conflictedEdits, 'name')))
                ->warning()->persistent()->send();

            return false;
        }

        if ($this->hasHiddenSheetEdits()) {
            Notification::make()->title(__('finance.payroll_records.sheet.hidden_draft_edits'))->warning()->persistent()->send();

            return false;
        }

        if (empty($this->employeeRows)) {
            Notification::make()
                ->title(__('finance.payroll_records.sheet.empty_save_warning'))
                ->warning()
                ->send();

            return false;
        }

        return true;
    }

    private function refreshAfterSheetSave(array $result, ?array $collectionChoices): void
    {
        if ($collectionChoices !== null) {
            $this->rememberCollectionFailures($collectionChoices, $result);
        }

        $this->forgetSavedSheetEdits($result['saved_edit_ids'], $result['save_failed']);

        foreach ([...$result['executed'], ...$result['pending'], ...$result['already_executed']] as $processedItem) {
            $processedEmpId = (int) ($processedItem['employee_id'] ?? 0);
            if ($processedEmpId > 0) {
                $this->checkedEmployees[$processedEmpId] = false;
            }
        }

        $this->loadSheet();
    }

    private function showTreasuryPreview(array $result): bool
    {
        $failures = collect([...$result['failed'], ...$result['save_failed']])->pluck('reason')->filter()->unique();
        if ($failures->isNotEmpty()) {
            Notification::make()->title(__('financial.payroll_treasury.preview_failed'))
                ->body($failures->implode(' | '))->warning()->persistent()->send();

            return false;
        }

        $this->treasuryPreviewRows = $result['treasury_preview'] ?? [];
        $this->previewDeductionCount = (int) ($result['preview_deduction_count'] ?? 0);
        $this->treasuryPreviewFingerprint = $result['preview_fingerprint'] ?? null;
        $this->dispatch('open-modal', id: 'payroll-treasury-preview');

        return true;
    }

    private function canPersistCurrentSheet(?User $user, string $mode): bool
    {
        return PayrollSheetAccessService::canPersistSheet($user, $this->operationType, $mode);
    }

    public function getCanSaveSheetDraftProperty(): bool
    {
        return $this->canPersistCurrentSheet(auth()->user(), 'draft');
    }

    public function getCanExecuteCollectionSheetProperty(): bool
    {
        return PayrollSheetAccessService::canExecuteCollection(auth()->user(), $this->operationType);
    }

    /**
     * @return array{linked: bool, name: string}|null
     */
    public function getCurrentCollectorDisplayProperty(): ?array
    {
        return PayrollSheetAccessService::currentCollectorDisplay(auth()->user(), $this->operationType);
    }

    private function requireSheetRow(int $employeeId): array
    {
        $row = collect($this->employeeRows)->first(fn (array $row): bool => (int) $row['employee_id'] === $employeeId);
        if (! $row) {
            throw ValidationException::withMessages(['payroll_record' => __('finance.payroll_records.sheet.stale_row_context')]);
        }

        return $row;
    }

    public function openEmployeeRecord(int $employeeId)
    {
        try {
            $this->requireSheetRow($employeeId);
        } catch (ValidationException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return null;
        }

        $this->captureSheetDraftEdits();
        if ($this->sheetDraftEdits !== []) {
            $this->pendingSheetView = ['view' => $this->sheetView(), 'print' => false, 'employee_id' => $employeeId];
            $this->dispatch('open-modal', id: 'payroll-sheet-unsaved');

            return null;
        }

        return $this->redirectToEmployeeRecord($employeeId);
    }

    private function redirectToEmployeeRecord(int $employeeId)
    {
        try {
            $record = PayrollSheetService::findOrCreateEmployeeRecord(
                employeeId: $employeeId,
                operationType: $this->operationType,
                payrollMonth: $this->payrollMonth,
                note: $this->notes[$employeeId] ?? null,
                row: $this->requireSheetRow($employeeId),
                beneficiaryCategory: $this->nationalityScope,
            );
        } catch (AuthorizationException|ValidationException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            return null;
        }

        if (! $record) {
            return null;
        }

        return redirect()->to(PayrollRecordResource::getUrl('edit', ['record' => $record]));
    }

    public function deleteRecord(int $employeeId, ?int $recordId = null): void
    {
        try {
            $deleted = PayrollSheetService::deleteEmployeeRecord(
                employeeId: $employeeId,
                operationType: $this->operationType,
                payrollMonth: $this->payrollMonth,
                recordId: $recordId,
                row: $this->requireSheetRow($employeeId),
                beneficiaryCategory: $this->nationalityScope,
            );
        } catch (AuthorizationException|ValidationException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        if (! $deleted) {
            Notification::make()
                ->title(__('finance.payroll_records.sheet.record_not_found_for_delete'))
                ->warning()
                ->send();

            return;
        }

        if (! in_array($employeeId, $this->deletedEmployeeIds)) {
            $this->deletedEmployeeIds[] = $employeeId;
        }

        unset($this->checkedEmployees[$employeeId]);
        unset($this->notes[$employeeId]);
        unset($this->sheetRowBaselines[$employeeId], $this->sheetDraftEdits[$employeeId]);

        Notification::make()
            ->title(__('finance.payroll_records.sheet.delete_success'))
            ->success()
            ->send();

        $this->loadSheet();
    }

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::payroll('payroll'),
            CreateAction::make()->label(__('finance.payroll_records.actions.create_single')),
        ];
    }
}
