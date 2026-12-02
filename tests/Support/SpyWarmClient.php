<?php

declare(strict_types=1);

namespace Kura\Tests\Support;

use Kura\Http\Warm\WarmClientInterface;

/**
 * Records the warm requests instead of sending them to a web server.
 */
final class SpyWarmClient implements WarmClientInterface
{
    /** @var list<array{tables: list<string>, version: string|null}> */
    public array $requests = [];

    #[\Override]
    public function warm(array $tables, ?string $version): string
    {
        $this->requests[] = ['tables' => $tables, 'version' => $version];

        return 'All tables warmed.';
    }
}
