<?php

namespace App\Services\Performance;

use App\Enums\GeneralStatus;
use App\Models\Department;
use App\Models\Violation;
use App\Services\Violations\ViolationSummaryService;
use Illuminate\Support\Facades\Gate;

final class ViolationScoreScope
{
    private function __construct(
        public readonly array $companies,
        public readonly array $subtreeDepartmentIds,
        public readonly bool $available,
        public readonly bool $violationsIncluded,
        public readonly ?string $violationsExcludedReason,
        private readonly array $totals,
    ) {}

    public static function load(array $filters = [], bool $withDepartments = true): self
    {
        $ids = CompanyDepartmentPerformanceService::getAuthorizedCompanyIds();
        if (filled($filters['company_id'] ?? null)) {
            $ids = array_intersect($ids, (array) $filters['company_id']);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));

        $isSupervisor = CompanyDepartmentPerformanceService::isSupervisorViewer();
        $hasBranch = CompanyDepartmentPerformanceService::resolveBranchId($filters) !== null;

        if ($ids === []) {
            $available = false;
            $violationsIncluded = false;
            $reason = null;
        } elseif ($isSupervisor) {
            $available = true;
            $violationsIncluded = false;
            $reason = 'supervisor';
        } elseif ($hasBranch) {
            $available = true;
            $violationsIncluded = false;
            $reason = 'branch';
        } elseif (! Gate::allows('viewAny', Violation::class)) {
            $available = false;
            $violationsIncluded = false;
            $reason = 'permission';
        } else {
            $available = true;
            $violationsIncluded = true;
            $reason = null;
        }

        $dates = array_intersect_key($filters, array_flip(['date_from', 'date_to']));
        $totalsKey = 'violation-score-totals:'.json_encode([auth()->id(), $ids, $dates]);
        $totals = $violationsIncluded
            ? PerformanceDashboardReadContext::remember($totalsKey, fn () => self::aggregate($ids, $dates))
            : [];

        [$companies, $subtree] = ($withDepartments && $ids !== [])
            ? self::departmentTree($ids)
            : [[], []];

        return new self(
            $companies,
            $subtree,
            $available,
            $violationsIncluded,
            $reason,
            $totals,
        );
    }

    /**
     * Active department ID + active descendant IDs (up to 3 hierarchy levels).
     *
     * @return array<int>
     */
    public static function subtreeDepartmentIdsFor(int $departmentId): array
    {
        return PerformanceDashboardReadContext::remember('violation-subtree-for:'.$departmentId, function () use ($departmentId) {
            $departments = Department::query()
                ->where('status', GeneralStatus::ACTIVE->value)
                ->get(['id', 'parent_id'])
                ->keyBy('id');

            $childrenByParent = [];
            foreach ($departments as $dept) {
                if ($dept->parent_id !== null) {
                    $childrenByParent[(int) $dept->parent_id][] = (int) $dept->id;
                }
            }

            if (! $departments->has($departmentId)) {
                return [$departmentId];
            }

            $collected = [$departmentId => true];
            $frontier = [$departmentId];
            for ($level = 0; $level < 2 && $frontier !== []; $level++) {
                $next = [];
                foreach ($frontier as $parentId) {
                    foreach ($childrenByParent[$parentId] ?? [] as $childId) {
                        if (! isset($collected[$childId])) {
                            $collected[$childId] = true;
                            $next[] = $childId;
                        }
                    }
                }
                $frontier = $next;
            }

            return array_keys($collected);
        });
    }

    private static function aggregate(array $ids, array $dates): array
    {
        $totals = [];
        foreach (array_chunk($ids, 500) as $batch) {
            $rows = ViolationSummaryService::filtered($dates)
                ->whereIn('violations.company_id', $batch)
                ->where('violation_amount', '>', 0)
                ->selectRaw('company_id,
                    COUNT(*) AS eligible_count,
                    SUM(CASE WHEN paid_amount >= violation_amount THEN 0 ELSE 1 END) AS unpaid_count,
                    SUM(CASE
                        WHEN paid_amount >= violation_amount THEN 0
                        WHEN paid_amount > 0 THEN 1.0000000000 - (1.0000000000 * paid_amount / violation_amount)
                        ELSE 1.0000000000
                    END) AS unpaid_equivalent')
                ->groupBy('company_id')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $totals[(int) $row->company_id] = $row;
            }
        }

        return $totals;
    }

    /**
     * @return array{0: array<int, array<int>>, 1: array<int, array<int>>}
     */
    private static function departmentTree(array $ids): array
    {
        return PerformanceDashboardReadContext::remember('violation-department-tree:'.json_encode($ids), function () use ($ids) {
            $departments = Department::query()
                ->where('status', GeneralStatus::ACTIVE->value)
                ->with('companies:id')
                ->get(['id', 'parent_id', 'company_id', 'is_global'])
                ->keyBy('id');

            $allowed = array_flip($ids);
            $companyMap = [];
            $subtreeMap = [];

            foreach ($departments as $department) {
                $linked = array_intersect_key(array_flip($department->getAssignedCompanyIds()), $allowed);
                $node = $department;

                for ($level = 0; $node && $level < 3; $level++) {
                    $nid = (int) $node->id;
                    $companyMap[$nid] = ($companyMap[$nid] ?? []) + $linked;
                    $subtreeMap[$nid][(int) $department->id] = true;
                    $node = $node->parent_id !== null ? $departments->get($node->parent_id) : null;
                }
            }

            return [
                array_map('array_keys', $companyMap),
                array_map('array_keys', $subtreeMap),
            ];
        });
    }

    /**
     * @return array<int>
     */
    public function subtreeIds(int|string|null $departmentId): array
    {
        if (! is_numeric($departmentId)) {
            return [];
        }

        $did = (int) $departmentId;

        return $this->subtreeDepartmentIds[$did] ?? [$did];
    }

    /**
     * @return array<int>
     */
    public function coveredCompanyIds(?int $companyId = null, int|string|null $departmentId = null): array
    {
        if (is_numeric($departmentId)) {
            $ids = $this->companies[(int) $departmentId] ?? [];

            return $companyId !== null
                ? array_values(array_intersect($ids, [$companyId]))
                : $ids;
        }

        return $companyId !== null
            ? [$companyId]
            : array_keys($this->totals);
    }

    public function hasViolations(?int $companyId = null, int|string|null $departmentId = null): bool
    {
        if (! $this->violationsIncluded) {
            return false;
        }

        foreach ($this->coveredCompanyIds($companyId, $departmentId) as $cid) {
            if (($this->totals[$cid]->eligible_count ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: float, 1: int}
     */
    public function unpaidMetrics(?int $companyId = null, int|string|null $departmentId = null): array
    {
        $unpaidEquivalent = 0.0;
        $unpaidCount = 0;

        foreach ($this->coveredCompanyIds($companyId, $departmentId) as $cid) {
            $unpaidEquivalent += (float) ($this->totals[$cid]->unpaid_equivalent ?? 0.0);
            $unpaidCount += (int) ($this->totals[$cid]->unpaid_count ?? 0);
        }

        return [$unpaidEquivalent, $unpaidCount];
    }

    public function score(int $tasks, int $deficiencies, ?int $companyId = null, int|string|null $departmentId = null): object
    {
        if ($departmentId === 'unassigned') {
            return PerformanceScoreService::scoreFromCounts($tasks, $deficiencies, null, true, null, null);
        }

        if (is_numeric($departmentId)) {
            $ids = $this->companies[(int) $departmentId] ?? [];
            $covered = $companyId === null ? $ids !== [] : in_array($companyId, $ids, true);

            if (! $covered) {
                return PerformanceScoreService::scoreFromCounts(
                    $tasks,
                    $deficiencies,
                    null,
                    false,
                    null,
                    $this->violationsExcludedReason
                );
            }
        }

        if (! $this->available) {
            return PerformanceScoreService::scoreFromCounts(
                $tasks,
                $deficiencies,
                null,
                false,
                null,
                $this->violationsExcludedReason
            );
        }

        if ($this->violationsIncluded) {
            [$unpaidEquiv, $unpaidCount] = $this->unpaidMetrics($companyId, $departmentId);

            return PerformanceScoreService::scoreFromCounts(
                $tasks,
                $deficiencies,
                $unpaidEquiv,
                true,
                $unpaidCount,
                null
            );
        }

        return PerformanceScoreService::scoreFromCounts(
            $tasks,
            $deficiencies,
            null,
            true,
            null,
            $this->violationsExcludedReason
        );
    }
}
