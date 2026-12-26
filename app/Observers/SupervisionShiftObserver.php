<?php

namespace App\Observers;

use App\Models\Employee;
use App\Models\SupervisionShift;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Illuminate\Validation\ValidationException;

class SupervisionShiftObserver
{
    public function saving(SupervisionShift $shift): void
    {
        if ($shift->exists && $shift->isDirty('schedule_type')) {
            $originalScheduleType = $shift->getOriginal('schedule_type');
            $wasRotation = $originalScheduleType !== null;
            $isRotation = $shift->schedule_type !== null;

            if ($wasRotation !== $isRotation) {
                throw ValidationException::withMessages([
                    'schedule_type' => __('tasks.supervision_shifts.validation.mode_immutable'),
                ]);
            }
        }

        if ($shift->schedule_type !== null && ! $shift->isRotationSchedule()) {
            throw ValidationException::withMessages([
                'schedule_type' => __('tasks.supervision_shifts.validation.invalid_schedule_type'),
            ]);
        }

        if ($shift->isRotationSchedule()) {
            if ($shift->type !== 'shift' || $shift->company_id !== null || $shift->task_id !== null) {
                throw ValidationException::withMessages([
                    'schedule_type' => __('tasks.supervision_shifts.validation.invalid_rotation_envelope'),
                ]);
            }
        }

        if ($shift->supervisor_id && (! $shift->exists || $shift->isDirty('supervisor_id') || $shift->isDirty('schedule_type'))) {
            $supervisor = Employee::with('user')->find($shift->supervisor_id);

            $eligible = $shift->isRotationSchedule()
                ? EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($supervisor)
                : EmployeePerformanceAccessService::isEligibleSupervisorCandidate($supervisor);

            if (! $eligible) {
                throw ValidationException::withMessages([
                    'supervisor_id' => $shift->isRotationSchedule()
                        ? __('tasks.supervision_shifts.validation.rotation_supervisor_ineligible')
                        : __('tasks.validation.supervisor_ineligible'),
                ]);
            }
        }

        if (is_array($shift->assigned_employees) && $shift->assigned_employees !== [] && (! $shift->exists || $shift->isDirty('assigned_employees'))) {
            $memberIds = array_values(array_unique(array_filter(array_map('intval', $shift->assigned_employees))));
            $eligibleMap = EmployeePerformanceAccessService::filterEligibleSaudiTaskEmployeeIds($memberIds);

            foreach ($memberIds as $memberId) {
                if (! isset($eligibleMap[$memberId])) {
                    throw ValidationException::withMessages([
                        'assigned_employees' => __('tasks.validation.saudi_only'),
                    ]);
                }
            }
        }
    }

    public function saved(SupervisionShift $shift): void
    {
        if (! $shift->isLegacyRecord()) {
            return;
        }

        $this->markWasTaskSupervisor($shift);
    }

    public function deleting(SupervisionShift $shift): void
    {
        if (! $shift->isLegacyRecord()) {
            return;
        }

        $this->markWasTaskSupervisor($shift);
    }

    private function markWasTaskSupervisor(SupervisionShift $shift): void
    {
        if (! $shift->supervisor_id) {
            return;
        }

        $employee = Employee::find($shift->supervisor_id);
        if (! $employee) {
            return;
        }

        $meta = is_array($employee->metadata) ? $employee->metadata : [];
        if (empty($meta['was_task_supervisor'])) {
            $meta['was_task_supervisor'] = true;
            $employee->forceFill(['metadata' => $meta])->saveQuietly();
        }
    }
}
