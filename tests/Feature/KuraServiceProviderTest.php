<?php

declare(strict_types=1);

namespace Kura\Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Kura\CacheProcessor;
use Kura\CacheRepository;
use Kura\Contracts\VersionResolverInterface;
use Kura\Facades\Kura;
use Kura\KuraManager;
use Kura\KuraServiceProvider;
use Kura\ReferenceQueryBuilder;
use Kura\Store\ArrayStore;
use Kura\Store\StoreInterface;
use Kura\Tests\Support\InMemoryLoader;
use Kura\Tests\Support\ResolvesApplication;
use Orchestra\Testbench\TestCase;

/**
 * Feature: KuraServiceProvider registers bindings, config, and commands
 *
 * Given a Laravel application with KuraServiceProvider loaded,
 * When resolving services from the container,
 * Then the correct singletons, config, facade, and commands should be available.
 */
class KuraServiceProviderTest extends TestCase
{
    use ResolvesApplication;

    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [KuraServiceProvider::class];
    }

    #[\Override]
    protected function defineEnvironment($app): void
    {
        $app->singleton(StoreInterface::class, fn () => new ArrayStore);

        $app['config']->set('kura.version.driver', 'csv');
        $app['config']->set('kura.version.csv_path', '');
        $app['config']->set('kura.version.cache_ttl', 0);
    }

    public function test_store_interface_is_bound_as_singleton(): void
    {
        // Given: the service provider is loaded
        // When: resolving StoreInterface twice
        $first = $this->application()->make(StoreInterface::class);
        $second = $this->application()->make(StoreInterface::class);

        // Then: both references should be the same instance
        $this->assertSame($first, $second, 'StoreInterface should be a singleton');
    }

    public function test_kura_manager_is_bound_as_singleton(): void
    {
        // When: resolving KuraManager twice
        $first = $this->application()->make(KuraManager::class);
        $second = $this->application()->make(KuraManager::class);

        // Then: same instance
        $this->assertSame($first, $second, 'KuraManager should be a singleton');
    }

    public function test_facade_resolves_to_kura_manager(): void
    {
        // When: calling a method via Facade
        $tables = Kura::registeredTables();

        // Then: returns empty array (no tables registered)
        $this->assertSame([], $tables, 'Facade should resolve to KuraManager');
    }

    public function test_config_is_merged(): void
    {
        // When: reading kura config
        $prefix = $this->application()['config']->get('kura.prefix');

        // Then: default prefix
        $this->assertSame('kura', $prefix, 'Config should be merged with default prefix');
    }

    public function test_config_can_be_published_to_the_application(): void
    {
        // Given
        $target = config_path('kura.php');
        File::delete($target);

        try {
            // When
            $command = $this->artisan('vendor:publish', ['--tag' => 'kura-config']);
            $this->assertInstanceOf(PendingCommand::class, $command, 'artisan() が PendingCommand を返すこと');
            $command->assertSuccessful()->run();

            // Then
            $this->assertFileEquals(__DIR__.'/../../config/kura.php', $target, 'kura-config タグでパッケージの設定ファイルが config/kura.php に公開されること');
        } finally {
            File::delete($target);
        }
    }

    public function test_rebuild_command_is_registered(): void
    {
        // When: running kura:rebuild with no tables
        $result = $this->artisan('kura:rebuild');
        $this->assertInstanceOf(PendingCommand::class, $result, 'artisan() が PendingCommand を返すこと');

        // Then: command should exist and succeed
        $result->assertSuccessful();
    }

    // -------------------------------------------------------------------------
    // CSV auto-discovery
    // -------------------------------------------------------------------------

    public function test_auto_discover_registers_table_directories(): void
    {
        // Given: a base_path with two table subdirectories each containing data.csv
        $tmpDir = sys_get_temp_dir().'/kura_autodiscover_'.uniqid();
        mkdir($tmpDir.'/products', recursive: true);
        mkdir($tmpDir.'/countries', recursive: true);
        touch($tmpDir.'/products/data.csv');
        touch($tmpDir.'/countries/data.csv');
        touch($tmpDir.'/versions.csv');

        $this->application()->make('config')->set('kura.csv.auto_discover', true);
        $this->application()->make('config')->set('kura.csv.base_path', $tmpDir);
        $this->application()->make('config')->set('kura.version.cache_ttl', 0);

        // When: booting the service provider with the new config
        (new KuraServiceProvider($this->application()))->boot();

        // Then: both tables are registered
        $manager = $this->application()->make(KuraManager::class);
        $tables = $manager->registeredTables();
        sort($tables);

        $this->assertSame(
            ['countries', 'products'],
            $tables,
            'Auto-discovery should register all subdirectories containing data.csv',
        );

        $this->removeDirectory($tmpDir);
    }

    public function test_auto_discover_skips_directories_without_data_csv(): void
    {
        // Given: base_path with one valid table and one empty directory
        $tmpDir = sys_get_temp_dir().'/kura_autodiscover_'.uniqid();
        mkdir($tmpDir.'/products', recursive: true);
        mkdir($tmpDir.'/not_a_table', recursive: true); // no data.csv
        touch($tmpDir.'/products/data.csv');
        touch($tmpDir.'/versions.csv');

        $this->application()->make('config')->set('kura.csv.auto_discover', true);
        $this->application()->make('config')->set('kura.csv.base_path', $tmpDir);
        $this->application()->make('config')->set('kura.version.cache_ttl', 0);

        (new KuraServiceProvider($this->application()))->boot();

        $manager = $this->application()->make(KuraManager::class);

        $this->assertSame(
            ['products'],
            $manager->registeredTables(),
            'Directories without data.csv should not be registered',
        );

        $this->removeDirectory($tmpDir);
    }

    public function test_auto_discover_respects_primary_key_override(): void
    {
        // Given: a table with a non-default primary key override in config
        $tmpDir = sys_get_temp_dir().'/kura_autodiscover_'.uniqid();
        mkdir($tmpDir.'/products', recursive: true);
        touch($tmpDir.'/products/data.csv');
        touch($tmpDir.'/versions.csv');

        $this->application()->make('config')->set('kura.csv.auto_discover', true);
        $this->application()->make('config')->set('kura.csv.base_path', $tmpDir);
        $this->application()->make('config')->set('kura.version.cache_ttl', 0);
        $this->application()->make('config')->set('kura.tables.products.primary_key', 'product_code');

        (new KuraServiceProvider($this->application()))->boot();

        $manager = $this->application()->make(KuraManager::class);

        $this->assertSame(
            'product_code',
            $manager->repository('products')->primaryKey(),
            'primary_key override in config.tables should be respected',
        );

        $this->removeDirectory($tmpDir);
    }

    public function test_auto_discover_does_nothing_when_disabled(): void
    {
        // Given: auto_discover is false (default)
        $this->application()->make('config')->set('kura.csv.auto_discover', false);

        (new KuraServiceProvider($this->application()))->boot();

        $manager = $this->application()->make(KuraManager::class);

        $this->assertSame(
            [],
            $manager->registeredTables(),
            'No tables should be registered when auto_discover is false',
        );
    }

    private function removeDirectory(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $item) {
            is_dir($item) ? $this->removeDirectory($item) : unlink($item);
        }
        rmdir($dir);
    }

    // -------------------------------------------------------------------------
    // Rebuild strategy: callback
    // -------------------------------------------------------------------------

    public function test_callback_strategy_invokes_callable_on_self_healing(): void
    {
        // Arrange: callback is invoked by CacheProcessor::dispatchRebuild() when cache is empty
        $called = false;
        $store = new ArrayStore;
        $loader = new InMemoryLoader([['id' => 1, 'name' => 'A']]);

        $repository = new CacheRepository(
            table: 'items',
            primaryKey: 'id',
            store: $store,
            loader: $loader,
        );

        $dispatcher = static function () use (&$called): void {
            $called = true;
        };

        $processor = new CacheProcessor(
            repository: $repository,
            store: $store,
            rebuildDispatcher: \Closure::fromCallable($dispatcher),
        );

        $builder = new ReferenceQueryBuilder(
            table: 'items',
            repository: $repository,
            processor: $processor,
        );

        // Act: query without prior rebuild — triggers self-healing → dispatchRebuild()
        $builder->get();

        // Assert
        $this->assertTrue($called, 'callback strategy should invoke the dispatcher on self-healing');
    }

    public function test_callback_strategy_throws_when_callback_not_set(): void
    {
        // Arrange
        $this->application()['config']->set('kura.rebuild.strategy', 'callback');
        $this->application()['config']->set('kura.rebuild.callback', null);

        $this->application()->forgetInstance(KuraManager::class);
        (new KuraServiceProvider($this->application()))->register();

        // Act & Assert — exception thrown when KuraManager is resolved
        $this->expectException(\InvalidArgumentException::class);
        $this->application()->make(KuraManager::class);
    }

    public function test_version_resolver_reads_the_configured_csv_and_pins_the_version_for_the_request(): void
    {
        // Given: versions.csv では v1.0.0 が有効
        $csv = tempnam(sys_get_temp_dir(), 'kura-versions-') ?: $this->fail('一時ファイルを作れること');
        File::put($csv, "id,version,activated_at\n1,v1.0.0,2020-01-01 00:00:00\n");
        $this->application()['config']->set('kura.version.csv_path', $csv);

        try {
            $resolver = $this->application()->make(VersionResolverInterface::class);
            $first = $resolver->resolve();

            // When: 同じリクエストの途中で v2.0.0 が有効になる
            File::put($csv, "id,version,activated_at\n1,v1.0.0,2020-01-01 00:00:00\n2,v2.0.0,2020-06-01 00:00:00\n");
            $second = $resolver->resolve();
        } finally {
            File::delete($csv);
        }

        // Then
        $this->assertSame('v1.0.0', $first, '設定した CSV で有効なバージョンが返ること');
        $this->assertSame('v1.0.0', $second, '同じリクエストの間はバージョンが固定されること');
    }
}
