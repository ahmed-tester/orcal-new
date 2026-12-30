<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use App\Services\Payroll\PayrollSheetService;

trait HasPayrollArchive
{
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
}
