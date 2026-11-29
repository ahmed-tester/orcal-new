<?php

namespace App\Services\Performance;

use Closure;

class PerformanceDashboardReadContext
{
    private static ?array $values = null;

    public static function run(Closure $read, array $seed = []): mixed
    {
        if (self::$values !== null) {
            return $read();
        }

        self::$values = $seed;

        try {
            return $read();
        } finally {
            self::$values = null;
        }
    }

    public static function remember(string $key, Closure $read): mixed
    {
        if (self::$values === null) {
            return $read();
        }

        if (! array_key_exists($key, self::$values)) {
            self::$values[$key] = $read();
        }

        return self::$values[$key];
    }
}
