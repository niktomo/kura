<?php

declare(strict_types=1);

namespace Kura\Http\Warm;

/**
 * Asks the web server to rebuild the cache in its own processes.
 *
 * APCu memory belongs to the web server's PHP processes (php-fpm, Octane, FrankenPHP).
 * A CLI command or a queue worker has a separate APCu, so a cache it builds is never
 * seen by the web server. kura:rebuild and the queued RebuildCacheJob therefore hand
 * the rebuild to the web server through this interface instead of building it themselves.
 *
 * Kura binds HttpWarmClient, which calls the warm endpoint. Bind another implementation
 * to reach the web server another way (for example FastCGI straight to php-fpm).
 */
interface WarmClientInterface
{
    /**
     * @param  list<string>  $tables  the tables to rebuild; an empty list means every registered table
     * @param  string|null  $version  the reference data version; null means the current one
     * @return string the web server's message, e.g. "All tables warmed."
     *
     * @throws \RuntimeException when the web server does not confirm the rebuild
     */
    public function warm(array $tables, ?string $version): string;
}
