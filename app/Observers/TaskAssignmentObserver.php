<?php

namespace App\Observers;

use App\Models\Company;
use App\Models\Employee;
use App\Models\TaskAssignment;
use App\Models\UnifiedDeficiencyTask;
use App\Models\User;
use App\Services\CodeGeneratorService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Tasks\EmployeePerformanceAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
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

        $renewalContext = DocumentRenewalClaimService::activeAssignmentContext();

        if (empty($assignment->transaction_number)) {
            if ($renewalContext !== null) {
                $companyId = (int) $renewalContext['company_id'];
                $companyPrefix = 'ASN-C'.$companyId;
                $assignment->transaction_number = CodeGeneratorService::generate(
                    modelClass: TaskAssignment::class,
                    column: 'transaction_number',
                    prefix: $companyPrefix,
                    padLength: 4,
                    datePart: 'Ymd',
                    scopeQuery: static fn ($query) => $query->where('transaction_number', 'like', $companyPrefix.'-%'),
                    ignoreCompany: true,
                    sequenceFromMaximum: true,
                );
            } else {
                $assignment->transaction_number = $this->generateTransactionNumber();
            }
        }

        $isSystemAutoAssigned = $renewalContext !== null && ($renewalContext['auto_assigned'] ?? false) === true;

        if (! $isSystemAutoAssigned && empty($assignment->created_by)) {
            $assignment->created_by = Auth::id();
        }
    }

    /**
     * Handle the TaskAssignment "updating" event.
     */
    public function updating(TaskAssignment $assignment): void
    {
        if ($assignment->isDocumentRenewal() && ! TaskAssignment::isRenewalGuardBypassed()) {
            $protected = ['employee_id', 'assignment_date', 'from_date', 'to_date', 'created_by', 'metadata'];
            foreach ($protected as $field) {
                if ($assignment->isDirty($field)) {
                    throw ValidationException::withMessages([
                        $field => __('document_renewals.errors.renewal_assignment_protected'),
                    ]);
                }
            }
        }

        if ($assignment->isDirty('employee_id')) {
            $this->ensureEligibleSaudiEmployee($assignment);
        }
    }

    /**
     * Handle the TaskAssignment "deleting" event.
     */
    public function deleting(TaskAssignment $assignment): void
    {
        if ($assignment->isDocumentRenewal() && ! TaskAssignment::isRenewalGuardBypassed()) {
            throw ValidationException::withMessages([
                'assignment' => __('document_renewals.errors.renewal_assignment_protected'),
            ]);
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
        if ($this->isVerifiedDocumentRenewalAssignment($assignment)) {
            return;
        }

        $this->notifyAssignedEmployee($assignment);
    }

    /**
     * Handle the TaskAssignment "updated" event.
     */
    public function updated(TaskAssignment $assignment): void
    {
        if ($this->isVerifiedDocumentRenewalAssignment($assignment)) {
            return;
        }

        if ($assignment->wasChanged('employee_id')) {
            $this->notifyAssignedEmployee($assignment);
        }
    }

    private function isVerifiedDocumentRenewalAssignment(TaskAssignment $assignment): bool
    {
        $context = DocumentRenewalClaimService::activeAssignmentContext();
        if ($context !== null) {
            return true;
        }

        $meta = is_array($assignment->metadata) ? $assignment->metadata : [];
        $renewalRequestId = (int) ($meta['renewal_request_id'] ?? 0);
        if (($meta['source'] ?? null) !== 'document_renewal' || $renewalRequestId <= 0) {
            return false;
        }

        return UnifiedDeficiencyTask::query()
            ->whereKey($renewalRequestId)
            ->where('deficiency_type', UnifiedDeficiencyTask::TYPE_DOCUMENT_RENEWAL)
            ->exists();
    }

    /**
     * Send in-app notification to the assigned employee's user account.
     */
    protected function notifyAssignedEmployee(TaskAssignment $assignment): void
    {
        $assignment->unsetRelation('employee');

        NotificationDispatcher::translated(
            record: $assignment,
            eventKey: 'TaskAssigned',
            titleKey: 'tasks.notifications.new_assignment_title',
            bodyKey: 'tasks.notifications.new_assignment_body',
            parameters: [
                'number' => $assignment->transaction_number,
                'creator' => $assignment->creator?->name ?? Auth::user()?->name ?? __('tasks.creator_default'),
            ],
            icon: 'heroicon-o-clipboard-document-check',
            color: 'success',
            context: [
                'routing_mode' => 'task_assignment_targeted',
                'expected_employee_id' => (int) $assignment->employee_id,
            ],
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
