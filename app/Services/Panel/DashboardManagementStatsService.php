<?php

namespace App\Services\Panel;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\User;

class DashboardManagementStatsService
{
    public function __construct(
        protected DashboardAccessService $accessService,
    ) {}

    /**
     * Gather authorized management stats data.
     *
     * @return array<string, mixed>
     */
    public function getStats(?User $user): array
    {
        $companiesScope = $this->accessService->resolveSourceScope($user, 'view_any_company', false);
        $saudiScope = $this->accessService->resolveSourceScope($user, 'view_any_saudi_employee', true);
        $foreignScope = $this->accessService->resolveSourceScope($user, 'view_any_foreign_employee', true);
        $branchesScope = $this->accessService->resolveSourceScope($user, 'view_any_branch', true);
        $ownersScope = $this->accessService->resolveSourceScope($user, 'view_any_owner', false);

        $data = [];

        if ($companiesScope['allowed']) {
            $query = Company::query();
            if (! $companiesScope['all']) {
                $query->whereIn('id', $companiesScope['company_ids']);
            }
            $data['companies'] = [
                'count' => $query->count(),
                'all' => $companiesScope['all'],
            ];
        }

        if ($saudiScope['allowed']) {
            $query = $this->accessService->applyEmployeeScope(
                Employee::query()->nonTemporary()->saudi(),
                $saudiScope
            );
            $data['saudi'] = [
                'count' => $query->count(),
                'scope' => $saudiScope,
            ];
        }

        if ($foreignScope['allowed']) {
            $query = $this->accessService->applyEmployeeScope(
                Employee::query()->nonTemporary()->foreign(),
                $foreignScope
            );
            $data['foreign'] = [
                'count' => $query->count(),
                'scope' => $foreignScope,
            ];
        }

        if (isset($data['saudi'], $data['foreign'])
            && $this->accessService->scopesMatch($data['saudi']['scope'], $data['foreign']['scope'])
        ) {
            $totalWorkforce = $data['saudi']['count'] + $data['foreign']['count'];
            $saudizationRate = $totalWorkforce > 0
                ? round(($data['saudi']['count'] / $totalWorkforce) * 100, 1)
                : 0;

            $data['workforce'] = [
                'total' => $totalWorkforce,
                'saudi' => $data['saudi']['count'],
                'foreign' => $data['foreign']['count'],
                'saudization_rate' => $saudizationRate,
            ];
        }

        if ($branchesScope['allowed']) {
            $query = Branch::query();
            if (! $branchesScope['all']) {
                $query->whereIn('company_id', $branchesScope['company_ids']);
                if ($branchesScope['branch_id'] !== null) {
                    $query->where('id', $branchesScope['branch_id']);
                }
            }
            $data['branches'] = [
                'count' => $query->count(),
                'branch_restricted' => $branchesScope['branch_id'] !== null,
            ];
        }

        if ($ownersScope['allowed']) {
            $query = Owner::query();
            if (! $ownersScope['all']) {
                $query->whereIn('company_id', $ownersScope['company_ids']);
            }
            $data['owners'] = [
                'count' => $query->count(),
            ];
        }

        return $data;
    }
}
