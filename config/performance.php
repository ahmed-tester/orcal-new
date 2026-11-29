<?php

return [
    'diagnostics_enabled' => env('PERFORMANCE_DIAGNOSTICS_ENABLED', false),
    'cache_enabled' => env('PERFORMANCE_CACHE_ENABLED', false),
    'cache_store' => env('PERFORMANCE_CACHE_STORE'),
    'cache_ttl_seconds' => 60,
    'cache_refresh_cooldown_seconds' => 5,
    'cache_lock_seconds' => 120,
    'cache_lock_wait_seconds' => 2,
];
