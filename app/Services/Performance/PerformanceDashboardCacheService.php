<?php

namespace App\Services\Performance;

use App\Models\Attendance;

use App\Models\Company;
use App\Models\Debt;
use App\Models\Employee;
use App\Models\Leave;
use App\Models\Payroll\PayrollRecord;
use App\Models\ServiceTransaction;
use App\Models\TaskAssignment;
use App\Models\TreasuryTransaction;
use App\Models\Violation;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

class PerformanceDashboardCacheService
{
    public function context(array $filters): array
    {
        $user = auth()->user();
        abort_unless($user, 403);
        $user->refresh();
        $user->loadMissing(['roles.permissions', 'permissions']);
        $companies = CompanyDepartmentPerformanceService::getAuthorizedCompanyIds($user);
        $supervisor = CompanyDepartmentPerformanceService::isSupervisorViewer($user);
        $isSuperAdmin = $user->isSuperAdmin();
        $isOwner = $user->isOwner();
        abort_unless($user->status === 'active' && ($isSuperAdmin
            || ($isOwner && $companies !== []) || $supervisor), 403);

        [$start, $end] = CompanyDepartmentPerformanceService::resolveDateRange($filters);
        $abilities = [];
        foreach ([Attendance::class, Company::class, Debt::class, Employee::class, Leave::class,
            PayrollRecord::class, ServiceTransaction::class, TaskAssignment::class,
            TreasuryTransaction::class, Violation::class] as $model) {
            $abilities[$model] = Gate::allows('viewAny', $model);
        }

        return [
            'user' => $user->getKey(),
            'type' => $user->user_type->value,
            'super_admin' => $isSuperAdmin,
            'owner' => ! $isSuperAdmin && $isOwner,
            'employee' => $user->employee?->only(['id', 'company_id', 'branch_id', 'department_id', 'status', 'is_temporary', 'employment_type']),
            'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values()->all(),
            'abilities' => $abilities,
            'companies' => $this->ids($companies),
            'branch' => CompanyDepartmentPerformanceService::resolveBranchId($filters, $user),
            'all_branches' => $user->canAccessAllBranches(),
            'supervisor' => $supervisor,
            'team' => $supervisor ? $this->ids(CompanyDepartmentPerformanceService::supervisorTeamIds($user, $start, $end)) : null,
            'windows' => $supervisor ? EmployeePerformanceAccessService::teamWindows($user, Carbon::parse($start), Carbon::parse($end)) : [],
            'dates' => [$start, $end],
            'filters' => $this->normalizeFilters($filters),
            'day' => today()->toDateString(),
            'timezone' => config('app.timezone'),
            'locale' => app()->getLocale(),
            'rules' => PerformanceScoreService::RULES_VERSION,
            'refresh' => session()->get('performance_dashboard.'.$user->getKey().'.revision', 'initial'),
        ];
    }

    public function remember(string $dataset, array $context, array $scope, Closure $read): array
    {
        return PerformanceDashboardDiagnostics::measure('data', fn () => $this->readValue($dataset, $context, $scope, $read));
    }

    private function readValue(string $dataset, array $context, array $scope, Closure $read): array
    {
        if (! config('performance.cache_enabled', true)) {
            return $this->calculate($read, 'disabled');
        }

        $key = 'performance-dashboard:v1:'.$dataset.':'.hash('sha256', json_encode([$context, $scope], JSON_THROW_ON_ERROR));
        try {
            $store = Cache::store(config('performance.cache_store'));
            $cached = $store->get($key);
            if ($this->isFresh($cached)) {
                return $this->restore($cached);
            }
            $lock = $store->getStore() instanceof LockProvider
                ? $store->lock($key.':lock', (int) config('performance.cache_lock_seconds', 120)) : null;
        } catch (Throwable $exception) {
            $this->reportStoreFailure($exception);

            return $this->calculate($read);
        }

        if ($lock !== null) {
            try {
                $lock->block((int) config('performance.cache_lock_wait_seconds', 2));
            } catch (LockTimeoutException) {
                return $this->readAfterContention($store, $key, $read);
            } catch (Throwable $exception) {
                $this->reportStoreFailure($exception);

                return $this->calculate($read);
            }
        }

        try {
            return $this->fill($store, $key, $read);
        } finally {
            try {
                $lock?->release();
            } catch (Throwable $exception) {
                $this->reportStoreFailure($exception);
            }
        }
    }

    public function ttlSeconds(): int
    {
        return max(1, (int) config('performance.cache_ttl_seconds', 60));
    }

    public function refreshCooldownSeconds(): int
    {
        return max(1, (int) config('performance.cache_refresh_cooldown_seconds', 5));
    }

    public function refresh(): bool
    {
        $key = 'performance_dashboard.'.auth()->id();
        if (now()->timestamp - (int) session()->get($key.'.refreshed_at', 0) < $this->refreshCooldownSeconds()) {
            return false;
        }

        session()->put($key, ['revision' => (string) Str::uuid(), 'refreshed_at' => now()->timestamp]);

        return true;
    }

    private function fill($store, string $key, Closure $read): array
    {
        try {
            $cached = $store->get($key);
            if ($this->isFresh($cached)) {
                return $this->restore($cached);
            }
        } catch (Throwable $exception) {
            $this->reportStoreFailure($exception);

            return $this->calculate($read);
        }

        // Business exceptions must propagate without retrying the calculation.
        $result = $this->calculate($read);
        $expires = $result['calculated_at'] + $this->ttlSeconds();
        if ($expires > now()->timestamp) {
            $payload = ['value' => $this->encode($result['value']), 'calculated_at' => $result['calculated_at'], 'expires_at' => $expires];
            try {
                $store->put($key, $payload, Carbon::createFromTimestamp($expires));
            } catch (Throwable $exception) {
                $this->reportStoreFailure($exception);
            }
        }

        return $result;
    }

    private function readAfterContention($store, string $key, Closure $read): array
    {
        try {
            $cached = $store->get($key);
            if ($this->isFresh($cached)) {
                return $this->restore($cached);
            }
        } catch (Throwable $exception) {
            $this->reportStoreFailure($exception);
        }

        return $this->calculate($read);
    }

    private function calculate(Closure $read, string $result = 'miss'): array
    {
        $started = now()->timestamp;
        PerformanceDashboardDiagnostics::cacheResult($result);

        return ['value' => PerformanceDashboardDiagnostics::measure('build', fn () => PerformanceDashboardReadContext::run($read)), 'calculated_at' => $started];
    }

    private function isFresh(mixed $payload): bool
    {
        return is_array($payload) && isset($payload['expires_at'], $payload['calculated_at'])
            && array_key_exists('value', $payload) && $payload['expires_at'] > now()->timestamp;
    }

    private function restore(array $payload): array
    {
        PerformanceDashboardDiagnostics::cacheResult('hit');

        return ['value' => $this->decode($payload['value']), 'calculated_at' => $payload['calculated_at']];
    }

    private function encode(mixed $value): array
    {
        return match (true) {
            $value instanceof Collection => ['collection', $value->map(fn ($item) => $this->encode($item))->all()],
            $value instanceof stdClass => ['object', array_map(fn ($item) => $this->encode($item), (array) $value)],
            is_array($value) => ['array', array_map(fn ($item) => $this->encode($item), $value)],
            is_scalar($value), $value === null => ['scalar', $value],
            default => throw new \LogicException('Dashboard cache payload must contain only scalar values, arrays, collections and plain objects.'),
        };
    }

    private function decode(array $value): mixed
    {
        if ($value[0] === 'scalar') {
            return $value[1];
        }

        $items = array_map(fn ($item) => $this->decode($item), $value[1]);

        return match ($value[0]) {
            'collection' => collect($items),
            'object' => (object) $items,
            'array' => $items,
        };
    }

    private function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    private function normalizeFilters(array $filters): array
    {
        if (filled($filters['company_id'] ?? null)) {
            $filters['company_id'] = $this->ids((array) $filters['company_id']);
        }
        ksort($filters);

        return $filters;
    }

    private function reportStoreFailure(Throwable $exception): void
    {
        PerformanceDashboardDiagnostics::cacheResult('error');
        if (request()->attributes->get('performance_cache_failure_reported')) {
            return;
        }
        request()->attributes->set('performance_cache_failure_reported', true);
        try {
            Log::warning('Performance dashboard cache unavailable.', ['exception' => $exception::class]);
        } catch (Throwable) {
            // A broken log destination must not prevent the uncached read.
        }
    }
}
