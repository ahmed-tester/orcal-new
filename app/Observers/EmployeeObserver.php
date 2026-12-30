<?php

namespace App\Observers;

use App\Enums\UserType;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Payroll\PayrollPayment;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use App\Services\Employees\EmployeeServiceDurationService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Operations\OperationsAuditService;
use App\Services\PersonCapacityService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class EmployeeObserver
{
    public function creating(Employee $employee): void
    {
        if (empty($employee->employee_number)) {
            $employee->employee_number = Employee::generateNextEmployeeNumber($employee->company_id);
        }
    }

    public function saving(Employee $employee): void
    {
        $this->guardAuthorization($employee);

        $employee->basic_salary = (float) ($employee->basic_salary ?? 0);

        $employee->contract_duration = $employee->contract_duration
            ?: EmployeeServiceDurationService::calculateContractDuration(
                $employee->hire_date,
                $employee->contract_end_date
            );

        // Persist duration metrics in metadata JSON column without touching unrelated keys
        $meta = is_array($employee->metadata)
            ? $employee->metadata
            : (is_string($employee->metadata) ? (json_decode($employee->metadata, true) ?? []) : []);

        $days = EmployeeServiceDurationService::calculateDaysServed(
            $employee->hire_date,
            $employee->termination_date ?? $employee->contract_end_date
        );

        $computed = [
            'days_served' => $days,
            'days_served_formatted' => $days !== null ? EmployeeServiceDurationService::formatDaysServed($days) : null,
            'time_since_termination' => EmployeeServiceDurationService::calculateTimeSinceTermination($employee->termination_date),
        ];

        $employee->metadata = array_merge(
            array_diff_key($meta, $computed),
            array_filter($computed, fn ($value) => $value !== null)
        );
    }

    public function saved(Employee $employee): void
    {
        if ($employee->wasRecentlyCreated || $employee->wasChanged([
            'department_id',
            'status',
            'employment_type',
            'company_id',
            'user_id',
        ])) {
            app(CompanyAuthorizationService::class)->invalidateCache();
            DocumentRenewalRequestService::scheduleReevaluationAfterCommit();
        }

        if ($employee->wasChanged('department_id') && Schema::hasTable('unified_audit_logs')) {
            $companyId = $employee->company_id ?? $employee->getOriginal('company_id');
            if ($companyId) {
                OperationsAuditService::record(
                    companyId: (int) $companyId,
                    transactionId: null,
                    actionType: 'employee_department_changed',
                    oldStatus: $employee->getOriginal('department_id') ? 'department:'.$employee->getOriginal('department_id') : null,
                    newStatus: $employee->department_id ? 'department:'.$employee->department_id : null,
                    payload: [
                        'employee_id' => $employee->id,
                        'old_department_id' => $employee->getOriginal('department_id'),
                        'new_department_id' => $employee->department_id,
                    ],
                    userId: auth()->id(),
                );
            }
        }
    }

    public function forceDeleting(Employee $employee): void
    {
        // A database cascade would bypass PayrollPaymentObserver.
        if (PayrollPayment::query()->where('employee_id', $employee->getKey())
            ->whereNull('payroll_record_id')->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages([
                'employee_id' => __('finance.payroll_records.permanent_deletion.errors.archived_employee_payment'),
            ]);
        }
    }

    public function deleted(Employee $employee): void
    {
        app(CompanyAuthorizationService::class)->invalidateCache();
        DocumentRenewalRequestService::scheduleReevaluationAfterCommit();

        if ($employee->isForceDeleting()) {
            PersonCapacityService::cleanupOrphanedUser($employee->user_id, 'employee', $employee->id);
        }
    }

    public function restored(Employee $employee): void
    {
        app(CompanyAuthorizationService::class)->invalidateCache();
        DocumentRenewalRequestService::scheduleReevaluationAfterCommit();
    }

    public function forceDeleted(Employee $employee): void
    {
        app(CompanyAuthorizationService::class)->invalidateCache();
        DocumentRenewalRequestService::scheduleReevaluationAfterCommit();
        PersonCapacityService::cleanupOrphanedUser($employee->user_id, 'employee', $employee->id);
    }

    protected function guardAuthorization(Employee $employee): void
    {
        if (! auth()->check()) {
            return;
        }

        $actor = auth()->user();
        if (! $actor instanceof User || $actor->isSuperAdmin()) {
            return;
        }

        $auth = app(CompanyAuthorizationService::class);

        if ($employee->isDirty('company_id') && $employee->company_id !== null) {
            $shouldEnforceCompanyScope = $employee->exists
                || $auth->hasAnyManagedCompany($actor, fresh: true)
                || collect([
                    'create_saudi_employee',
                    'create_foreign_employee',
                    'create_employee',
                ])->contains(fn (string $perm): bool => $auth->hasExplicitPermission($actor, $perm, fresh: true));

            if ($shouldEnforceCompanyScope && ! in_array((int) $employee->company_id, $auth->accessibleCompanyIds($actor, fresh: true), true)) {
                throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
            }
        }

        if (! $employee->isDirty('department_id')) {
            return;
        }

        if ($employee->user_id !== null && (int) $employee->user_id === (int) $actor->id) {
            throw new AuthorizationException(__('financial.errors.unauthorized_action'));
        }

        $previousCompanies = $employee->exists
            ? $this->resolveLayer3DepartmentCompanies($employee->getOriginal('department_id') ? (int) $employee->getOriginal('department_id') : null)
            : [];
        $targetCompanies = $this->resolveLayer3DepartmentCompanies($employee->department_id ? (int) $employee->department_id : null);

        if ($previousCompanies === [] && $targetCompanies === []) {
            return;
        }

        $allowed = $auth->canManageDepartmentAssignment(
            actor: $actor,
            targetCompanyIds: $targetCompanies,
            targetEmployeeUserId: $employee->user_id ? (int) $employee->user_id : null,
            fresh: true,
            operation: $this->resolveDepartmentAssignmentOperation($employee),
            previousCompanyIds: $previousCompanies,
            departmentLayer: 3,
            targetDepartmentId: $employee->department_id ? (int) $employee->department_id : null,
        );

        if (! $allowed) {
            throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
        }
    }

    /**
     * @return list<int>
     */
    protected function resolveLayer3DepartmentCompanies(?int $departmentId): array
    {
        if (! $departmentId) {
            return [];
        }

        $dept = Department::query()->with('companies:id')->find($departmentId);
        if (! $dept instanceof Department) {
            return [];
        }

        $chain = Layer3CompanySupervisionService::validateLayer3DepartmentChain($dept, fresh: true);

        return $chain['ok'] ? $chain['company_ids'] : [];
    }

    protected function resolveDepartmentAssignmentOperation(Employee $employee): string
    {
        $userType = $employee->user?->user_type;
        $isForeign = $userType === UserType::FOREIGN_EMPLOYEE
            || ($employee->relationLoaded('details')
                && $employee->details?->nationality !== null
                && ! Layer3CompanySupervisionService::isSaudiNationality($employee->details->nationality));

        if ($employee->exists) {
            return $isForeign
                ? CompanyAuthorizationService::DEPT_OP_UPDATE_FOREIGN_EMPLOYEE
                : CompanyAuthorizationService::DEPT_OP_UPDATE_SAUDI_EMPLOYEE;
        }

        return $isForeign
            ? CompanyAuthorizationService::DEPT_OP_CREATE_FOREIGN_EMPLOYEE
            : CompanyAuthorizationService::DEPT_OP_CREATE_SAUDI_EMPLOYEE;
    }
}
