<?php

namespace App\Services\Printing;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Services\CompanyFormService;
use App\Services\HijriDateService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

class EmployeesStatementService
{
    /**
     * Export or render the Employees & Owners statement.
     */
    public function export(Request $request): Response
    {
        $statementType = (string) $request->query('statement_type', 'all');
        $companyId = $request->query('company_id', 'all');
        $status = (string) $request->query('status', 'all');
        $nationality = $this->normalizeNationalityForStatementType(
            $statementType,
            (string) $request->query('nationality', 'all')
        );
        $exportMode = (string) $request->query('export_mode', 'print');

        $user = auth()->user();
        $isSuperAdmin = $user?->isSuperAdmin() ?? false;
        $authorizedCompanyIds = $user ? array_map('intval', CompanyFormService::getAuthorizedCompanyIds($user)) : [];

        $this->authorizeCompanyAccess($isSuperAdmin, $authorizedCompanyIds, $companyId);
        $companyTitle = $this->resolveCompanyTitle($companyId);

        $employees = $this->queryEmployees($statementType, $nationality, $companyId, $status, $isSuperAdmin, $authorizedCompanyIds);
        $owners = $this->queryOwners($statementType, $nationality, $companyId, $status, $isSuperAdmin, $authorizedCompanyIds);

        [$records, $stats] = $this->buildRecordsAndStats($statementType, $employees, $owners);
        [$title, $typeLabel] = $this->resolveTitles($statementType, $nationality);

        if ($exportMode === 'pdf') {
            return $this->exportPdf($title, $typeLabel, $companyTitle, $records, $stats);
        }

        return response()->view('exports.employees-statement-print', [
            'title' => $title,
            'type_label' => $typeLabel,
            'statement_type' => $statementType,
            'company_title' => $companyTitle,
            'status' => $status,
            'records' => $records,
            'stats' => $stats,
            'date_label' => now()->format('Y/m/d'),
            'hijri_date' => HijriDateService::formatDual(now(), true),
            'printed_by' => auth()->user()?->name ?? __('exports.common.admin'),
        ]);
    }

    /**
     * Normalize contradictory nationality filters based on the selected statement type.
     */
    protected function normalizeNationalityForStatementType(string $statementType, string $nationality): string
    {
        if ($statementType === 'owners_only') {
            return 'all';
        }

        if (in_array($statementType, ['employees_only', 'dual_only'], true)) {
            return match ($nationality) {
                'owners_only' => 'all',
                'saudi_and_owners' => 'saudi',
                default => $nationality,
            };
        }

        return $nationality;
    }

    /**
     * @param  array<int, int>  $authorizedCompanyIds
     */
    protected function authorizeCompanyAccess(bool $isSuperAdmin, array $authorizedCompanyIds, mixed $companyId): void
    {
        if ($isSuperAdmin) {
            return;
        }

        if (empty($authorizedCompanyIds)) {
            abort(403, __('exports.employees_statement.no_authorized_companies'));
        }

        if (! empty($companyId) && $companyId !== 'all' && ! in_array((int) $companyId, $authorizedCompanyIds, true)) {
            abort(403, __('exports.employees_statement.unauthorized_company'));
        }
    }

    protected function resolveCompanyTitle(mixed $companyId): string
    {
        if (empty($companyId) || $companyId === 'all') {
            return __('exports.employees_statement.all_authorized_companies');
        }

        $company = Company::find($companyId);

        return $company?->trade_name ?? __('exports.common.company_fallback', ['id' => $companyId]);
    }

    /**
     * @param  array<int, int>  $authorizedCompanyIds
     * @return Collection<int, Employee>
     */
    protected function queryEmployees(
        string $statementType,
        string $nationality,
        mixed $companyId,
        string $status,
        bool $isSuperAdmin,
        array $authorizedCompanyIds
    ): Collection {
        $includeEmployees = $statementType !== 'owners_only' && $nationality !== 'owners_only';
        if (! $includeEmployees) {
            return collect();
        }

        $query = Employee::with(['user.owners', 'company', 'branch', 'department', 'jobTitle', 'details']);

        if ($statementType === 'dual_only') {
            $query->whereHas('user.owners');
        }

        if (! empty($companyId) && $companyId !== 'all') {
            $query->where('company_id', (int) $companyId);
        } elseif (! $isSuperAdmin) {
            $query->whereIn('company_id', $authorizedCompanyIds);
        }

        if (! empty($status) && $status !== 'all') {
            $query->where('status', $status);
        }

        if (in_array($nationality, ['saudi', 'saudi_and_owners'], true)) {
            $query->saudi();
        } elseif ($nationality === 'foreign') {
            $query->foreign();
        }

        return $query->orderBy('id', 'desc')->get();
    }

    /**
     * @param  array<int, int>  $authorizedCompanyIds
     * @return Collection<int, Owner>
     */
    protected function queryOwners(
        string $statementType,
        string $nationality,
        mixed $companyId,
        string $status,
        bool $isSuperAdmin,
        array $authorizedCompanyIds
    ): Collection {
        $includeOwners = match ($statementType) {
            'employees_only' => false,
            'owners_only' => true,
            'dual_only' => $nationality !== 'owners_only',
            default => in_array($nationality, ['owners_only', 'saudi_and_owners', 'all'], true),
        };

        if (! $includeOwners) {
            return collect();
        }

        $query = Owner::with(['user.employee', 'company']);

        if ($statementType === 'dual_only') {
            $query->whereHas('user.employee', function ($q) use ($nationality) {
                if (in_array($nationality, ['saudi', 'saudi_and_owners'], true)) {
                    $q->saudi();
                } elseif ($nationality === 'foreign') {
                    $q->foreign();
                }
            });
        }

        if (! empty($companyId) && $companyId !== 'all') {
            $query->where('company_id', (int) $companyId);
        } elseif (! $isSuperAdmin) {
            $query->whereIn('company_id', $authorizedCompanyIds);
        }

        if (! empty($status) && $status !== 'all') {
            $query->where('status', $status);
        }

        return $query->orderBy('id', 'desc')->get();
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @param  Collection<int, Owner>  $owners
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, int>}
     */
    protected function buildRecordsAndStats(string $statementType, Collection $employees, Collection $owners): array
    {
        $records = [];
        $stats = [
            'employees_only_count' => 0,
            'owners_only_count' => 0,
            'dual_count' => 0,
        ];
        $seenUserIds = [];

        if ($statementType === 'employees_only') {
            foreach ($employees as $employee) {
                $isOwner = $employee->user?->owners?->isNotEmpty() ?? false;
                $isOwner ? $stats['dual_count']++ : $stats['employees_only_count']++;
                $records[] = $this->mapEmployeeRecord($employee, $isOwner);
            }

            return [$records, $stats];
        }

        if ($statementType === 'owners_only') {
            foreach ($owners as $owner) {
                $isEmployee = (bool) $owner->user?->employee;
                $isEmployee ? $stats['dual_count']++ : $stats['owners_only_count']++;
                $records[] = $this->mapOwnerRecord($owner, $isEmployee);
            }

            return [$records, $stats];
        }

        if ($statementType === 'dual_only') {
            foreach ($employees as $employee) {
                if (! ($employee->user?->owners?->isNotEmpty())) {
                    continue;
                }
                $stats['dual_count']++;
                if ($employee->user_id) {
                    $seenUserIds[$employee->user_id] = true;
                }
                $records[] = $this->mapEmployeeRecord($employee, true);
            }

            foreach ($owners as $owner) {
                if (($owner->user_id && isset($seenUserIds[$owner->user_id])) || ! $owner->user?->employee) {
                    continue;
                }
                $stats['dual_count']++;
                if ($owner->user_id) {
                    $seenUserIds[$owner->user_id] = true;
                }
                $records[] = $this->mapOwnerRecord($owner, true);
            }

            return [$records, $stats];
        }

        foreach ($employees as $employee) {
            $isOwner = $employee->user?->owners?->isNotEmpty() ?? false;
            $isOwner ? $stats['dual_count']++ : $stats['employees_only_count']++;
            if ($employee->user_id) {
                $seenUserIds[$employee->user_id] = true;
            }
            $records[] = $this->mapEmployeeRecord($employee, $isOwner);
        }

        foreach ($owners as $owner) {
            if ($owner->user_id && isset($seenUserIds[$owner->user_id])) {
                continue;
            }
            $isEmployee = (bool) $owner->user?->employee;
            $isEmployee ? $stats['dual_count']++ : $stats['owners_only_count']++;
            $records[] = $this->mapOwnerRecord($owner, $isEmployee);
        }

        return [$records, $stats];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapEmployeeRecord(Employee $employee, bool $isOwner): array
    {
        $dash = __('exports.common.dash');

        return [
            'name' => $employee->user?->name ?? $dash,
            'capacity' => $isOwner
                ? __('employees.fields.capacity_employee_and_owner')
                : __('employees.fields.capacity_employee'),
            'capacity_code' => $isOwner ? 'employee_and_owner' : 'employee',
            'national_id' => $employee->details?->national_id ?? $employee->details?->iqama_number ?? $dash,
            'company_name' => $employee->company?->trade_name ?? $dash,
            'branch_name' => $employee->branch?->name ?? $dash,
            'department_name' => $employee->department?->name ?? $dash,
            'job_title' => $employee->metadata['job_title'] ?? $employee->jobTitle?->name ?? $employee->details?->profession ?? $dash,
            'phone' => $employee->user?->phone ?? $dash,
            'status' => $employee->status instanceof \BackedEnum ? $employee->status->value : (string) ($employee->status ?? 'active'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapOwnerRecord(Owner $owner, bool $isEmployee): array
    {
        $dash = __('exports.common.dash');

        return [
            'name' => $owner->user?->name ?? $dash,
            'capacity' => $isEmployee
                ? __('owners.fields.capacity_employee_and_owner')
                : __('owners.fields.capacity_owner'),
            'capacity_code' => $isEmployee ? 'employee_and_owner' : 'owner',
            'national_id' => $owner->national_id ?? $dash,
            'company_name' => $owner->company?->trade_name ?? $dash,
            'branch_name' => $dash,
            'department_name' => __('exports.employees_statement.owners_department'),
            'job_title' => $owner->ownership_percentage
                ? __('exports.employees_statement.ownership_percentage', ['percentage' => $owner->ownership_percentage])
                : __('exports.employees_statement.owner_role'),
            'phone' => $owner->user?->phone ?? $dash,
            'status' => $owner->status instanceof \BackedEnum ? $owner->status->value : (string) ($owner->status ?? 'active'),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function resolveTitles(string $statementType, string $nationality): array
    {
        $suffix = match ($nationality) {
            'saudi', 'saudi_and_owners' => __('exports.employees_statement.nationality_suffixes.saudi'),
            'foreign' => __('exports.employees_statement.nationality_suffixes.foreign'),
            'owners_only' => __('exports.employees_statement.nationality_suffixes.owners_only'),
            default => '',
        };

        $title = match ($statementType) {
            'owners_only' => __('exports.employees_statement.titles.owners_only'),
            'employees_only' => __('exports.employees_statement.titles.employees_only', ['suffix' => $suffix]),
            'dual_only' => __('exports.employees_statement.titles.dual_only', ['suffix' => $suffix]),
            default => match ($nationality) {
                'saudi' => __('exports.employees_statement.titles.saudi'),
                'owners_only' => __('exports.employees_statement.titles.owners_only'),
                'saudi_and_owners' => __('exports.employees_statement.titles.saudi_and_owners'),
                'foreign' => __('exports.employees_statement.titles.foreign'),
                default => __('exports.employees_statement.titles.all'),
            },
        };

        $typeLabel = match ($statementType) {
            'owners_only' => __('exports.employees_statement.type_labels.owners_only'),
            'employees_only' => __('exports.employees_statement.type_labels.employees_only', ['suffix' => $suffix]),
            'dual_only' => __('exports.employees_statement.type_labels.dual_only', ['suffix' => $suffix]),
            default => match ($nationality) {
                'saudi' => __('exports.employees_statement.type_labels.saudi'),
                'owners_only' => __('exports.employees_statement.type_labels.owners_only_filter'),
                'saudi_and_owners' => __('exports.employees_statement.type_labels.saudi_and_owners'),
                'foreign' => __('exports.employees_statement.type_labels.foreign'),
                default => __('exports.employees_statement.type_labels.all'),
            },
        };

        return [$title, $typeLabel];
    }

    /**
     * @param  array<int, array<string, mixed>>  $records
     * @param  array<string, int>  $stats
     */
    protected function exportPdf(string $title, string $typeLabel, string $companyTitle, array $records, array $stats): Response
    {
        $dash = __('exports.common.dash');
        $rows = [];

        foreach ($records as $index => $row) {
            $rows[] = [
                $index + 1,
                "<strong>{$row['name']}</strong>",
                $row['capacity'],
                $row['national_id'],
                $row['company_name'],
                ($row['branch_name'] !== $dash ? $row['branch_name'].' / ' : '').$row['department_name'],
                $row['job_title'],
                $row['phone'],
                $row['status'] === 'active' ? __('exports.common.active') : $row['status'],
            ];
        }

        return ExportPdfService::exportTableReport(
            title: $title,
            headers: __('exports.employees_statement.headers'),
            rows: $rows,
            options: [
                'orientation' => 'L',
                'company_name' => $companyTitle,
                'subtitle' => $typeLabel,
                'totals' => [
                    __('exports.employees_statement.totals.total_records') => __('exports.employees_statement.totals.total_records_value', ['count' => count($rows)]),
                    __('exports.employees_statement.totals.employees_only') => $stats['employees_only_count'],
                    __('exports.employees_statement.totals.owners_only') => $stats['owners_only_count'],
                    __('exports.employees_statement.totals.dual') => $stats['dual_count'],
                ],
                'filename' => 'employees-statement-'.date('Ymd-His'),
            ]
        );
    }
}
