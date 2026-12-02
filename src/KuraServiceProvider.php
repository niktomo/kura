<?php

declare(strict_types=1);

namespace Kura;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Kura\Console\RebuildCommand;
use Kura\Console\TokenCommand;
use Kura\Contracts\PaginatorFactoryInterface;
use Kura\Contracts\VersionResolverInterface;
use Kura\Http\Controllers\WarmController;
use Kura\Http\Middleware\KuraAuthMiddleware;
use Kura\Http\Warm\HttpWarmClient;
use Kura\Http\Warm\WarmClientInterface;
use Kura\Loader\CsvLoader;
use Kura\Loader\CsvVersionResolver;
use Kura\Pagination\LaravelPaginatorFactory;
use Kura\Store\ApcuStore;
use Kura\Store\StoreInterface;
use Kura\Version\CachedVersionResolver;
use Kura\Version\DatabaseVersionResolver;
use Kura\Version\SystemClock;
use Laravel\Octane\Events\RequestReceived;

use function Illuminate\Support\defer;

class KuraServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/kura.php', 'kura');

        $this->app->singletonIf(PaginatorFactoryInterface::class, LaravelPaginatorFactory::class);
        $this->app->bindIf(WarmClientInterface::class, static fn (Application $app): WarmClientInterface => HttpWarmClient::fromConfig(
            $app->make(HttpFactory::class),
            $app->make(KuraConfig::class),
        ));

        $this->app->singleton(StoreInterface::class, static fn (Application $app): StoreInterface => new ApcuStore(
            $app->make(KuraConfig::class)->string('kura.prefix', 'kura'),
        ));

        $this->app->singleton(VersionResolverInterface::class, static function (Application $app): VersionResolverInterface {
            $config = $app->make(KuraConfig::class);
            $driver = $config->string('kura.version.driver', 'database');
            $cacheTtl = $config->integer('kura.version.cache_ttl', 300);

            $inner = match ($driver) {
                'database' => new DatabaseVersionResolver(
                    connection: $app->make(ConnectionResolverInterface::class)->connection(),
                    table: $config->string('kura.version.table', 'reference_versions'),
                    versionColumn: $config->string('kura.version.columns.version', 'version'),
                    startAtColumn: $config->string('kura.version.columns.activated_at', 'activated_at'),
                ),
                'csv' => new CsvVersionResolver(
                    versionsFilePath: $config->string('kura.version.csv_path', ''),
                ),
                default => throw new \InvalidArgumentException("Unknown version driver: {$driver}"),
            };

            return new CachedVersionResolver(
                inner: $inner,
                clock: new SystemClock,
                ttl: $cacheTtl,
                useApcu: $cacheTtl > 0,
            );
        });

        $this->app->singleton(KuraManager::class, function (Application $app): KuraManager {
            $config = $app->make(KuraConfig::class);

            return new KuraManager(
                store: $app->make(StoreInterface::class),
                defaultTtl: $config->ttl('kura.ttl'),
                lockTtl: $config->integer('kura.lock_ttl', 60),
                rebuildDispatcher: $this->buildRebuildDispatcher($config),
                tableConfigs: $config->tableTtls(),
                paginators: $app->make(PaginatorFactoryInterface::class),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/kura.php' => config_path('kura.php'),
            ], 'kura-config');

            $this->publishes([
                __DIR__.'/../stubs/WarmController.php' => app_path('Http/Controllers/Kura/WarmController.php'),
            ], 'kura-controllers');

            $this->commands([RebuildCommand::class, TokenCommand::class]);
        }

        $this->registerWarmRoute();
        $this->autoDiscoverCsvTables();
        $this->registerOctaneListeners();
    }

    /**
     * Scan base_path for table subdirectories and register each as a CsvLoader.
     *
     * Only directories that contain data.csv are registered.
     * Column types, index definitions, and primary key are read from table.yaml.
     * The primary key from table.yaml can be overridden via config('kura.tables.{table}.primary_key').
     */
    private function autoDiscoverCsvTables(): void
    {
        $config = $this->app->make(KuraConfig::class);

        if (! $config->boolean('kura.csv.auto_discover', false)) {
            return;
        }

        $basePath = $config->string('kura.csv.base_path', '');

        if ($basePath === '' || ! is_dir($basePath)) {
            return;
        }

        $resolver = $this->app->make(VersionResolverInterface::class);

        $manager = $this->app->make(KuraManager::class);
        $primaryKeys = $config->primaryKeyOverrides();

        $entries = scandir($basePath);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $tableDir = $basePath.'/'.$entry;

            if (! is_dir($tableDir) || ! file_exists($tableDir.'/data.csv')) {
                continue;
            }

            // Use config override if present; otherwise let the Loader derive it from table.yaml
            $primaryKey = $primaryKeys[$entry] ?? null;

            $manager->register(
                $entry,
                static fn (): CsvLoader => new CsvLoader(
                    tableDirectory: $tableDir,
                    resolver: $resolver,
                ),
                $primaryKey,
            );
        }
    }

    /**
     * Register Octane request lifecycle listeners to reset per-request state.
     *
     * In a persistent process (Octane, RoadRunner), singletons survive across
     * requests. We reset the PHP-var version cache and KuraManager state at the
     * start of each request so that versionOverride and cached repositories do
     * not bleed from one request into the next.
     */
    private function registerOctaneListeners(): void
    {
        if (! class_exists(RequestReceived::class)) {
            return;
        }

        $this->app->make(Dispatcher::class)->listen(
            RequestReceived::class,
            function (): void {
                $resolver = $this->app->make(VersionResolverInterface::class);
                if ($resolver instanceof CachedVersionResolver) {
                    $resolver->resetRequestCache();
                }
                $this->app->make(KuraManager::class)->resetForRequest();
            },
        );
    }

    private function registerWarmRoute(): void
    {
        $config = $this->app->make(KuraConfig::class);

        if (! $config->boolean('kura.warm.enabled', false)) {
            return;
        }

        $path = $config->string('kura.warm.path', 'kura/warm');
        $warmController = $config->string('kura.warm.controller', WarmController::class);

        Route::post($path, $warmController)
            ->middleware(KuraAuthMiddleware::class)
            ->name('kura.warm');
    }

    /**
     * Build the rebuild dispatcher Closure based on config strategy.
     *
     * The cache must be built in the process that reads it: APCu belongs to the web server's
     * processes, and a queue worker or another server has its own.
     *
     * sync:           null (KuraManager rebuilds at once, in this request)
     * after_response: rebuilds in this process after the response is sent, once per table,
     *                 unless the cache was built in the meantime
     * callback:       the closure set in kura.rebuild.callback
     *
     * @return (\Closure(CacheRepository): void)|null
     */
    private function buildRebuildDispatcher(KuraConfig $config): ?\Closure
    {
        return match ($config->string('kura.rebuild.strategy', 'sync')) {
            'sync' => null,
            'after_response' => function (CacheRepository $repository): void {
                defer(function () use ($repository): void {
                    if ($repository->pks() === false) {
                        $this->app->make(KuraManager::class)->rebuild($repository->table());
                    }
                }, 'kura:rebuild:'.$repository->table(), always: true);
            },
            'callback' => $config->rebuildCallback() ?? throw new \InvalidArgumentException(
                "kura.rebuild.strategy is 'callback' but kura.rebuild.callback is not set.",
            ),
            'queue' => throw new \InvalidArgumentException(
                "kura.rebuild.strategy 'queue' was removed in 0.12.0: a queue worker has its own APCu, so the web server never saw the cache it built. Use 'after_response' to rebuild after the response in the web server, or 'sync'.",
            ),
            default => throw new \InvalidArgumentException(
                "Unknown kura.rebuild.strategy. Use 'sync', 'after_response' or 'callback'.",
            ),
        };
    }
}
