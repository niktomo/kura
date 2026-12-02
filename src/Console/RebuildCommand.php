<?php

declare(strict_types=1);

namespace Kura\Console;

use Illuminate\Console\Command;
use Kura\Http\Warm\WarmClientInterface;

/**
 * Asks the web server to rebuild the cache (WarmClientInterface; by default the warm endpoint).
 *
 * The command does not build the cache in its own process: a CLI process has its own APCu,
 * which the web server never reads. Run it on each web server, e.g. from the deploy script.
 */
class RebuildCommand extends Command
{
    protected $signature = 'kura:rebuild
        {table?* : Table names to rebuild (omit for all)}
        {--reference-version= : Reference data version to use for rebuild (resolves from Loader if omitted)}';

    protected $description = 'Ask the web server to rebuild the Kura APCu cache through the warm endpoint';

    public function handle(): int
    {
        $version = $this->option('reference-version');
        $tables = array_values(array_filter((array) $this->argument('table'), is_string(...)));

        try {
            $client = $this->laravel->make(WarmClientInterface::class);
            $this->info($client->warm($tables, is_string($version) ? $version : null));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
