<?php

namespace App\Services\Performance;

use App\Enums\ViolationPaymentStatus;
use App\Models\Employee;
use App\Services\Attendance\AttendanceSummaryService;
use App\Services\Leaves\LeaveSummaryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PerformanceAccessDetails
{
    public static function load(array $p, array $companies, string $section, array $request): array
    {
        $page = (int) ($request['page'] ?? 1);
        $focus = (int) ($request['focus'] ?? 0);
        abort_if($focus && ! isset($companies[$focus]), 403);
        $filters = $p['filters'];
        $filters['company_id'] = $focus ? [$focus] : array_keys($companies);
        $filters['branch_id'] = $p['scope']['branch_scope']['effective_branch_id'];
        $team = $p['access']['is_supervisor_viewer'] ? $p['scope']['supervisor_scope']['team_employee_ids'] : null;
        $base = compact('section', 'companies', 'focus', 'page') + ['more' => false, 'rows' => [], 'records' => []];
        if (! $companies) {
            return $base;
        }

        if (in_array($section, ['financial', 'documents', 'licenses'], true)) {
            abort_if($focus, 404);
            $batch = array_slice($companies, ($page - 1) * 5, 5, true);
            $base['more'] = count($companies) > $page * 5;
            $base['companies'] = $batch;
            foreach ($batch as $id => $company) {
                $base['rows'][$id] = self::companyMetrics($section, $filters, $id, $p['tabs']);
            }

            return $base;
        }

        $query = $section === 'employees'
            ? self::employees($p, $filters['company_id'])
            : self::statement($section, $filters, $team);
        if ($focus) {
            $records = $query->simplePaginate(12, ['*'], 'page', $page);
            $base['records'] = $records->getCollection()->map(fn ($row) => self::record($section, $row))->all();
            $base['more'] = $records->hasMorePages();
        } else {
            $base['rows'] = self::grouped($section, $query);
            $base['companies'] = collect($companies)->sortByDesc(
                fn ($company, $id) => $base['rows'][$id]['count'] ?? 0
            )->all();
        }

        return $base;
    }

    private static function companyMetrics(string $section, array $filters, int $id, array $tabs): array
    {
        $filters['company_id'] = [$id];
        if ($section === 'financial') {
            $data = CompanyFinancialPerformanceService::overview($filters, [$id]);
            if (! $tabs['financial']['sub_sections']['treasury']) {
                $data['treasury'] = null;
            }

            return PerformanceAccessReport::metrics($section, ['financial' => $data]);
        }

        return PerformanceAccessReport::metrics($section, ['compliance' => CompanyCompliancePerformanceService::getStats($filters)]);
    }

    private static function statement(string $section, array $filters, ?array $team): Builder
    {
        $wf = ['company_id' => $filters['company_id'], 'branch_id' => $filters['branch_id']];
        $start = $filters['resolved_start_date'];

        return match ($section) {
            'violations' => CompanyViolationsPerformanceService::getStatementQuery($filters),
            'tickets' => CompanyTicketsPerformanceService::getStatementQuery($filters),
            'tasks', 'late_tasks' => CompanyDepartmentPerformanceService::getTasksStatementQuery($filters, $section === 'tasks' ? 'due' : 'score_overdue'),
            'deficiencies', 'late_deficiencies' => CompanyDepartmentPerformanceService::getDeficienciesStatementQuery($filters, $section === 'deficiencies' ? 'all' : 'score_overdue'),
            'services', 'completed', 'overdue' => CompanyDepartmentPerformanceService::getServicesStatementQuery($filters, $section === 'services' ? 'active' : $section),
            'attendance' => AttendanceSummaryService::summaryQuery($wf + ['month' => substr($start, 0, 7)], $team)->orderBy('employees.id'),
            'leaves' => LeaveSummaryService::summaryQuery($wf + ['year' => (int) substr($start, 0, 4)], false)
                ->when($team !== null, fn ($q) => $q->whereIn('employees.id', $team))->orderBy('employees.id'),
        };
    }

    public static function employees(array $preview, array $ids): Builder
    {
        $user = auth()->user();
        $branch = $preview['scope']['branch_scope']['effective_branch_id'];
        $team = $preview['scope']['supervisor_scope'];

        return Employee::query()->nonTemporary()->whereIn('employees.company_id', $ids)
            ->when($branch, fn ($q, $id) => $q->where('employees.branch_id', $id))
            ->when($team['is_supervisor_viewer'], fn ($q) => $q->whereIn('employees.id', $team['team_employee_ids']))
            ->when(! $user->can('view_any_foreign_employee'), fn ($q) => $q->saudi())
            ->when(! $user->can('view_any_saudi_employee'), fn ($q) => $q->foreign())
            ->with(['user', 'department.parent.parent.manager.user', 'department.parent.manager.user', 'department.manager.user', 'branch', 'jobTitle'])
            ->orderBy('employees.id');
    }

    private static function grouped(string $section, Builder $query): array
    {
        $column = match ($section) {
            'tasks', 'late_tasks' => 'COALESCE(task_assignment_items.company_id, employees.company_id)',
            default => $query->getModel()->qualifyColumn('company_id'),
        };
        $totals = $query->toBase()->reorder()->select([])->selectRaw("$column as company_key, COUNT(*) as count")->groupBy(DB::raw($column));
        if ($section === 'violations') {
            $totals->selectRaw('SUM(violation_amount) as amount, SUM(paid_amount) as paid, SUM(remaining_amount) as remaining,
                SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END) as fully_paid_count', [ViolationPaymentStatus::PAID->value]);
        } elseif ($section === 'attendance') {
            $totals->selectRaw('SUM(att.present_days) as present_days, SUM(att.late_days) as late_days, SUM(att.absent_days) as absent_days');
        } elseif ($section === 'leaves') {
            $totals->selectRaw('COUNT(alv.active_leave_id) as on_leave_today_count, SUM(lv.pending_leaves_count) as pending_requests_count, SUM(lv.total_approved_days) as total_approved_days');
        }

        return $totals->get()->mapWithKeys(function ($row) {
            $id = $row->company_key;
            unset($row->company_key);

            return [$id => array_map(fn ($value) => $value ?? 0, (array) $row)];
        })->all();
    }

    private static function record(string $section, object $row): array
    {
        $values = match ($section) {
            'violations' => ['number' => $row->violation_number ?: $row->id, 'date' => $row->getRawOriginal('violation_date'), 'amount' => $row->violation_amount, 'paid' => $row->paid_amount, 'remaining' => $row->remaining_amount],
            'tickets' => ['number' => $row->ticket_number, 'title' => $row->subject, 'requester' => $row->user?->name, 'responsible' => $row->assignedTo?->name],
            'tasks', 'late_tasks' => ['number' => $row->id, 'title' => $row->task?->name, 'responsible' => $row->taskAssignment?->employee?->user?->name, 'due' => $row->getRawOriginal('due_date')],
            'deficiencies', 'late_deficiencies' => ['number' => $row->task_code, 'title' => $row->title, 'responsible' => $row->responsibleEmployee?->user?->name, 'due' => $row->getRawOriginal('due_date')],
            'services', 'completed', 'overdue' => ['number' => $row->transaction_number, 'title' => $row->service_name ?: $row->service?->name, 'responsible' => $row->executor?->user?->name],
            'employees' => self::employee($row),
            'attendance' => ['name' => $row->user?->name, 'present_days' => $row->present_days, 'absent_days' => $row->absent_days, 'late_days' => $row->late_days],
            'leaves' => ['name' => $row->user?->name, 'pending_requests_count' => $row->pending_leaves_count, 'total_approved_days' => $row->total_approved_days],
        };

        return array_filter($values, fn ($value) => filled($value)) ?: ['number' => $row->id];
    }

    private static function employee(Employee $row): array
    {
        $dept = $row->department;
        $root = $dept?->parent?->parent ?? $dept?->parent ?? $dept;

        return ['name' => $row->user?->name, 'number' => $row->employee_number, 'job' => $row->jobTitle?->name,
            'branch' => $row->branch?->name, 'department' => $dept?->name,
            'administration' => $root?->name, 'manager' => $root?->manager?->user?->name];
    }
}
