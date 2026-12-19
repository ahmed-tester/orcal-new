<?php

namespace App\Observers;

use App\Models\Company;
use App\Models\Employee;
use App\Models\TaskAssignment;
use App\Models\User;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class TaskAssignmentObserver
{
    /**
     * Handle the TaskAssignment "creating" event.
     */
    public function creating(TaskAssignment $assignment): void
    {
        $this->ensureEligibleSaudiEmployee($assignment);

        if (empty($assignment->transaction_number)) {
            $assignment->transaction_number = $this->generateTransactionNumber();
        }

        if (empty($assignment->created_by)) {
            $assignment->created_by = Auth::id();
        }
    }

    /**
     * Handle the TaskAssignment "updating" event.
     */
    public function updating(TaskAssignment $assignment): void
    {
        if ($assignment->isDirty('employee_id')) {
            $this->ensureEligibleSaudiEmployee($assignment);
        }
    }

    private function ensureEligibleSaudiEmployee(TaskAssignment $assignment): void
    {
        $employee = $assignment->employee_id ? Employee::with('user')->find($assignment->employee_id) : null;

        if (! EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee)) {
            throw ValidationException::withMessages([
                'employee_id' => __('tasks.validation.saudi_only'),
            ]);
        }
    }

    /**
     * Handle the TaskAssignment "created" event.
     */
    public function created(TaskAssignment $assignment): void
    {
        $this->notifyAssignedEmployee($assignment);
    }

    /**
     * Handle the TaskAssignment "updated" event.
     */
    public function updated(TaskAssignment $assignment): void
    {
        if ($assignment->wasChanged('employee_id')) {
            $this->notifyAssignedEmployee($assignment);
        }
    }

    /**
     * Send in-app notification to the assigned employee's user account.
     */
    protected function notifyAssignedEmployee(TaskAssignment $assignment): void
    {
        $assignment->unsetRelation('employee');
        $assignment->loadMissing('employee.user');
        $assigneeName = $assignment->employee?->user?->name
            ?? __('employees.single').' #'.$assignment->employee_id;
        $parameters = [
            'number' => $assignment->transaction_number,
            'assignee' => $assigneeName,
            'creator' => $assignment->creator?->name ?? Auth::user()?->name ?? __('tasks.creator_default'),
        ];
        $context = [
            'routing_mode' => 'task_assignment_targeted',
            'expected_employee_id' => (int) $assignment->employee_id,
        ];
        $assigneeUser = $assignment->employee?->user;
        if ($assigneeUser) {
            $context['recipient_content'][$assigneeUser->id] = [
                'title' => __('tasks.notifications.new_assignment_assignee_title'),
                'body' => __('tasks.notifications.new_assignment_assignee_body', $parameters),
            ];
        }

        NotificationDispatcher::translated(
            record: $assignment,
            eventKey: 'TaskAssigned',
            titleKey: 'tasks.notifications.new_assignment_title',
            bodyKey: 'tasks.notifications.new_assignment_body',
            parameters: $parameters,
            icon: 'heroicon-o-clipboard-document-check',
            color: 'success',
            context: $context,
        );
    }

    /**
     * Generate unique transaction number based on company number and date.
     */
    public function generateTransactionNumber(?User $user = null): string
    {
        $user = $user ?? Auth::user();
        $company = null;

        if ($user) {
            $company = $user->employee?->company;
            if (! $company && method_exists($user, 'isSuperAdminOrOwner') && $user->isSuperAdminOrOwner()) {
                $company = Company::first();
            }
        }

        if (! $company) {
            $company = Company::first();
        }

        $companyPrefix = $company?->company_number ?: ($company ? 'COM-'.$company->id : 'ORG');
        $prefix = $companyPrefix.'-ASN-'.date('Ymd').'-';
        $nextNumber = (TaskAssignment::max('id') ?? 0) + 1;
        $candidate = $prefix.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);

        while (TaskAssignment::withoutGlobalScopes()->where('transaction_number', $candidate)->exists()) {
            $nextNumber++;
            $candidate = $prefix.str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
