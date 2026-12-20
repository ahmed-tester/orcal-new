<?php

namespace App\Policies;

use App\Models\TaskAssignment;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class TaskAssignmentPolicy
{
    use AuthorizesCompanyManagement;

    public static function isGloballyHardDenied(string $ability, mixed $subject): bool
    {
        return $subject instanceof TaskAssignment
            && $subject->isDocumentRenewal()
            && in_array($ability, ['update', 'delete'], true);
    }

    public function before(User $user, string $ability, mixed $record = null): ?bool
    {
        if (self::isGloballyHardDenied($ability, $record)) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return null;
    }

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_task_assignment');
    }

    public function view(User $user, TaskAssignment $model): bool
    {
        if ($model->isDocumentRenewal()) {
            $companyId = (int) ($model->metadata['company_id'] ?? $model->items()->value('company_id') ?? 0);
            if ($companyId > 0) {
                return $this->companyAuth()->can($user, 'view_any_task_assignment', $companyId, delegatedByPolicy: true);
            }
        }

        return $this->allowsCompanyAction($user, 'view_any_task_assignment', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_task_assignment');
    }

    public function update(User $user, TaskAssignment $model): bool
    {
        if ($model->isDocumentRenewal()) {
            return false;
        }

        return $this->allowsCompanyAction($user, 'update_task_assignment', $model);
    }

    public function delete(User $user, TaskAssignment $model): bool
    {
        if ($model->isDocumentRenewal()) {
            return false;
        }

        return $this->allowsCompanyAction($user, 'delete_task_assignment', $model);
    }
}
