<?php

namespace App\Policies;

use App\Models\JobTitle;
use App\Models\User;
use App\Policies\Concerns\AuthorizesCompanyManagement;
use App\Services\Employees\JobTitleService;

class JobTitlePolicy
{
    use AuthorizesCompanyManagement;
    use HasSuperAdminBypass;

    public function viewAny(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_job_title', null, 'viewAny');
    }

    public function view(User $user, JobTitle $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'view_any_job_title', $model, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'create_job_title', null, 'create');
    }

    public function update(User $user, JobTitle $model): bool
    {
        return $this->allowsCompanyCatalogAction($user, 'update_job_title', $model, 'update');
    }

    public function delete(User $user, JobTitle $model): bool
    {
        if (JobTitleService::archiveBlockMessage($model) !== null) {
            return false;
        }

        return $this->allowsCompanyCatalogAction($user, 'delete_job_title', $model, 'delete');
    }
}
