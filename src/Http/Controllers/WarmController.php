<?php

declare(strict_types=1);

namespace Kura\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kura\KuraManager;

class WarmController
{
    /**
     * Rebuild cache for specified tables (or all registered tables), in this web process.
     *
     * POST /kura/warm
     * POST /kura/warm?tables=products,categories
     * POST /kura/warm?version=v2.0.0
     *
     * APCu belongs to the web server's processes, so the cache is built here, in the request,
     * and the final status is returned (200, or 500 when a table failed).
     */
    public function __invoke(Request $request, KuraManager $manager): JsonResponse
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

        return $this->rebuild($manager, $tables);
    }

    /**
     * Rebuild the tables one by one in the current request.
     *
     * @param  list<string>  $tables
     */
    private function rebuild(KuraManager $manager, array $tables): JsonResponse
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
