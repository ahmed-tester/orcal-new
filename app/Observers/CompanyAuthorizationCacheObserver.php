<?php

namespace App\Observers;

use App\Models\EmployeeDetail;
use App\Models\Owner;
use App\Models\User;
use App\Services\Authorization\AuthorizationRequestCache;
use App\Services\CompanyAuthorizationService;
use App\Services\Layer3CompanySupervisionService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class CompanyAuthorizationCacheObserver
{
    public function saved(Model $model): void
    {
        $this->invalidateForModel($model, deleted: false);
        $this->scheduleRenewalReevaluationForModel($model, deleted: false);
    }

    public function deleted(Model $model): void
    {
        $this->invalidateForModel($model, deleted: true);
        $this->scheduleRenewalReevaluationForModel($model, deleted: true);
    }

    protected function scheduleRenewalReevaluationForModel(Model $model, bool $deleted): void
    {
        if ($model instanceof Owner) {
            $companyIds = array_values(array_unique(array_filter([
                (int) $model->getOriginal('company_id'),
                (int) $model->company_id,
            ])));

            if ($companyIds !== []) {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit($companyIds);
            }

            return;
        }

        if ($model instanceof User && ($deleted || $model->wasChanged(['status', 'user_type']))) {
            DocumentRenewalRequestService::scheduleReevaluationAfterCommit();

            return;
        }

        if ($model instanceof EmployeeDetail && ($deleted || $model->wasRecentlyCreated || $model->wasChanged(['nationality', 'employee_id']))) {
            DocumentRenewalRequestService::scheduleReevaluationAfterCommit();
        }
    }

    protected function invalidateForModel(Model $model, bool $deleted): void
    {
        if (! $this->hasResolvedAuthorizationCache()) {
            return;
        }

        if ($model instanceof User) {
            if ($deleted || $model->wasChanged(['status', 'user_type'])) {
                $this->invalidateUserIds([$model->getKey()]);
            }

            return;
        }

        if ($model instanceof Owner) {
            $this->invalidateUserIds([
                $model->getOriginal('user_id'),
                $model->user_id,
            ]);

            return;
        }

        if ($model instanceof Role || $model instanceof Permission) {
            app(CompanyAuthorizationService::class)->invalidateCache();

            return;
        }

        if ($model instanceof EmployeeDetail) {
            if ($deleted || $model->wasRecentlyCreated || $model->wasChanged(['nationality', 'employee_id'])) {
                $this->invalidateEmployeeIds([
                    $model->getOriginal('employee_id'),
                    $model->employee_id,
                ]);
            }
        }
    }

    /**
     * @param  array<int, mixed>  $employeeIds
     */
    protected function invalidateEmployeeIds(array $employeeIds): void
    {
        $normalized = Layer3CompanySupervisionService::normalizeIds($employeeIds);
        if ($normalized === []) {
            return;
        }

        $userIds = DB::table('employees')
            ->whereIn('id', $normalized)
            ->pluck('user_id')
            ->all();

        $this->invalidateUserIds($userIds);
    }

    /**
     * @param  array<int, mixed>  $userIds
     */
    protected function invalidateUserIds(array $userIds): void
    {
        $normalized = Layer3CompanySupervisionService::normalizeIds($userIds);
        if ($normalized === []) {
            return;
        }

        $auth = app(CompanyAuthorizationService::class);
        foreach ($normalized as $userId) {
            $auth->invalidateCache($userId);
        }
    }

    protected function hasResolvedAuthorizationCache(): bool
    {
        return app()->resolved(AuthorizationRequestCache::class)
            || app()->resolved(CompanyAuthorizationService::class)
            || app()->resolved(Layer3CompanySupervisionService::class);
    }
}
