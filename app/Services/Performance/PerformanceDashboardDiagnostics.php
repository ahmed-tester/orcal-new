<?php

namespace App\Services\Performance;

use Closure;

class PerformanceDashboardDiagnostics
{
    public const REQUEST_ATTRIBUTE = 'orcal.performance_dashboard_diagnostics';

    private bool $dashboard = false;

    private array $durations = [];

    private array $cacheResults = ['hit' => 0, 'miss' => 0, 'disabled' => 0, 'error' => 0];

    private int $queryCount = 0;

    private float $queryMilliseconds = 0;

    public static function current(): ?self
    {
        $value = request()->attributes->get(self::REQUEST_ATTRIBUTE);

        return $value instanceof self ? $value : null;
    }

    public static function markDashboard(): void
    {
        if ($timing = self::current()) {
            $timing->dashboard = true;
        }
    }

    public static function measure(string $metric, Closure $read): mixed
    {
        $timing = self::current();
        if ($timing === null) {
            return $read();
        }

        $started = hrtime(true);
        try {
            return $read();
        } finally {
            $timing->durations[$metric] = ($timing->durations[$metric] ?? 0) + (hrtime(true) - $started) / 1e6;
        }
    }

    public static function cacheResult(string $result): void
    {
        $timing = self::current();
        if ($timing !== null && array_key_exists($result, $timing->cacheResults)) {
            $timing->cacheResults[$result]++;
        }
    }

    public function recordQuery(float $milliseconds): void
    {
        $this->queryCount++;
        $this->queryMilliseconds += max(0, $milliseconds);
    }

    public function isDashboard(): bool
    {
        return $this->dashboard;
    }

    public function header(float $pipelineMilliseconds, ?float $phpMilliseconds = null): string
    {
        $build = $this->durations['build'] ?? 0;
        $data = $this->durations['data'] ?? 0;
        $metrics = [
            $this->duration('pd-app', $pipelineMilliseconds, 'Pipeline after bootstrap'),
            $this->duration('pd-sql', $this->queryMilliseconds, 'Observed SQL'),
            'pd-queries;desc="'.$this->queryCount.'"',
            $this->duration('pd-context', $this->durations['context'] ?? 0, 'Access context'),
            $this->duration('pd-data', $data, 'Cache reads including builds'),
            $this->duration('pd-build', $build, 'Uncached calculations'),
            $this->duration('pd-cache', max(0, $data - $build), 'Cache path excluding builds'),
            'pd-hits;desc="'.$this->cacheResults['hit'].'"',
            'pd-misses;desc="'.$this->cacheResults['miss'].'"',
            'pd-disabled;desc="'.$this->cacheResults['disabled'].'"',
            'pd-cache-errors;desc="'.$this->cacheResults['error'].'"',
        ];
        if ($phpMilliseconds !== null) {
            $metrics[] = $this->duration('pd-php', $phpMilliseconds, 'Since LARAVEL_START');
        }

        return implode(', ', $metrics);
    }

    private function duration(string $name, float $milliseconds, string $description): string
    {
        return $name.';dur='.number_format(max(0, $milliseconds), 3, '.', '').';desc="'.$description.'"';
    }
}
