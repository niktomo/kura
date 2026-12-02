<?php

declare(strict_types=1);

namespace Kura\Tests\Unit\Jobs;

use Kura\Jobs\RebuildCacheJob;
use Kura\Tests\Support\SpyWarmClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RebuildCacheJobTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Constructor
    // -------------------------------------------------------------------------

    #[Test]
    public function constructor_sets_table_name(): void
    {
        // Arrange & Act
        $job = new RebuildCacheJob('products');

        // Assert
        $this->assertSame('products', $job->table, 'table should be set from constructor');
    }

    #[Test]
    public function default_tries_is_three(): void
    {
        // Arrange & Act
        $job = new RebuildCacheJob('products');

        // Assert
        $this->assertSame(3, $job->tries, 'Default tries should be 3');
    }

    // -------------------------------------------------------------------------
    // handle() asks the web server to rebuild, through the warm endpoint
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function versions(): iterable
    {
        yield 'version given' => ['v2.0.0'];
        yield 'current version' => [null];
    }

    #[Test]
    #[DataProvider('versions')]
    public function handle_asks_the_web_server_to_warm_only_its_table_with_its_version(?string $version): void
    {
        // Arrange
        $client = new SpyWarmClient;
        $job = new RebuildCacheJob('products', $version);

        // Act
        $job->handle($client);

        // Assert
        $this->assertSame(
            [['tables' => ['products'], 'version' => $version]],
            $client->requests,
            'One warm request for the job\'s table and version must be sent; the worker must not build the cache itself',
        );
    }

    // -------------------------------------------------------------------------
    // Version override
    // -------------------------------------------------------------------------

    #[Test]
    public function version_defaults_to_null(): void
    {
        // Arrange & Act
        $job = new RebuildCacheJob('products');

        // Assert
        $this->assertNull($job->version, 'version should default to null');
    }

    // -------------------------------------------------------------------------
    // Queue configuration
    // -------------------------------------------------------------------------

    #[Test]
    public function tries_can_be_overridden(): void
    {
        // Arrange
        $job = new RebuildCacheJob('products');

        // Act
        $job->tries = 5;

        // Assert
        $this->assertSame(5, $job->tries, 'tries should be overridable');
    }
}
