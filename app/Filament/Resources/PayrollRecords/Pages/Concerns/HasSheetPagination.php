<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

trait HasSheetPagination
{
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
}
