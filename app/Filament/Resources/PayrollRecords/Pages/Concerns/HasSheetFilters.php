<?php

namespace App\Filament\Resources\PayrollRecords\Pages\Concerns;

use App\Models\Guarantor;
use App\Services\Payroll\PayrollBeneficiaryCategoryService;
use App\Services\Payroll\Sheet\PayrollSheetAccessService;
use Carbon\Carbon;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

trait HasSheetFilters
{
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
        return PayrollSheetAccessService::scopedPayrollCompaniesQuery(auth()->user());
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
        return PayrollSheetAccessService::companyEmployees(
            $this->filterMode,
            $this->nationalityScope,
            $this->selectedCompanyId,
            $this->selectedCompanyIds,
        );
    }

    public function setPaymentScope(string $scope): void
    {
        $this->paymentScope = in_array($scope, ['all', 'paid', 'unpaid']) ? $scope : 'all';
        $this->sheetPage = 1;
        $this->loadSheet();
    }
}
