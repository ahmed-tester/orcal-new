<?php

namespace App\Observers;

use App\Models\Department;
use App\Services\CompanyAuthorizationService;
use App\Services\Departments\DepartmentHierarchyService;
use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

class DepartmentObserver
{
    public function creating(Department $department): void
    {
        if (blank($department->department_code)) {
            $department->department_code = DepartmentHierarchyService::generateCode($department->parent_id);
        }

        DepartmentHierarchyService::assertCodeAvailable($department);

        if (blank($department->sort_order)) {
            $department->sort_order = DepartmentHierarchyService::nextSortOrder($department->parent_id);
        }

        if (blank($department->description)) {
            $department->description = null;
        }
        if (blank($department->manager_id)) {
            $department->manager_id = null;
        }
    }

    public function saving(Department $department): void
    {
        if ($department->exists && filled($department->getOriginal('department_code'))) {
            $department->department_code = $department->getOriginal('department_code');
        }
        if (blank($department->description)) {
            $department->description = null;
        }
        if (blank($department->manager_id)) {
            $department->manager_id = null;
        }

        if ($department->exists && $department->isDirty('manager_id') && ! auth()->user()?->isSuperAdmin()) {
            throw new AuthorizationException;
        }

        $companyIds = $department->pendingCompanyIds ?? ($department->is_global
            ? ($department->exists ? $department->companies()->pluck('companies.id')->all() : [])
            : array_filter([(int) $department->company_id]));

        $isFirstLayerGroup = $department->parent_id === null
            && (bool) $department->is_global
            && $companyIds === []
            && $department->company_id === null;

        if ($department->manager_id !== null) {
            if (! $isFirstLayerGroup) {
                if ($department->isDirty('parent_id') && $department->parent_id !== null) {
                    $department->manager_id = null;
                } else {
                    throw ValidationException::withMessages([
                        'manager_id' => __('organization.departments.hierarchy.errors.manager_only_for_first_layer'),
                    ]);
                }
            } elseif (! $department->exists || $department->isDirty('manager_id')) {
                DepartmentHierarchyService::assertManagerValid(
                    (int) $department->manager_id,
                    $department->parent_id !== null ? (int) $department->parent_id : null,
                    (bool) $department->is_global,
                    $companyIds,
                    $department->company_id !== null ? (int) $department->company_id : null,
                );
            }
        }

        if ($department->exists && $department->sort_order === null) {
            $department->sort_order = $department->getOriginal('sort_order') ?? 0;
        }

        if ($department->isDirty('parent_id')) {
            DepartmentHierarchyService::assertCodeAvailable($department);
            DepartmentHierarchyService::assertParentAssignable($department, $department->parent_id);

            $targetLevel = DepartmentHierarchyService::targetLevelForParent($department->parent_id);
            if ($targetLevel > DepartmentHierarchyService::MAX_DEPTH
                || ($department->exists && ($targetLevel + DepartmentHierarchyService::subtreeDepth((int) $department->id) - 1) > DepartmentHierarchyService::MAX_DEPTH)) {
                throw ValidationException::withMessages([
                    'parent_id' => __('organization.departments.hierarchy.errors.max_depth_exceeded'),
                ]);
            }

            if ($department->exists && ! $department->parent_id && (! $department->is_global
                || ($department->pendingCompanyIds ?? $department->companies()->pluck('companies.id')->all()) !== [])) {
                throw ValidationException::withMessages([
                    'parent_id' => __('organization.departments.hierarchy.errors.root_requires_group_scope'),
                ]);
            }

            if ($department->exists && ! $department->isDirty('sort_order')) {
                $department->sort_order = DepartmentHierarchyService::nextSortOrder($department->parent_id);
            }
        }

        $targetLevel = DepartmentHierarchyService::targetLevelForParent($department->parent_id);
        $companyIds = $department->pendingCompanyIds ?? ($department->is_global
            ? ($department->exists ? $department->companies()->pluck('companies.id')->all() : [])
            : array_filter([(int) $department->company_id]));

        if ($targetLevel === 2 && ($department->isDirty(['parent_id', 'company_id', 'is_global']) || ! $department->exists || $department->pendingCompanyIds !== null)) {
            if (! $department->is_global || $companyIds !== [] || $department->company_id !== null) {
                throw ValidationException::withMessages([
                    'company_id' => __('organization.departments.hierarchy.errors.general_level_forbids_companies'),
                ]);
            }
        }

        if ($targetLevel === 3 && $department->exists && $department->isDirty('parent_id') && $companyIds === []) {
            throw ValidationException::withMessages([
                'company_id' => __('organization.departments.hierarchy.errors.subdepartment_requires_companies'),
            ]);
        }

        if ($department->exists && ($department->isDirty(['company_id', 'is_global']) || $department->pendingCompanyIds !== null)) {
            DepartmentHierarchyService::assertDependentsCompatible(
                $department,
                $department->pendingCompanyIds ?? ($department->is_global
                    ? $department->companies()->pluck('companies.id')->all()
                    : array_filter([(int) $department->company_id])),
            );
        }

        if (($department->isDirty(['parent_id', 'company_id', 'is_global']) || ! $department->exists) && ($department->pendingCompanyIds !== null || ! $department->is_global || $department->exists)) {
            DepartmentHierarchyService::assertCompaniesWithinParent(
                $department->parent_id,
                (bool) $department->is_global,
                $department->company_id,
                $department->pendingCompanyIds ?? ($department->is_global ? $department->companies()->pluck('companies.id')->all() : []),
            );
        }
    }

    public function saved(Department $department): void
    {
        DepartmentHierarchyService::clearDisplayCache();
        app(CompanyAuthorizationService::class)->invalidateCache();
        if ($department->pendingCompanyIds !== null) {
            return;
        }
        if ($department->is_global) {
            $firstCompanyId = $department->companies()->value('companies.id');
            if ($firstCompanyId && $department->company_id !== $firstCompanyId) {
                $department->withoutEvents(function () use ($department, $firstCompanyId) {
                    $department->updateQuietly(['company_id' => $firstCompanyId]);
                });
            }
        } elseif ($department->company_id) {
            $department->companies()->syncWithoutDetaching([$department->company_id]);
            app(CompanyAuthorizationService::class)->invalidateCache();
        }

        if ($department->wasRecentlyCreated || $department->wasChanged(['parent_id', 'status', 'company_id', 'is_global'])) {
            DocumentRenewalRequestService::scheduleReevaluationAfterCommit();
        }
    }

    public function deleting(Department $department): bool
    {
        if ($department->isForceDeleting()) {
            return false;
        }

        return DepartmentHierarchyService::deletionBlockers($department) === [];
    }

    public function deleted(Department $department): void
    {
        DepartmentHierarchyService::clearDisplayCache();
        app(CompanyAuthorizationService::class)->invalidateCache();
        DocumentRenewalRequestService::scheduleReevaluationAfterCommit();
    }

    public function restored(Department $department): void
    {
        DepartmentHierarchyService::clearDisplayCache();
        app(CompanyAuthorizationService::class)->invalidateCache();
        DocumentRenewalRequestService::scheduleReevaluationAfterCommit();
    }
}
