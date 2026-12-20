<?php

namespace App\Services\Tasks;

use App\Enums\TaskStatus;
use App\Enums\UserType;
use App\Models\Employee;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\CompanyAccessScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TaskAssignmentBulkCreationService
{
    public const MODE_SELECTED = 'selected';

    public const MODE_ALL = 'all';

    /**
     * Base query for active, non-temporary Saudi employees within the user's authorized company/branch scope.
     */
    public static function eligibleEmployeesQuery(): Builder
    {
        return CompanyAccessScopeService::apply(Employee::query())
            ->where('employees.status', 'active')
            ->nonTemporary()
            ->saudi()
            ->whereDoesntHave('user', fn (Builder $query) => $query->where('user_type', UserType::FOREIGN_EMPLOYEE));
    }

    /**
     * Format employee display label consistently with CompanyFormService::makeEmployeeSelect.
     */
    public static function formatEmployeeLabel(Employee $employee): string
    {
        $name = $employee->user?->name ?? __('employees.single')." #{$employee->id}";
        $number = $employee->employee_number ? " ({$employee->employee_number})" : '';

        return $name.$number;
    }

    /**
     * Preloaded options map [employee_id => label] for eligible Saudi employees.
     *
     * @return array<int, string>
     */
    public static function eligibleEmployeeOptions(): array
    {
        return self::eligibleEmployeesQuery()
            ->with('user')
            ->orderBy('employees.id')
            ->get()
            ->filter(fn (Employee $employee): bool => EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee))
            ->mapWithKeys(fn (Employee $employee): array => [
                $employee->id => self::formatEmployeeLabel($employee),
            ])
            ->all();
    }

    /**
     * Search eligible Saudi employees by name or employee number.
     *
     * @return array<int, string>
     */
    public static function searchEligibleEmployeeOptions(?string $search): array
    {
        $search = trim((string) $search);

        return self::eligibleEmployeesQuery()
            ->with('user')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $sub) use ($search): void {
                    $sub->where('employee_number', 'like', "%{$search}%")
                        ->orWhere('metadata->name_en', 'like', "%{$search}%")
                        ->orWhereHas('user', fn (Builder $userQuery) => $userQuery->where('name', 'like', "%{$search}%"));
                });
            })
            ->orderBy('employees.id')
            ->limit(50)
            ->get()
            ->filter(fn (Employee $employee): bool => EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee))
            ->mapWithKeys(fn (Employee $employee): array => [
                $employee->id => self::formatEmployeeLabel($employee),
            ])
            ->all();
    }

    /**
     * Count all currently eligible Saudi employees in the user's authorized scope.
     */
    public static function eligibleEmployeesCount(): int
    {
        return self::eligibleEmployeesQuery()
            ->with('user')
            ->get()
            ->filter(fn (Employee $employee): bool => EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee))
            ->count();
    }

    /**
     * Create independent TaskAssignment records (with cloned items) for one, selected, or all eligible Saudi employees.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, TaskAssignment>
     */
    public static function create(array $data, ?User $actor = null): Collection
    {
        $mode = (string) ($data['assignment_mode'] ?? self::MODE_SELECTED);

        if (! in_array($mode, [self::MODE_SELECTED, self::MODE_ALL], true)) {
            throw ValidationException::withMessages([
                'assignment_mode' => __('tasks.validation.employees_required'),
            ]);
        }

        $targets = self::resolveTargetEmployees($mode, $data);
        $items = array_values(is_array($data['items'] ?? null) ? $data['items'] : []);

        if ($targets->count() > 1) {
            foreach ($items as $itemData) {
                $rawStatus = $itemData['status'] ?? TaskStatus::PENDING->value;
                $statusValue = $rawStatus instanceof TaskStatus ? $rawStatus->value : (string) $rawStatus;

                if ($statusValue === TaskStatus::TRANSFERRED->value) {
                    throw ValidationException::withMessages([
                        'items' => __('tasks.validation.bulk_transfer_not_allowed'),
                    ]);
                }
            }
        }

        return DB::transaction(function () use ($data, $actor, $mode, $targets, $items): Collection {
            $batchId = $targets->count() > 1 ? (string) Str::uuid() : null;
            $createdBy = $actor?->id ?? Auth::id();
            $createdAssignments = new Collection;

            foreach ($targets as $employee) {
                $assignment = TaskAssignment::create([
                    'assignment_date' => $data['assignment_date'] ?? now()->toDateString(),
                    'employee_id' => $employee->id,
                    'from_date' => $data['from_date'] ?? null,
                    'to_date' => $data['to_date'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $createdBy,
                    'metadata' => $batchId !== null ? [
                        'bulk_batch_id' => $batchId,
                        'bulk_mode' => $mode,
                        'bulk_total_count' => $targets->count(),
                    ] : null,
                ]);

                foreach ($items as $itemData) {
                    if (empty($itemData['task_id'])) {
                        continue;
                    }

                    $assignment->items()->create([
                        'task_id' => (int) $itemData['task_id'],
                        'status' => $itemData['status'] ?? TaskStatus::PENDING->value,
                        'weight' => (float) ($itemData['weight'] ?? 0),
                        'due_date' => $itemData['due_date'] ?? null,
                        'notes' => $itemData['notes'] ?? null,
                        'metadata' => is_array($itemData['metadata'] ?? null) ? $itemData['metadata'] : null,
                    ]);
                }

                $assignment->recalculateTotals();
                $createdAssignments->push($assignment);
            }

            return $createdAssignments;
        });
    }

    /**
     * Resolve and validate the collection of eligible target employees.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Employee>
     */
    private static function resolveTargetEmployees(string $mode, array $data): Collection
    {
        if ($mode === self::MODE_ALL) {
            $targets = self::eligibleEmployeesQuery()
                ->with('user')
                ->orderBy('employees.id')
                ->get()
                ->filter(fn (Employee $employee): bool => EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee))
                ->values();

            if ($targets->isEmpty()) {
                throw ValidationException::withMessages([
                    'assignment_mode' => __('tasks.validation.no_eligible_employees'),
                ]);
            }

            return $targets;
        }

        $rawIds = $data['employee_ids'] ?? (isset($data['employee_id']) ? [$data['employee_id']] : []);
        $selectedIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($rawIds) ? $rawIds : [$rawIds]),
            fn (int $id): bool => $id > 0,
        )));

        if ($selectedIds === []) {
            throw ValidationException::withMessages([
                'employee_ids' => __('tasks.validation.employees_required'),
            ]);
        }

        $targets = self::eligibleEmployeesQuery()
            ->with('user')
            ->whereIn('employees.id', $selectedIds)
            ->orderBy('employees.id')
            ->get()
            ->filter(fn (Employee $employee): bool => EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee))
            ->values();

        if ($targets->count() !== count($selectedIds)) {
            throw ValidationException::withMessages([
                'employee_ids' => __('tasks.validation.saudi_only'),
            ]);
        }

        return $targets;
    }
}
