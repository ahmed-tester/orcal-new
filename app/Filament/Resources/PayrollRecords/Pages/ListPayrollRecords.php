<?php

namespace App\Filament\Resources\PayrollRecords\Pages;

use App\Filament\Components\PayrollCollectionNotification;
use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasCollectionPreview;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasPayrollSheetDraftState;
use App\Filament\Resources\PayrollRecords\Pages\Concerns\HasSheetHandover;
use App\Filament\Resources\PayrollRecords\PayrollRecordResource;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Guarantor;
use App\Models\User;
use App\Services\CompanyAccessScopeService;
use App\Services\CompanyAuthorizationService;
use App\Services\Financial\PayrollCollectionReceiptConnector;
use App\Services\Payroll\PayrollBeneficiaryCategoryService;
use App\Services\Payroll\PayrollSheetService;
use Carbon\Carbon;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ListPayrollRecords extends ListRecords
{
    use HasCollectionPreview;
    use HasPayrollSheetDraftState;
    use HasSheetHandover;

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
    public ?float $bulkBasicSalary = null;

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

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('selectedCompanyIds')
                    ->hiddenLabel()
                    ->placeholder(__('finance.payroll_records.sheet.search_companies_placeholder'))
                    ->options(fn () => $this->scopedPayrollCompaniesQuery()->pluck('trade_name', 'id'))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->live(),
            ]);
    }

    public function updatedFilterMode(): void
    {
        $this->sheetPage = 1;
        if ($this->filterMode === 'all_companies' && ! (auth()->user()?->canAccessAllCompanies() ?? false)) {
            $this->filterMode = 'single_company';
        }
        if ($this->filterMode === 'by_guarantor' && empty($this->selectedGuarantorId)) {
            $firstGuar = $this->guarantors->first();
            $this->selectedGuarantorId = $firstGuar?->id;
            $this->selectedGuarantor = $firstGuar?->name;
        }
        $this->loadSheet();
    }

    public function updatedSheetPerPage(): void
    {
        $this->sheetPage = 1;
        $this->recalculatePagination();
    }

    public function setSheetPage(int $pageNumber): void
    {
        $this->sheetPage = max(1, min($pageNumber, $this->totalSheetPages));
        $this->recalculatePagination();
    }

    public function nextSheetPage(): void
    {
        if ($this->sheetPage < $this->totalSheetPages) {
            $this->sheetPage++;
            $this->recalculatePagination();
        }
    }

    public function previousSheetPage(): void
    {
        if ($this->sheetPage > 1) {
            $this->sheetPage--;
            $this->recalculatePagination();
        }
    }

    /**
     * Recalculate pagination: totalSheetPages and paginatedRows.
     * Called after loadSheet() or whenever sheetPage/sheetPerPage changes.
     */
    public function recalculatePagination(): void
    {
        // Calculate total pages
        if ($this->sheetPerPage === 'all' || (int) $this->sheetPerPage <= 0) {
            $this->totalSheetPages = 1;
        } else {
            $count = count($this->employeeRows);
            $this->totalSheetPages = $count > 0 ? (int) ceil($count / (int) $this->sheetPerPage) : 1;
        }

        // Clamp current page
        if ($this->sheetPage > $this->totalSheetPages) {
            $this->sheetPage = $this->totalSheetPages;
        }
        if ($this->sheetPage < 1) {
            $this->sheetPage = 1;
        }

        // Calculate paginated rows
        if ($this->sheetPerPage === 'all' || (int) $this->sheetPerPage <= 0) {
            $this->paginatedRows = $this->employeeRows;
        } else {
            $offset = ($this->sheetPage - 1) * (int) $this->sheetPerPage;
            $this->paginatedRows = array_slice($this->employeeRows, $offset, (int) $this->sheetPerPage);
        }

        if ($this->loadedSheetView !== []) {
            $this->loadedSheetView['sheetPage'] = $this->sheetPage;
            $this->loadedSheetView['sheetPerPage'] = $this->sheetPerPage;
        }
    }

    public function updatedSelectedCompanyId(): void
    {
        $this->sheetPage = 1;
        if ($this->selectedCompanyId !== null && $this->selectedCompanyId !== '') {
            $this->selectedCompanyId = (int) $this->selectedCompanyId;
        } else {
            $this->selectedCompanyId = null;
        }
        $this->selectedEmployeeId = null;
        $this->loadSheet();
    }

    public function updatedSelectedCompanyIds(): void
    {
        $this->selectedCompanyIds = $this->normalizeSelectedCompanyIds($this->selectedCompanyIds);
        $this->sheetPage = 1;
        $this->loadSheet();
    }

    public function selectAllCompanies(): void
    {
        $this->selectedCompanyIds = $this->normalizeSelectedCompanyIds(
            $this->companies->pluck('id')->all()
        );
        $this->form->fill(['selectedCompanyIds' => $this->selectedCompanyIds]);
        $this->loadSheet();
    }

    public function deselectAllCompanies(): void
    {
        $this->selectedCompanyIds = [];
        $this->form->fill(['selectedCompanyIds' => []]);
        $this->loadSheet();
    }

    public function removeSelectedCompany(int $companyId): void
    {
        $target = (string) $companyId;
        $this->selectedCompanyIds = array_values(array_filter(
            $this->normalizeSelectedCompanyIds($this->selectedCompanyIds),
            fn (string $id): bool => $id !== $target
        ));
        $this->form->fill(['selectedCompanyIds' => $this->selectedCompanyIds]);
        $this->loadSheet();
    }

    /**
     * Normalize selected company IDs as unique string keys to match Filament Select option values in JS.
     */
    private function normalizeSelectedCompanyIds(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('strval', $ids),
            static fn (string $id): bool => $id !== '' && ctype_digit($id) && (int) $id > 0
        )));
    }

    public function updatedSelectedGuarantorId(): void
    {
        if ($this->selectedGuarantorId !== null && $this->selectedGuarantorId !== '') {
            $this->selectedGuarantorId = (int) $this->selectedGuarantorId;
            $this->selectedGuarantor = Guarantor::find($this->selectedGuarantorId)?->name;
        } else {
            $this->selectedGuarantorId = null;
            $this->selectedGuarantor = null;
        }
        $this->loadSheet();
    }

    public function updatedSelectedGuarantor(): void
    {
        $this->loadSheet();
    }

    public function clearGuarantor(): void
    {
        $this->selectedGuarantorId = null;
        $this->selectedGuarantor = null;
        $this->loadSheet();
    }

    public function setOperationType(string $type): void
    {
        if (! in_array($type, ['payroll', 'collection'], true)) {
            return;
        }

        $this->operationType = $type;
        $this->sheetPage = 1;
        $this->loadSheet();
    }

    public function setNationalityScope(string $scope): ?string
    {
        if (! PayrollBeneficiaryCategoryService::isValid($scope)) {
            return null;
        }

        $traceId = (string) Str::uuid();

        $this->nationalityScope = $scope;
        $this->selectedEmployeeId = null;
        $this->sheetPage = 1;
        $this->loadSheetWithTrace($traceId);

        return $traceId;
    }

    public function updatedOperationType(): void
    {
        $this->loadSheet();
    }

    public function updatedEmployeeScope(): void
    {
        if ($this->employeeScope === 'all') {
            $this->selectedEmployeeId = null;
        }
        $this->loadSheet();
    }

    public function updatedSelectedEmployeeId(): void
    {
        $this->loadSheet();
    }

    public function updatedPayrollMonth(): void
    {
        $this->sheetPage = 1;
        if ($this->payrollMonth) {
            try {
                $c = Carbon::parse($this->payrollMonth);
                $this->dateFrom = $c->copy()->startOfMonth()->toDateString();
                $this->dateTo = $c->copy()->endOfMonth()->toDateString();
            } catch (\Exception) {
            }
        }
        $this->loadSheet();
    }

    public function updatedSearchQuery(): void
    {
        $this->sheetPage = 1;
        $this->loadSheet();
    }

    public function switchTab(string $tab): void
    {
        $this->pageViewTab = $tab;
    }

    protected function scopedPayrollCompaniesQuery(): Builder
    {
        $user = auth()->user();
        $query = Company::query()->orderBy('trade_name');

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        return app(CompanyAuthorizationService::class)->scopeForAbility($query, $user, 'view_any_payroll_record');
    }

    /**
     * @return list<int>
     */
    protected function resolveActiveSheetCompanyIds(): array
    {
        if ($this->filterMode === 'single_company') {
            return is_numeric($this->selectedCompanyId) && (int) $this->selectedCompanyId > 0
                ? [(int) $this->selectedCompanyId]
                : [];
        }

        if ($this->filterMode === 'multiple_companies') {
            return array_values(array_unique(array_filter(
                array_map('intval', $this->selectedCompanyIds),
                static fn (int $id): bool => $id > 0,
            )));
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (array $row): int => (int) ($row['company_id'] ?? 0), $this->employeeRows),
            static fn (int $id): bool => $id > 0,
        )));
    }

    public function getCompaniesProperty(): Collection
    {
        return $this->scopedPayrollCompaniesQuery()->get(['id', 'trade_name']);
    }

    public function getGuarantorsProperty(): Collection
    {
        return Guarantor::where(function ($q) {
            $q->where('status', 'active')->orWhereNull('status');
        })
            ->orderBy('name')
            ->get(['id', 'name', 'national_id', 'phone', 'type', 'company_id']);
    }

    public function getCompanyEmployeesProperty(): Collection
    {
        $query = Employee::query()->where('status', 'active')->with(['user', 'details']);
        CompanyAccessScopeService::apply($query, 'view_any_payroll_record');
        PayrollBeneficiaryCategoryService::applyScope($query, $this->nationalityScope);

        if ($this->filterMode === 'single_company') {
            $query->where('company_id', $this->selectedCompanyId ?: 0);
        } elseif ($this->filterMode === 'multiple_companies') {
            $query->whereIn('company_id', $this->selectedCompanyIds);
        }

        return $query->get();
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
        $this->totalBasicAmount = $result['totals']['totalBasicAmount'];
        $this->totalAdditionalAmount = $result['totals']['totalAdditionalAmount'];
        $this->totalDeductionAmount = $result['totals']['totalDeductionAmount'];
        $this->totalNetAmount = $result['totals']['totalNetAmount'];
        $this->totalPaidAmount = $result['totals']['totalPaidAmount'];
        $this->totalPendingAmount = $result['totals']['totalPendingAmount'];
        $this->totalUnderApprovalAmount = $result['totals']['totalUnderApprovalAmount'] ?? 0.0;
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

        if ($skippedEmployees === []) {
            if ($this->skippedEmployeesWarningFingerprint !== null) {
                $this->skippedEmployeesWarningFingerprint = null;
                $this->dispatch('notificationClosed', id: $notificationId)->to(Notifications::class);
            }

            return;
        }

        $skippedEmployees = collect($skippedEmployees)->sortBy('employee_id')->values()->all();
        $fingerprint = hash('sha256', json_encode($skippedEmployees, JSON_THROW_ON_ERROR));

        if ($this->skippedEmployeesWarningFingerprint === $fingerprint) {
            return;
        }

        $this->skippedEmployeesWarningFingerprint = $fingerprint;

        $grouped = collect($skippedEmployees)->groupBy(fn (array $item): string => trim((string) ($item['message'] ?? '')));
        $blocks = [];
        foreach ($grouped as $reason => $items) {
            $previewNames = $items->take(3)->map(fn (array $item): string => e(trim(($item['name'] ?? '').' ('.($item['employee_number'] ?? '#'.$item['employee_id']).')')))->all();
            $remaining = $items->count() - count($previewNames);
            $namesLine = implode('، ', $previewNames);
            if ($remaining > 0) {
                $namesLine .= ' <strong>'.e(__('finance.payroll_records.sheet.skipped_employees_more', ['count' => $remaining])).'</strong>';
            }

            $blocks[] = '<div style="padding:0.45rem 0.6rem;border-radius:0.5rem;background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.25);">'
                .'<div style="font-weight:700;font-size:0.8rem;margin-bottom:0.2rem;">'.e($reason).' <span style="opacity:0.75;">('.$items->count().')</span></div>'
                .'<div style="font-size:0.76rem;line-height:1.5;opacity:0.9;">'.$namesLine.'</div>'
                .'</div>';
        }

        $body = new HtmlString(
            '<div style="display:flex;flex-direction:column;gap:0.45rem;max-height:14rem;overflow-y:auto;margin-top:0.25rem;">'
            .implode('', $blocks)
            .'</div>'
        );

        Notification::make($notificationId)
            ->title(__('finance.payroll_records.sheet.skipped_employees_title', ['count' => count($skippedEmployees)]))
            ->body($body)
            ->warning()
            ->persistent()
            ->send();
    }

    public function setPaymentScope(string $scope): void
    {
        $this->paymentScope = in_array($scope, ['all', 'paid', 'unpaid']) ? $scope : 'all';
        $this->sheetPage = 1;
        $this->loadSheet();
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

    public function toggleEmployeeCheck(int $employeeId): void
    {
        $row = collect($this->employeeRows)->first(fn ($row) => (int) $row['employee_id'] === $employeeId);
        if (! $row || empty($row['can_select_for_action']) || $this->isSheetRowConflicted($employeeId)) {
            unset($this->checkedEmployees[$employeeId]);
            $this->recalculateSelectionTotals();

            return;
        }

        $this->checkedEmployees[$employeeId] = ! ($this->checkedEmployees[$employeeId] ?? false);
        $this->recalculateSelectionTotals();
    }

    public function toggleCheckAll(bool $checkState): void
    {
        foreach ($this->employeeRows as $row) {
            $empId = (int) $row['employee_id'];
            $canSelect = ! empty($row['can_select_for_action']) && ! $this->isSheetRowConflicted($empId);
            $this->checkedEmployees[$empId] = $checkState && $canSelect;
        }
        $this->recalculateSelectionTotals();
    }

    public function recalculateSelectionTotals(): void
    {
        $this->treasuryPreviewRows = [];
        $this->previewDeductionCount = 0;
        $this->treasuryPreviewFingerprint = null;
        $count = 0;
        $amount = 0.0;

        foreach ($this->employeeRows as $row) {
            $empId = (int) ($row['employee_id'] ?? 0);
            if ($this->isSheetRowConflicted($empId)) {
                unset($this->checkedEmployees[$empId]);

                continue;
            }
            if ($empId <= 0 || empty($this->checkedEmployees[$empId]) || empty($row['can_select_for_action'])) {
                continue;
            }

            $available = round(max(0.0, (float) ($row['available_for_action'] ?? 0.0)), 2);
            $count++;
            $amount += $available;
        }

        $this->selectedForActionCount = $count;
        $this->selectedForActionAmount = round($amount, 2);
    }

    public function applyBulkBasicSalary(): void
    {
        $isCollection = $this->operationType === 'collection';

        if ($this->bulkBasicSalary === null || $this->bulkBasicSalary < 0) {
            Notification::make()
                ->title($isCollection
                    ? __('finance.payroll_records.sheet.bulk_collection_invalid')
                    : __('finance.payroll_records.sheet.bulk_salary_invalid'))
                ->warning()
                ->send();

            return;
        }

        $amount = round((float) $this->bulkBasicSalary, 2);
        $updatedCount = 0;
        $skippedProtectedCount = 0;
        $skippedConflictCount = 0;

        foreach ($this->employeeRows as &$row) {
            if ($this->isSheetRowConflicted((int) $row['employee_id'])) {
                $skippedConflictCount++;

                continue;
            }
            if (! empty($row['is_protected'])) {
                $skippedProtectedCount++;

                continue;
            }

            $this->applySheetRowAmount($row, $amount);
            $updatedCount++;
        }
        unset($row);

        $this->recalculateTotalsFromRows();
        $this->recalculatePagination();

        $body = __($isCollection
            ? 'finance.payroll_records.sheet.bulk_collection_applied_body'
            : 'finance.payroll_records.sheet.bulk_salary_applied_body', [
                'amount' => number_format($amount, 2),
                'count' => $updatedCount,
            ]);

        if ($skippedProtectedCount > 0) {
            $body .= ' — '.__('finance.payroll_records.sheet.bulk_salary_skipped_protected', ['count' => $skippedProtectedCount]);
        }
        if ($skippedConflictCount > 0) {
            $body .= ' - '.__('finance.payroll_records.sheet.bulk_salary_skipped_conflicted', ['count' => $skippedConflictCount]);
        }

        $notification = Notification::make()
            ->title($isCollection
                ? __('finance.payroll_records.sheet.bulk_collection_applied_title')
                : __('finance.payroll_records.sheet.bulk_salary_applied_title'))
            ->body($body);

        if ($updatedCount === 0 && $skippedConflictCount > 0) {
            $notification->title(__('finance.payroll_records.sheet.row_conflict_warning'))->warning();
        } else {
            $notification->success();
        }
        $notification->send();
    }

    public function updateRowBasicSalary(int $employeeId, mixed $newSalary): void
    {
        if ($this->isSheetRowConflicted($employeeId)) {
            Notification::make()->title(__('finance.payroll_records.sheet.row_conflict_warning'))->warning()->send();

            return;
        }

        $amount = max(0.0, round((float) $newSalary, 2));
        foreach ($this->employeeRows as &$row) {
            if ($row['employee_id'] === $employeeId) {
                if (! empty($row['is_protected'])) {
                    Notification::make()
                        ->title(__('finance.payroll_records.sheet.row_protected_warning'))
                        ->warning()
                        ->send();

                    return;
                }

                $this->applySheetRowAmount($row, $amount);
                break;
            }
        }
        unset($row);

        $this->recalculateTotalsFromRows();
        $this->recalculatePagination();
    }

    private function applySheetRowAmount(array &$row, float $amount): void
    {
        $isCollection = $this->operationType === 'collection';
        if ($isCollection) {
            $row['basic_salary'] = 0.0;
            $row['additional_amount'] = 0.0;
            $row['deduction_amount'] = 0.0;
            $net = $amount;
        } else {
            $row['basic_salary'] = $amount;
            $additions = (float) ($row['additional_amount'] ?? 0);
            $deductions = (float) ($row['deduction_amount'] ?? 0);
            $net = max(0.0, round($amount + $additions - $deductions, 2));
        }

        $row['net_amount'] = $net;
        $origPaid = (float) ($row['original_paid_amount'] ?? 0.0);
        $underApproval = (float) ($row['under_approval_amount'] ?? 0.0);
        $reservedDeduction = (float) ($row['reserved_deduction_amount'] ?? 0.0);
        $row['paid_amount'] = $origPaid;
        $row['remaining_amount'] = max(0.0, round($net - $origPaid, 2));
        $row['available_for_action'] = max(0.0, round($row['remaining_amount'] - $reservedDeduction - $underApproval, 2));
        $row['can_select_for_action'] = ($row['available_for_action'] > 0) || (! $isCollection && $reservedDeduction > 0);
    }

    public function recalculateTotalsFromRows(): void
    {
        $totalBasic = 0.0;
        $totalAdditional = 0.0;
        $totalDeduction = 0.0;
        $totalNet = 0.0;
        $totalPaid = 0.0;
        $totalPending = 0.0;
        $totalUnderApproval = 0.0;

        foreach ($this->employeeRows as $r) {
            $totalBasic += (float) ($r['basic_salary'] ?? 0);
            $totalAdditional += (float) ($r['additional_amount'] ?? 0);
            $totalDeduction += (float) ($r['deduction_amount'] ?? 0);
            $totalNet += (float) ($r['net_amount'] ?? 0);
            $totalPaid += (float) ($r['paid_amount'] ?? 0);
            $totalPending += (float) ($r['remaining_amount'] ?? 0);
            $totalUnderApproval += (float) ($r['under_approval_amount'] ?? 0);
        }

        $this->totalBasicAmount = round($totalBasic, 2);
        $this->totalAdditionalAmount = round($totalAdditional, 2);
        $this->totalDeductionAmount = round($totalDeduction, 2);
        $this->totalNetAmount = round($totalNet, 2);
        $this->totalPaidAmount = round($totalPaid, 2);
        $this->totalPendingAmount = round($totalPending, 2);
        $this->totalUnderApprovalAmount = round($totalUnderApproval, 2);
        $this->recalculateSelectionTotals();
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
        $user = auth()->user();
        if ($this->operationType !== 'payroll' || ! $user || (! $user->isSuperAdmin() && ! $user->can('submit_financial_request'))) {
            return;
        }

        if (! in_array(true, array_map('boolval', $this->checkedEmployees), true)) {
            Notification::make()->title(__('financial.payroll_treasury.select_employees'))->warning()->send();

            return;
        }

        $this->persistPayrollSheet('preview');
    }

    private function persistPayrollSheet(string $mode, ?string $expectedPreviewFingerprint = null, ?array $collectionChoices = null): bool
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

        if ($mode === 'preview') {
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

        $hasFailures = $result['failed'] !== [] || $result['save_failed'] !== [];
        if (! $hasFailures && $mode === 'submit') {
            $this->sheetAttemptKey = 'sheet:'.Str::uuid()->toString();
        }

        if ($this->operationType === 'collection' && $mode === 'submit') {
            PayrollCollectionNotification::summary($result, $this->payrollMonth);

            return ! $hasFailures;
        }

        $opLabel = $this->operationType === 'payroll'
            ? __('finance.payroll_records.sheet.op_payroll')
            : __('finance.payroll_records.sheet.op_collection');

        $summaryParts = [
            __('finance.payroll_records.sheet.save_success_body', ['count' => $result['saved_count'], 'month' => $this->payrollMonth]),
            __('finance.payroll_records.sheet.result_executed', ['count' => count($result['executed'])]),
        ];

        if (! empty($result['approval_request'])) {
            $summaryParts[] = __('financial.approval.submitted_number', ['number' => $result['approval_request']->request_number]);
        }
        if ($result['already_executed'] !== []) {
            $summaryParts[] = __('finance.payroll_records.sheet.result_already_executed', ['count' => count($result['already_executed'])]);
        }
        if ($result['pending'] !== []) {
            $summaryParts[] = __('finance.payroll_records.sheet.result_pending', ['count' => count($result['pending'])]);
        }
        $failureReasons = collect([...$result['failed'], ...$result['save_failed']])
            ->map(fn (array $item): string => trim((string) ($item['reason'] ?? $item['error'] ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($hasFailures) {
            $summaryParts[] = __('finance.payroll_records.sheet.result_failed', ['count' => count($result['failed']) + count($result['save_failed'])]);
            if ($failureReasons !== []) {
                $summaryParts[] = __('finance.payroll_records.sheet.result_reason', ['reason' => implode(' — ', $failureReasons)]);
            }
        }

        $notification = Notification::make()
            ->title(__($hasFailures ? 'finance.payroll_records.sheet.save_incomplete_title' : 'finance.payroll_records.sheet.save_success_title', ['op' => $opLabel]))
            ->body(implode(' | ', $summaryParts));

        if ($hasFailures) {
            $notification->warning()->persistent()->send();
        } else {
            $notification->success()->send();
        }

        return ! $hasFailures;
    }

    private function canPersistCurrentSheet(?User $user, string $mode): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->operationType === 'collection') {
            $auth = app(CompanyAuthorizationService::class);

            if ($auth->canAccessAnyCompanyFor($user, 'create_payroll_record', fresh: true, delegatedByPolicy: true)
                || $auth->canAccessAnyCompanyFor($user, 'update_payroll_record', fresh: true, delegatedByPolicy: true)) {
                return true;
            }

            if ($mode === 'submit') {
                return $auth->canAccessAnyCompanyFor($user, 'record_service_receipt', fresh: true);
            }

            return false;
        }

        return $user->isSuperAdmin()
            || $user->can('create_payroll_record')
            || $user->can('update_payroll_record')
            || ($mode !== 'draft' && $user->can('submit_financial_request'));
    }

    public function getCanSaveSheetDraftProperty(): bool
    {
        return $this->canPersistCurrentSheet(auth()->user(), 'draft');
    }

    public function getCanExecuteCollectionSheetProperty(): bool
    {
        $user = auth()->user();
        if ($this->operationType !== 'collection' || ! $user) {
            return false;
        }

        return app(CompanyAuthorizationService::class)->canAccessAnyCompanyFor($user, 'record_service_receipt');
    }

    /**
     * @return array{linked: bool, name: string}|null
     */
    public function getCurrentCollectorDisplayProperty(): ?array
    {
        $user = auth()->user();
        if ($this->operationType !== 'collection' || ! $user) {
            return null;
        }

        $employee = PayrollCollectionReceiptConnector::resolveActiveCollectorEmployee($user);
        if (! $employee) {
            return [
                'linked' => false,
                'name' => __('financial.fields.payroll_collector_unlinked'),
            ];
        }

        return [
            'linked' => true,
            'name' => $employee->user?->name ?? $user->name ?? ('#'.$employee->id),
        ];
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

    public function setArchiveYear(int $year): void
    {
        $this->archiveYear = (int) $year;
    }

    public function updatedArchiveYear(): void
    {
        $this->archiveYear = (int) $this->archiveYear;
    }

    public function setArchiveOperationType(string $type): void
    {
        $this->archiveOperationType = in_array($type, ['all', 'payroll', 'collection'], true) ? $type : 'all';
        $this->syncArchiveTableFilters();
    }

    public function updatedArchiveCompanyId(mixed $value): void
    {
        $id = is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        if ($id !== null && ! $this->companies->contains('id', $id)) {
            $id = null;
        }
        $this->archiveCompanyId = $id;
        $this->syncArchiveTableFilters();
    }

    public function toggleArchiveViewMode(string $mode): void
    {
        $this->archiveViewMode = in_array($mode, ['folders', 'table'], true) ? $mode : 'folders';
        if ($this->archiveViewMode === 'table') {
            $this->syncArchiveTableFilters();
        }
    }

    private function syncArchiveTableFilters(): void
    {
        $this->tableFilters['operation_type']['value'] = $this->archiveOperationType === 'all' ? null : $this->archiveOperationType;
        $this->tableFilters['company_id']['value'] = $this->archiveCompanyId;
        $this->resetPage();
    }

    public function openArchivedMonth(string $month, string $operationType = 'payroll'): void
    {
        $this->payrollMonth = $month;
        $this->operationType = $operationType;
        $this->paymentScope = 'all';
        $this->pageViewTab = 'sheet';
        $this->loadSheet();
    }

    public function printArchivedMonth(string $month, string $operationType = 'payroll', string $paymentScope = 'all'): void
    {
        $this->payrollMonth = $month;
        $this->operationType = $operationType;
        $this->paymentScope = $paymentScope;
        $this->printReportType = $operationType;
        $this->sheetPerPage = 'all';
        $this->pageViewTab = 'sheet';
        $this->loadSheetWithTrace(null, true);
    }

    public function getArchiveYearsProperty(): array
    {
        $companyId = $this->archiveCompanyId ?? $this->selectedCompanyId;
        $companyIds = $this->archiveCompanyId ? [$this->archiveCompanyId] : $this->selectedCompanyIds;

        return PayrollSheetService::getAvailablePayrollYears($companyId, $companyIds);
    }

    public function getArchivedPayrollMonthsProperty(): array
    {
        $companyId = $this->archiveCompanyId ?? $this->selectedCompanyId;
        $companyIds = $this->archiveCompanyId ? [$this->archiveCompanyId] : $this->selectedCompanyIds;

        return PayrollSheetService::getArchivedMonthsSummary(
            year: $this->archiveYear,
            operationType: 'payroll',
            companyId: $companyId,
            companyIds: $companyIds,
        );
    }

    public function getArchivedCollectionMonthsProperty(): array
    {
        $companyId = $this->archiveCompanyId ?? $this->selectedCompanyId;
        $companyIds = $this->archiveCompanyId ? [$this->archiveCompanyId] : $this->selectedCompanyIds;

        return PayrollSheetService::getArchivedMonthsSummary(
            year: $this->archiveYear,
            operationType: 'collection',
            companyId: $companyId,
            companyIds: $companyIds,
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            ...SectionSubNavigationActions::payroll('payroll'),
            CreateAction::make()->label(__('finance.payroll_records.actions.create_single')),
        ];
    }
}
