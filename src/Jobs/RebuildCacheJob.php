<?php

declare(strict_types=1);

namespace Kura\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kura\Http\Warm\WarmClientInterface;

/**
 * Asks the web server to rebuild one table.
 *
 * The queue worker has its own APCu, which the web server never reads, so the job does not
 * build the cache itself: it hands the rebuild to the web server (WarmClientInterface).
 *
 * Unique per table and version: while one job for a table is waiting or running, dispatching
 * another one is skipped. Uniqueness uses the application's cache store, which must support
 * locks. Jobs in a Bus batch (the warm endpoint with strategy=queue) are not deduplicated.
 */
class RebuildCacheJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** Seconds the uniqueness lock is kept if the job is never processed. */
    public int $uniqueFor = 60;

    public function __construct(
        public readonly string $table,
        public readonly ?string $version = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->table.'@'.($this->version ?? 'current');
    }

    public function handle(WarmClientInterface $client): void
    {
        $client->warm([$this->table], $this->version);
    }
}
