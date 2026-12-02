<?php

declare(strict_types=1);

use Kura\Http\Controllers\WarmController;

// Kura configuration of the end-to-end application: the stations table from CSV, the warm
// endpoint enabled, and the rebuild strategy chosen per run through KURA_REBUILD_STRATEGY.
return [
    'rebuild' => [
        'strategy' => env('KURA_REBUILD_STRATEGY', 'sync'),
        'callback' => null,
    ],

    'version' => [
        'driver' => 'csv',
        'csv_path' => base_path('kura/versions.csv'),
        'cache_ttl' => 0,
    ],

    'warm' => [
        'enabled' => true,
        'token' => env('KURA_WARM_TOKEN', ''),
        'url' => env('KURA_WARM_URL'),
        'path' => 'kura/warm',
        'controller' => WarmController::class,
    ],

    'csv' => [
        'base_path' => base_path('kura/tables'),
        'auto_discover' => true,
    ],
];
