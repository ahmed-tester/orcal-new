<?php

namespace App\Services\Payroll\Sheet;

use App\Enums\PaymentStatus;
use App\Models\Employee;
use App\Models\Payroll\PayrollRecord;
use App\Services\Payroll\PayrollCollectionDeletionService;
use App\Services\Payroll\PayrollEntitlementService;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PayrollEmployeeRecordService
{
    /**
     * Retrieve or instantiate a new PayrollRecord for single employee edit modal.
     */
    public static function findOrCreateEmployeeRecord(
        int $employeeId,
        string $operationType,
        string $payrollMonth,
        ?string $note = null,
        ?array $row = null,
        ?string $beneficiaryCategory = null,
    ): ?PayrollRecord {
        PayrollSheetScope::assertOperationType($operationType);
        $monthDate = Carbon::parse($payrollMonth ?: now())->startOfMonth()->toDateString();
        $candidateCompanyId = (int) (Employee::query()->whereKey($employeeId)->value('company_id') ?? ($row['company_id'] ?? 0));

        return DB::transaction(function () use ($employeeId, $operationType, $note, $row, $beneficiaryCategory, $monthDate, $candidateCompanyId): ?PayrollRecord {
            $companyLocked = $candidateCompanyId > 0
                && DB::table('companies')->where('id', $candidateCompanyId)->lockForUpdate()->first() !== null;

            $actor = auth()->user();
            $employeeQuery = Employee::query()->whereKey($employeeId);
            if ($actor) {
                PayrollSheetScope::apply($employeeQuery);
            }
            $emp = $employeeQuery->lockForUpdate()->first();
            if (! $emp || empty($emp->company_id)) {
                return null;
            }
            if (! $companyLocked || (int) $emp->company_id !== $candidateCompanyId) {
                PayrollSheetScope::invalidContext();
            }

            $recordQuery = PayrollRecord::query()
                ->where('company_id', $emp->company_id)
                ->where('employee_id', $employeeId)
                ->where('operation_type', $operationType)
                ->whereDate('payroll_month', $monthDate);
            if ($actor) {
                PayrollSheetScope::apply($recordQuery);
            }
            $record = $recordQuery->lockForUpdate()->first();
            if ($row !== null) {
                PayrollSheetScope::assertRowContext($emp, $record, $row, $operationType, $monthDate, $beneficiaryCategory);
            }

            if ($record) {
                if ($actor && ! Gate::forUser($actor)->allows('view', $record)) {
                    throw new AuthorizationException(__('financial.errors.out_of_company_scope'));
                }

                return $record;
            }
            if ($actor && ! Gate::forUser($actor)->allows('create', PayrollRecord::class)) {
                throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
            }

            return static::createEmployeeRecord($emp, $operationType, $monthDate, $note);
        });
    }

    private static function createEmployeeRecord(Employee $emp, string $operationType, string $monthDate, ?string $note): ?PayrollRecord
    {
        if ($operationType === 'collection') {
            return PayrollRecord::create([
                'company_id' => $emp->company_id,
                'employee_id' => $emp->id,
                'operation_type' => 'collection',
                'payroll_month' => $monthDate,
                'record_date' => now()->toDateString(),
                'basic_salary' => 0,
                'overtime_amount' => 0,
                'rewards_amount' => 0,
                'additional_amount' => 0,
                'advance_deduction' => 0,
                'absence_deduction' => 0,
                'deduction_amount' => 0,
                'net_amount' => 0,
                'paid_amount' => 0,
                'remaining_amount' => 0,
                'payment_status' => PaymentStatus::UNPAID,
                'notes' => $note,
                'created_by' => auth()->id(),
            ]);
        }

        if ($operationType === 'payroll') {
            return PayrollEntitlementService::upsertMonthlyPayroll($emp->id, $monthDate, [
                'only_if_missing' => true,
                'skip_if_financially_impacted' => true,
                'return_record_when_protected' => true,
                'notes' => $note,
            ]);
        }

        PayrollSheetScope::invalidContext();
    }

    /**
     * Delete an employee payroll record and its linked payments.
     */
    public static function deleteEmployeeRecord(
        int $employeeId,
        string $operationType,
        string $payrollMonth,
        ?int $recordId = null,
        ?array $row = null,
        ?string $beneficiaryCategory = null,
    ): bool {
        PayrollSheetScope::assertOperationType($operationType);
        $actor = auth()->user();
        $c = Carbon::parse($payrollMonth ?: now());

        $recordQuery = PayrollRecord::query()
            ->where('employee_id', $employeeId)
            ->where('operation_type', $operationType)
            ->whereYear('payroll_month', $c->year)
            ->whereMonth('payroll_month', $c->month);

        if ($recordId) {
            $recordQuery->whereKey($recordId);
        }

        if ($actor) {
            PayrollSheetScope::apply($recordQuery);
        }

        $candidateCompanyId = $row !== null
            ? (int) (Employee::query()->whereKey($employeeId)->value('company_id') ?? ($row['company_id'] ?? 0))
            : (int) ((clone $recordQuery)->value('company_id') ?? 0);

        return DB::transaction(function () use ($recordQuery, $actor, $employeeId, $operationType, $c, $row, $beneficiaryCategory, $candidateCompanyId): bool {
            $companyLocked = $candidateCompanyId > 0
                && DB::table('companies')->where('id', $candidateCompanyId)->lockForUpdate()->first() !== null;

            if ($row !== null) {
                $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->first();
                if (! $employee) {
                    PayrollSheetScope::invalidContext();
                }
                if ((int) $employee->company_id > 0 && (! $companyLocked || (int) $employee->company_id !== $candidateCompanyId)) {
                    PayrollSheetScope::invalidContext();
                }
                $recordQuery->where('company_id', $employee->company_id);
            }
            $record = $recordQuery->lockForUpdate()->first();
            if ($row !== null) {
                PayrollSheetScope::assertRowContext($employee, $record, $row, $operationType, $c->copy()->startOfMonth()->toDateString(), $beneficiaryCategory);
                if ($record && empty($row['existing_id'])) {
                    PayrollSheetScope::invalidContext();
                }
            }

            if (! $record) {
                return false;
            }

            if ((int) $record->company_id > 0 && (! $companyLocked || (int) $record->company_id !== $candidateCompanyId)) {
                PayrollSheetScope::invalidContext();
            }

            if ($record->isCollection() && $record->isManaged()) {
                if (! $companyLocked || (int) $record->company_id <= 0) {
                    PayrollSheetScope::invalidContext();
                }

                return PayrollCollectionDeletionService::deleteLockedCollection($record, $actor);
            }

            if ($actor && ! Gate::forUser($actor)->allows('delete', $record)) {
                throw new AuthorizationException(__('financial.errors.unauthorized_submit_request'));
            }

            return (bool) $record->delete();
        });
    }
}
