<?php

namespace App\Services\Panel;

use App\Enums\GeneralStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Owner;
use App\Models\TemporaryEmployee;
use App\Models\User;

class DashboardManagementStatsService
{
    public function __construct(
        protected DashboardAccessService $accessService,
    ) {}

    /**
     * Gather authorized management stats data.
     *
     * @param  ?list<string>  $onlyKeys
     * @return array<string, mixed>
     */
    public function getStats(?User $user, ?array $onlyKeys = null): array
    {
        $wants = static fn (string $key): bool => $onlyKeys === null || in_array($key, $onlyKeys, true);
        $data = [];

        if ($wants('companies') && ($companies = $this->resolveCompanies($user))) {
            $data['companies'] = $companies;
        }

        $data = array_merge($data, $this->resolvePermanentWorkforce($user, $wants('saudi'), $wants('foreign'), $wants('workforce')));

        if ($wants('temporary_employees') && ($temp = $this->resolveTemporaryEmployees($user))) {
            $data['temporary_employees'] = $temp;
        }

        if ($wants('branches') && ($branches = $this->resolveBranches($user))) {
            $data['branches'] = $branches;
        }

        if ($wants('owners') && ($owners = $this->resolveOwners($user))) {
            $data['owners'] = $owners;
        }

        return $data;
    }

    /**
     * @return ?array{count: int, all: bool}
     */
    protected function resolveCompanies(?User $user): ?array
    {
        $scope = $this->accessService->resolveSourceScope($user, 'view_any_company', false);
        if (! $scope['allowed']) {
            return null;
        }

        $query = Company::query();
        if (! $scope['all']) {
            $query->whereIn('id', $scope['company_ids']);
        }

        return [
            'count' => $query->count(),
            'all' => $scope['all'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolvePermanentWorkforce(?User $user, bool $wantSaudi, bool $wantForeign, bool $wantWorkforce): array
    {
        $saudi = ($wantSaudi || $wantWorkforce) ? $this->resolveNationalityEmployees($user, 'view_any_saudi_employee', true) : null;
        $foreign = ($wantForeign || $wantWorkforce) ? $this->resolveNationalityEmployees($user, 'view_any_foreign_employee', false) : null;

        $result = [];
        if ($wantSaudi && $saudi !== null) {
            $result['saudi'] = $saudi;
        }
        if ($wantForeign && $foreign !== null) {
            $result['foreign'] = $foreign;
        }

        if (! $wantWorkforce || $saudi === null || $foreign === null || ! $this->accessService->scopesMatch($saudi['scope'], $foreign['scope'])) {
            return $result;
        }

        $total = $saudi['count'] + $foreign['count'];
        $rate = $total > 0 ? round(($saudi['count'] / $total) * 100, 1) : 0;

        $result['workforce'] = [
            'total' => $total,
            'saudi' => $saudi['count'],
            'foreign' => $foreign['count'],
            'saudization_rate' => $rate,
        ];

        if (isset($result['saudi'])) {
            $result['saudi']['saudization_rate'] = $rate;
        }

        return $result;
    }

    /**
     * @return ?array{count: int, scope: array{allowed: bool, all: bool, company_ids: list<int>, branch_id: ?int}}
     */
    protected function resolveNationalityEmployees(?User $user, string $permission, bool $isSaudi): ?array
    {
        $scope = $this->accessService->resolveSourceScope($user, $permission, true);
        if (! $scope['allowed']) {
            return null;
        }

        $query = Employee::query()->nonTemporary();
        $isSaudi ? $query->saudi() : $query->foreign();

        return [
            'count' => $this->accessService->applyEmployeeScope($query, $scope)->count(),
            'scope' => $scope,
        ];
    }

    /**
     * @return ?array{count: int, branch_restricted: bool}
     */
    protected function resolveTemporaryEmployees(?User $user): ?array
    {
        $scope = $this->accessService->resolveTemporaryEmployeeScope($user);
        if (! $scope['allowed']) {
            return null;
        }

        $query = TemporaryEmployee::query()->where('status', GeneralStatus::ACTIVE->value);

        return [
            'count' => $this->accessService->applyEmployeeScope($query, $scope)->count(),
            'branch_restricted' => $scope['branch_id'] !== null,
        ];
    }

    /**
     * @return ?array{count: int, branch_restricted: bool}
     */
    protected function resolveBranches(?User $user): ?array
    {
        $scope = $this->accessService->resolveSourceScope($user, 'view_any_branch', true);
        if (! $scope['allowed']) {
            return null;
        }

        $query = Branch::query();
        if (! $scope['all']) {
            $query->whereIn('company_id', $scope['company_ids']);
            if ($scope['branch_id'] !== null) {
                $supervisedIds = $scope['supervised_company_ids'] ?? [];
                if ($supervisedIds !== []) {
                    $query->where(fn ($q) => $q->whereIn('company_id', $supervisedIds)->orWhere('id', $scope['branch_id']));
                } else {
                    $query->where('id', $scope['branch_id']);
                }
            }
        }

        return [
            'count' => $query->count(),
            'branch_restricted' => $scope['branch_id'] !== null,
        ];
    }

    /**
     * @return ?array{count: int}
     */
    protected function resolveOwners(?User $user): ?array
    {
        $scope = $this->accessService->resolveSourceScope($user, 'view_any_owner', false);
        if (! $scope['allowed']) {
            return null;
        }

        $query = Owner::query();
        if (! $scope['all']) {
            $query->whereIn('company_id', $scope['company_ids']);
        }

        return [
            'count' => $query->count(),
        ];
    }
}
