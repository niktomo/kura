<?php

declare(strict_types=1);

use Kura\Http\Controllers\WarmController;
use Kura\Http\Controllers\WarmStatusController;

return [
    /*
     * APCu key prefix.
     */
    'prefix' => 'kura',

    /*
     * TTL in seconds per cache type.
     *
     * ids is the rebuild trigger — its expiry causes the next query to rebuild.
     * index defaults to ids TTL (including jitter) when omitted, so they expire together.
     * meta and record are longer to survive across rebuilds.
     *
     * pks_jitter: random 0–N seconds added to both ids and index TTL to prevent thundering herd.
     */
    'ttl' => [
        'pks' => 3600,
        'record' => 4800,
        // 'index' — omit to match ids TTL including jitter (recommended)
        //           ids and indexes then expire together, preventing a window where
        //           index keys are missing while ids is still present
        'pks_jitter' => 600,  // applied to both ids and index TTL
    ],

    /*
     * Rebuild lock TTL in seconds.
     * Set to 1.5–2x the expected Loader execution time. If a rebuild outlives
     * it, another process may start a second rebuild in parallel; the first
     * process then leaves the second one's lock in place when it finishes.
     */
    'lock_ttl' => 60,

    /*
     * Rebuild strategy: what happens when a query finds no cache for a table.
     * The query itself is answered from the Loader either way.
     *
     * APCu belongs to the web server's processes. The cache must be built there: a queue
     * worker or an artisan command has its own APCu, which the web server never reads.
     *
     * 'sync'     — rebuild in the current request (no queue needed)
     * 'queue'    — queue a RebuildCacheJob, which asks the web server to rebuild through the
     *              warm endpoint (warm.enabled and warm.token below are required). One job per
     *              table while it waits; uniqueness needs a cache store that supports locks.
     * 'callback' — custom callable; must set 'callback' below
     *
     * callback signature: callable(\Kura\CacheRepository $repository): void
     * A queued job started from the callback runs in a worker too: have it ask the web server
     * (app(\Kura\Http\Warm\WarmClientInterface::class)->warm([$table], null)).
     *
     * Example:
     *   'strategy' => 'callback',
     *   'callback' => static function (\Kura\CacheRepository $repository): void {
     *       dispatch(new \App\Jobs\WarmKuraTableJob($repository->table()));
     *   },
     */
    'rebuild' => [
        'strategy' => 'sync',
        'callback' => null,  // required when strategy = 'callback'
        'queue' => [
            'connection' => null,
            'queue' => null,
            'retry' => 3,
        ],
    ],

    /*
     * Reference data version resolution.
     *
     * driver:    'database' — resolve from DB table
     * table:     DB table name for version records
     * columns:   column name mapping
     * cache_ttl: seconds to cache all version rows in APCu (0 = no cache)
     */
    'version' => [
        'driver' => 'database',       // 'database' or 'csv'
        'table' => 'reference_versions',
        'columns' => [
            'version' => 'version',
            'activated_at' => 'activated_at',
        ],
        'csv_path' => '',              // path to versions.csv (for 'csv' driver)
        'cache_ttl' => 300,            // seconds to cache in APCu (0 = no cache)
    ],

    /*
     * Cache warm endpoint: rebuilds the cache in the web server's processes.
     * kura:rebuild and the 'queue' rebuild strategy go through it.
     *
     * enabled:           register the POST /kura/warm route
     * token:             Bearer token for authentication (required)
     * url:               base URL kura:rebuild and queued jobs call (default: app.url). Each web
     *                    server has its own APCu: with several servers, use the server's own
     *                    address (e.g. http://127.0.0.1) and run kura:rebuild on every server
     * path:              URL path (default: kura/warm)
     * controller:        invokable controller for POST /kura/warm
     *                    publish with: php artisan vendor:publish --tag=kura-controllers
     * status_controller: invokable controller for GET /kura/warm/status/{batchId}
     */
    'warm' => [
        'enabled' => false,
        'token' => env('KURA_WARM_TOKEN', ''),
        'url' => env('KURA_WARM_URL'),
        'path' => 'kura/warm',
        'controller' => WarmController::class,
        'status_controller' => WarmStatusController::class,
    ],

    /*
     * CSV auto-discovery.
     *
     * When auto_discover is true, KuraServiceProvider scans base_path for subdirectories
     * and registers each as a CsvLoader table automatically.
     *
     * Directory layout:
     *   {base_path}/
     *     versions.csv          — shared version file (id, version, activated_at)
     *     {table}/
     *       data.csv            — required; directory is skipped if absent
     *       table.yaml          — column types, index definitions, primary key
     *
     * To override primary_key or TTL for a specific table, use the 'tables' section below.
     */
    'csv' => [
        'base_path' => '',
        'auto_discover' => false,
    ],

    /*
     * Per-table overrides.
     *
     * 'tables' => [
     *     'products' => [
     *         'ttl' => ['record' => 7200],
     *     ],
     * ],
     */
    'tables' => [],
];
