<?php

declare(strict_types=1);

use Kura\Http\Controllers\WarmController;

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
     * APCu belongs to each web server's processes. The cache must be built in the process that
     * will read it: a queue worker, an artisan command or another server has its own APCu.
     *
     * 'sync'           — rebuild in the current request, before the response
     * 'after_response' — rebuild in the same process after the response is sent, so the request
     *                    is not kept waiting. Once per table; skipped if the cache was built in
     *                    the meantime. Needs Laravel's InvokeDeferredCallbacks middleware (in the
     *                    default middleware since Laravel 11).
     * 'callback'       — custom callable; must set 'callback' below. Build the cache in this
     *                    process, e.g. with app(\Kura\KuraManager::class)->rebuild($table).
     *
     * callback signature: callable(\Kura\CacheRepository $repository): void
     */
    'rebuild' => [
        'strategy' => 'sync',
        'callback' => null,  // required when strategy = 'callback'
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
     * kura:rebuild goes through it.
     *
     * enabled:    register the POST /kura/warm route
     * token:      Bearer token for authentication (required)
     * url:        base URL kura:rebuild calls (default: http://127.0.0.1). It must reach the web
     *             server on the machine kura:rebuild runs on: each server has its own APCu, and a
     *             URL through a load balancer may warm another server. Add the port if the
     *             server listens on another one (e.g. http://127.0.0.1:8000 for Octane)
     * path:       URL path (default: kura/warm)
     * controller: invokable controller for POST /kura/warm
     *             publish with: php artisan vendor:publish --tag=kura-controllers
     */
    'warm' => [
        'enabled' => false,
        'token' => env('KURA_WARM_TOKEN', ''),
        'url' => env('KURA_WARM_URL'),
        'path' => 'kura/warm',
        'controller' => WarmController::class,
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
