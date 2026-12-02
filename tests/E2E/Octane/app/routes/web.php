<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Kura\KuraManager;

// Octane loads this file once per worker, so this id tells the workers apart.
$worker = bin2hex(random_bytes(4));

// Whether the APCu this worker reads holds the stations cache of the current version.
Route::get('/probe', static fn (): JsonResponse => new JsonResponse([
    'worker' => $worker,
    'cached' => apcu_exists('kura:stations:v1.0.0:pks'),
]));

// A page that reads the stations table through Kura.
Route::get('/stations', static fn (KuraManager $kura): JsonResponse => new JsonResponse([
    'worker' => $worker,
    'count' => $kura->table('stations')->count(),
    'version' => $kura->repository('stations')->version(),
]));
