<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kura;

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
     *
     * Customize this controller freely — authentication, logging,
     * additional validation, Slack notifications, etc.
     *
     * Register your customized controller in config/kura.php:
     *   'warm' => ['controller' => \App\Http\Controllers\Kura\WarmController::class]
     */
    public function __invoke(Request $request, KuraManager $manager, KuraConfig $config): JsonResponse
    {
        $version = $request->query('version');
        $tablesParam = $request->query('tables');

        if (is_array($version) || is_array($tablesParam)) {
            return new JsonResponse(['message' => 'The version and tables query parameters must be strings.'], 422);
        }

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

        return match ($config->string('kura.rebuild.strategy', 'sync')) {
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
