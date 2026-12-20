<?php

namespace App\Services\Performance;

use Illuminate\Support\Collection;

class DepartmentCompositeIndicatorService
{
    /**
     * Attach a single composite indicator (0-100, higher is better) to each department row.
     *
     * The indicator is the plain average of the available parts: violations collection,
     * installments collection, task completion and on-time completion. Parts the viewer
     * cannot see or that have no denominator are skipped.
     *
     * @param  Collection<int, object>  $departments
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public static function apply(Collection $departments, array $filters): Collection
    {
        if ($departments->isEmpty()) {
            return $departments;
        }

        $authorized = CompanyDepartmentPerformanceService::getAuthorizedCompanyIds();
        $violations = CompanyViolationsPerformanceService::collectionTotalsByCompany($filters);
        $installments = CompanySummaryOverviewService::installmentTotalsByCompany($filters, $authorized);

        return $departments->each(function (object $department) use ($violations, $installments): void {
            $companyIds = collect($department->companies ?? [])->pluck('company_id')->map(fn ($id) => (int) $id)->all();

            $parts = [
                'violations' => $violations === null ? null : self::ratio(
                    self::sum($violations, $companyIds, 'collected'),
                    self::sum($violations, $companyIds, 'amount'),
                ),
                'installments' => $installments === null ? null : self::ratio(
                    self::sum($installments, $companyIds, 'collected'),
                    self::sum($installments, $companyIds, 'net'),
                ),
                'tasks' => $department->task_completion_rate ?? null,
                'on_time' => $department->on_time_rate ?? null,
            ];

            $available = array_filter($parts, fn ($rate) => $rate !== null);

            $department->composite_parts = $parts;
            $department->composite_rate = $available === [] ? null : round(array_sum($available) / count($available), 1);
        });
    }

    /**
     * @param  array<int, array<string, float>>  $totals
     * @param  array<int>  $companyIds
     */
    private static function sum(array $totals, array $companyIds, string $key): float
    {
        $sum = 0.0;
        foreach ($companyIds as $companyId) {
            $sum += (float) ($totals[$companyId][$key] ?? 0);
        }

        return $sum;
    }

    private static function ratio(float $part, float $whole): ?float
    {
        return $whole > 0 ? min(100.0, round(100 * $part / $whole, 1)) : null;
    }
}
