<?php

namespace App\Policies;

use App\Models\TaskAssignment;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;

class TaskAssignmentPolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyViewAny($user, 'view_any_task_assignment');
    }

    public function view(User $user, TaskAssignment $model): bool
    {
        return $this->allowsCompanyAction($user, 'view_any_task_assignment', $model);
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCreate($user, 'create_task_assignment');
    }

    public function update(User $user, TaskAssignment $model): bool
    {
        return $this->allowsCompanyAction($user, 'update_task_assignment', $model);
    }

    public function delete(User $user, TaskAssignment $model): bool
    {
        return $this->allowsCompanyAction($user, 'delete_task_assignment', $model);
    }
}
