<?php

declare(strict_types=1);

namespace Kura\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Kura\Jobs\RebuildCacheJob;
use Kura\KuraConfig;
use Kura\KuraManager;

class WarmController
{
    /**
     * Rebuild cache for specified tables (or all registered tables).
     *
     * POST /kura/warm
     * POST /kura/warm?tables=products,categories
     * POST /kura/warm?version=v2.0.0
     * POST /kura/warm?strategy=sync
     *
     * The strategy query parameter (sync or queue) overrides kura.rebuild.strategy.
     *
     * sync (also for rebuild.strategy = 'callback'): rebuilds sequentially in this request,
     * so the cache is built in this web process, and returns the final status (200).
     *
     * queue: dispatches one RebuildCacheJob per table as a Bus batch and returns immediately
     * (202) with batch_id for status tracking. Each job calls this endpoint again with
     * strategy=sync, so the tables are rebuilt in the web server's processes, in parallel.
     */
    public function __invoke(Request $request, KuraManager $manager, KuraConfig $config): JsonResponse
    {
        $version = $request->query('version');
        $tablesParam = $request->query('tables');

        if (is_array($version) || is_array($tablesParam)) {
            return new JsonResponse(['message' => 'The version and tables query parameters must be strings.'], 422);
        }

        $requestedStrategy = $request->query('strategy');
        if ($requestedStrategy !== null && ! in_array($requestedStrategy, ['sync', 'queue'], true)) {
            return new JsonResponse(['message' => 'The strategy query parameter must be sync or queue.'], 422);
        }
        $strategy = $requestedStrategy ?? $config->string('kura.rebuild.strategy', 'sync');

        $version = ($version !== null && $version !== '') ? $version : null;

        if ($version !== null) {
            $manager->setVersionOverride($version);
        }

        $tables = ($tablesParam !== null && $tablesParam !== '')
            ? explode(',', $tablesParam)
            : $manager->registeredTables();

        if ($tables === []) {
            return new JsonResponse(['message' => 'No tables registered.', 'tables' => []], 200);
        }

        return match ($strategy) {
            'queue' => $this->dispatchBatch($manager, $config, $tables, $version),
            default => $this->rebuildSync($manager, $tables),
        };
    }

    /**
     * Dispatch one RebuildCacheJob per table as a Bus batch.
     * Returns immediately — workers process tables in parallel.
     *
     * @param  list<string>  $tables
     */
    private function dispatchBatch(KuraManager $manager, KuraConfig $config, array $tables, ?string $version): JsonResponse
    {
        if (! Schema::hasTable('job_batches')) {
            return new JsonResponse([
                'message' => 'job_batches table is missing. Run: php artisan queue:batches-table && php artisan migrate',
            ], 500);
        }

        $connection = $config->nullableString('kura.rebuild.queue.connection');
        $queue = $config->nullableString('kura.rebuild.queue.queue');

        $jobs = array_map(
            fn (string $table) => (new RebuildCacheJob($table, $version))
                ->onConnection($connection)
                ->onQueue($queue),
            $tables,
        );

        $batch = Bus::batch($jobs)->dispatch();

        $tableVersions = [];
        foreach ($tables as $table) {
            $tableVersions[$table] = ['status' => 'dispatched', 'version' => $manager->repository($table)->version()];
        }

        return new JsonResponse([
            'message' => 'Rebuild dispatched.',
            'batch_id' => $batch->id,
            'tables' => $tableVersions,
        ], 202);
    }

    /**
     * Rebuild all tables synchronously in the current request.
     *
     * @param  list<string>  $tables
     */
    private function rebuildSync(KuraManager $manager, array $tables): JsonResponse
    {
        $results = [];

        foreach ($tables as $table) {
            try {
                $repo = $manager->repository($table);
                $manager->rebuild($table);
                $results[$table] = ['status' => 'ok', 'version' => $repo->version()];
            } catch (\Throwable $e) {
                $results[$table] = ['status' => 'error', 'message' => $e->getMessage()];
            }
        }

        $hasError = in_array('error', array_column($results, 'status'), true);

        return new JsonResponse([
            'message' => $hasError ? 'Some tables failed.' : 'All tables warmed.',
            'tables' => $results,
        ], $hasError ? 500 : 200);
    }
}
