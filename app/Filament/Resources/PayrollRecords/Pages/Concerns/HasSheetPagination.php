<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use Livewire\Attributes\Computed;

trait HasSheetPagination
{
    #[Computed]
    public function totalSheetPages(): int
    {
        if ($this->sheetPerPage === 'all' || (int) $this->sheetPerPage <= 0) {
            return 1;
        }

        $count = count($this->employeeRows);

        return $count > 0 ? (int) ceil($count / (int) $this->sheetPerPage) : 1;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function paginatedRows(): array
    {
        if ($this->sheetPerPage === 'all' || (int) $this->sheetPerPage <= 0) {
            return $this->employeeRows;
        }

        $perPage = (int) $this->sheetPerPage;
        $page = max(1, min($this->sheetPage, $this->totalSheetPages));
        $offset = ($page - 1) * $perPage;

        return array_slice($this->employeeRows, $offset, $perPage);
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
     * Clamp sheetPage and invalidate computed pagination properties after row or page changes.
     */
    public function recalculatePagination(): void
    {
        unset($this->totalSheetPages, $this->paginatedRows);

        $totalPages = $this->totalSheetPages;
        if ($this->sheetPage > $totalPages) {
            $this->sheetPage = $totalPages;
        }
        if ($this->sheetPage < 1) {
            $this->sheetPage = 1;
        }

        unset($this->paginatedRows);

        if ($this->loadedSheetView !== []) {
            $this->loadedSheetView['sheetPage'] = $this->sheetPage;
            $this->loadedSheetView['sheetPerPage'] = $this->sheetPerPage;
        }
    }
}
