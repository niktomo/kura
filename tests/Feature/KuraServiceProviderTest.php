<?php

declare(strict_types=1);

namespace Kura\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\PendingCommand;
use Kura\CacheRepository;
use Kura\Contracts\PaginatorFactoryInterface;
use Kura\Contracts\VersionResolverInterface;
use Kura\Facades\Kura;
use Kura\KuraManager;
use Kura\KuraServiceProvider;
use Kura\Store\ArrayStore;
use Kura\Store\StoreInterface;
use Kura\Tests\Support\InMemoryLoader;
use Kura\Tests\Support\ResolvesApplication;
use Kura\Tests\Support\SpyPaginatorFactory;
use Kura\Tests\Support\TtlRecordingStore;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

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

    #[Test]
    public function store_interface_is_bound_as_singleton(): void
    {
        // Given: the service provider is loaded
        // When: resolving StoreInterface twice
        $first = $this->application()->make(StoreInterface::class);
        $second = $this->application()->make(StoreInterface::class);

        // Then: both references should be the same instance
        $this->assertSame($first, $second, 'StoreInterface should be a singleton');
    }

    #[Test]
    public function kura_manager_is_bound_as_singleton(): void
    {
        // When: resolving KuraManager twice
        $first = $this->application()->make(KuraManager::class);
        $second = $this->application()->make(KuraManager::class);

        // Then: same instance
        $this->assertSame($first, $second, 'KuraManager should be a singleton');
    }

    #[Test]
    public function facade_resolves_to_kura_manager(): void
    {
        // When: calling a method via Facade
        $tables = Kura::registeredTables();

        // Then: returns empty array (no tables registered)
        $this->assertSame([], $tables, 'Facade should resolve to KuraManager');
    }

    #[Test]
    public function config_is_merged(): void
    {
        // When: reading kura config
        $prefix = $this->application()['config']->get('kura.prefix');

        // Then: default prefix
        $this->assertSame('kura', $prefix, 'Config should be merged with default prefix');
    }

    #[Test]
    public function config_can_be_published_to_the_application(): void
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

    #[Test]
    public function rebuild_command_is_registered(): void
    {
        // Given: warm エンドポイントが使える（kura:rebuild は Web サーバーに作り直しを頼む）
        Http::fake(['*' => Http::response(['message' => 'All tables warmed.'])]);
        $this->application()['config']->set('kura.warm.enabled', true);
        $this->application()['config']->set('kura.warm.token', 'test-secret-token');

        // When: running kura:rebuild with no tables
        $result = $this->artisan('kura:rebuild');
        $this->assertInstanceOf(PendingCommand::class, $result, 'artisan() が PendingCommand を返すこと');

        // Then: command should exist and succeed
        $result->assertSuccessful();
    }

    // -------------------------------------------------------------------------
    // CSV auto-discovery
    // -------------------------------------------------------------------------

    protected function enableCsvAutoDiscovery(Application $app): void
    {
        $app['config']->set('kura.csv.auto_discover', true);
        $app['config']->set('kura.csv.base_path', $this->csvTableDirectories());
        $app['config']->set('kura.tables.products.primary_key', 'product_code');
    }

    protected function disableCsvAutoDiscovery(Application $app): void
    {
        $app['config']->set('kura.csv.auto_discover', false);
        $app['config']->set('kura.csv.base_path', $this->csvTableDirectories());
    }

    /**
     * A base path where products/ and countries/ contain data.csv and not_a_table/ does not.
     */
    private function csvTableDirectories(): string
    {
        $basePath = sys_get_temp_dir().'/kura_autodiscover_'.bin2hex(random_bytes(4));
        foreach (['products', 'countries', 'not_a_table'] as $directory) {
            mkdir($basePath.'/'.$directory, recursive: true);
        }
        touch($basePath.'/products/data.csv');
        touch($basePath.'/countries/data.csv');
        $this->beforeApplicationDestroyed(static function () use ($basePath): void {
            (new Filesystem)->deleteDirectory($basePath);
        });

        return $basePath;
    }

    #[Test]
    #[DefineEnvironment('enableCsvAutoDiscovery')]
    public function auto_discovery_registers_each_table_directory_that_has_a_data_csv(): void
    {
        // Given: products/ と countries/ は data.csv を持ち、not_a_table/ は持たない。products の主キーは設定で product_code に上書きしている
        // When: アプリを起動した
        $manager = $this->application()->make(KuraManager::class);
        $tables = $manager->registeredTables();
        sort($tables);

        // Then
        $this->assertSame(['countries', 'products'], $tables, 'data.csv を持つディレクトリだけがテーブルとして登録されること');
        $this->assertSame('product_code', $manager->repository('products')->primaryKey(), '設定の主キー上書きが、自動検出したテーブルにも効くこと');
    }

    #[Test]
    #[DefineEnvironment('disableCsvAutoDiscovery')]
    public function auto_discovery_registers_nothing_when_disabled(): void
    {
        // Given: base_path にテーブルのディレクトリはあるが、auto_discover は false
        // When
        $tables = $this->application()->make(KuraManager::class)->registeredTables();

        // Then
        $this->assertSame([], $tables, 'auto_discover が false なら、base_path にテーブルがあっても登録しないこと');
    }

    // -------------------------------------------------------------------------
    // Rebuild strategy: callback
    // -------------------------------------------------------------------------

    /** @var list<string> */
    private array $tablesHandedToCallback = [];

    protected function useCallbackRebuildStrategy(Application $app): void
    {
        $app['config']->set('kura.rebuild.strategy', 'callback');
        $app['config']->set('kura.rebuild.callback', function (CacheRepository $repository): void {
            $this->tablesHandedToCallback[] = $repository->table();
        });
    }

    #[Test]
    #[DefineEnvironment('useCallbackRebuildStrategy')]
    public function callback_strategy_hands_a_table_without_cache_to_the_configured_callback(): void
    {
        // Given: rebuild.strategy = callback。items は登録済みだがキャッシュは構築していない
        $this->application()->make(KuraManager::class)->register('items', new InMemoryLoader([['id' => 1, 'name' => 'A']]));

        // When
        Kura::table('items')->get();

        // Then
        $this->assertSame(['items'], $this->tablesHandedToCallback, 'キャッシュの無いテーブルを問い合わせると、設定した callback に再構築が渡されること');
    }

    // -------------------------------------------------------------------------
    // Pagination
    // -------------------------------------------------------------------------

    #[Test]
    public function pagination_through_the_facade_returns_the_requested_page_with_its_total(): void
    {
        // Given: items に 3 件が登録されている
        $this->application()->make(KuraManager::class)->register('items', new InMemoryLoader([
            ['id' => 1, 'name' => 'A'],
            ['id' => 2, 'name' => 'B'],
            ['id' => 3, 'name' => 'C'],
        ]));

        // When: 1 ページ 2 件で 2 ページ目を問い合わせる
        $paginator = Kura::table('items')->paginate(2, 'page', 2);

        // Then
        $this->assertSame(3, $paginator->total(), '総件数は登録した 3 件であること');
        $this->assertSame([3], array_column($paginator->items(), 'id'), '2 ページ目には 3 件目だけが入ること');
    }

    private SpyPaginatorFactory $paginators;

    protected function bindSpyPaginatorFactory(Application $app): void
    {
        $this->paginators = new SpyPaginatorFactory;
        $app->instance(PaginatorFactoryInterface::class, $this->paginators);
    }

    #[Test]
    #[DefineEnvironment('bindSpyPaginatorFactory')]
    public function a_paginator_factory_bound_in_the_container_is_the_one_kura_uses(): void
    {
        // Given: アプリが PaginatorFactoryInterface に独自の実装をバインドしている（起動前に設定）
        $this->application()->make(KuraManager::class)->register('items', new InMemoryLoader([['id' => 1, 'name' => 'A']]));

        // When
        $paginator = Kura::table('items')->paginate();

        // Then
        $this->assertSame($this->paginators->made, $paginator, 'バインドした実装が作ったページネーターが返ること');
    }

    // -------------------------------------------------------------------------
    // Rebuild strategy: after_response
    // -------------------------------------------------------------------------

    protected function useAfterResponseRebuildStrategy(Application $app): void
    {
        $app['config']->set('kura.rebuild.strategy', 'after_response');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function responseStatuses(): iterable
    {
        yield 'successful response' => [200];
        yield 'error response' => [500];
    }

    #[Test]
    #[DefineEnvironment('useAfterResponseRebuildStrategy')]
    #[DataProvider('responseStatuses')]
    public function after_response_strategy_rebuilds_once_after_the_response_in_the_same_process(int $status): void
    {
        // Given: rebuild.strategy = after_response。items は登録済みだがキャッシュは無い。ストアは書き込みを記録する
        $store = new TtlRecordingStore;
        $this->application()->instance(StoreInterface::class, $store);
        $this->application()->forgetInstance(KuraManager::class);
        $manager = $this->application()->make(KuraManager::class);
        $manager->register('items', new InMemoryLoader([['id' => 1, 'name' => 'A']]));
        $builtBeforeResponse = null;
        Route::get('/items', static function () use ($manager, $store, $status, &$builtBeforeResponse): JsonResponse {
            $items = $manager->table('items')->get();
            $manager->table('items')->get();
            $builtBeforeResponse = $store->getPks('items', 'v1');

            return new JsonResponse($items, $status);
        });

        // When: 1 回のリクエストの中で 2 回問い合わせる
        $response = $this->getJson('/items');

        // Then
        $response->assertStatus($status);
        $response->assertExactJson([['id' => 1, 'name' => 'A']]);
        $this->assertFalse($builtBeforeResponse, 'レスポンスを返す前には作り直さず、リクエストを待たせないこと');
        $this->assertSame([1], $store->getPks('items', 'v1'), 'レスポンスの後に、このプロセスでキャッシュが作られること（エラーのレスポンスでも）');
        $this->assertCount(1, $store->pksTtls, '2 回問い合わせても、作り直しは 1 回だけであること');
    }

    #[Test]
    #[DefineEnvironment('useAfterResponseRebuildStrategy')]
    public function after_response_strategy_skips_the_rebuild_when_the_cache_was_built_during_the_request(): void
    {
        // Given: rebuild.strategy = after_response。items は登録済みだがキャッシュは無い
        $store = new TtlRecordingStore;
        $this->application()->instance(StoreInterface::class, $store);
        $this->application()->forgetInstance(KuraManager::class);
        $manager = $this->application()->make(KuraManager::class);
        $manager->register('items', new InMemoryLoader([['id' => 1, 'name' => 'A']]));
        Route::get('/items', static function () use ($manager): JsonResponse {
            $items = $manager->table('items')->get();
            // 他のリクエストが、このレスポンスより先にキャッシュを作り終えた
            $manager->rebuild('items');

            return new JsonResponse($items);
        });

        // When
        $this->getJson('/items')->assertOk();

        // Then
        $this->assertCount(1, $store->pksTtls, 'キャッシュが既にあれば、レスポンスの後に作り直さないこと');
    }

    protected function useRemovedQueueRebuildStrategy(Application $app): void
    {
        $app['config']->set('kura.rebuild.strategy', 'queue');
    }

    #[Test]
    #[DefineEnvironment('useRemovedQueueRebuildStrategy')]
    public function the_removed_queue_strategy_is_rejected_with_the_strategy_to_use_instead(): void
    {
        // Given: 0.12.0 で削除した rebuild.strategy = queue（ワーカーの APCu は Web サーバーのものではない）

        // Then: 代わりの after_response を示して失敗する
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'after_response'");

        // When
        $this->application()->make(KuraManager::class);
    }

    protected function useUnknownRebuildStrategy(Application $app): void
    {
        $app['config']->set('kura.rebuild.strategy', 'later');
    }

    #[Test]
    #[DefineEnvironment('useUnknownRebuildStrategy')]
    public function an_unknown_rebuild_strategy_is_rejected(): void
    {
        // Then: 黙って sync として扱わず、使える値を示して失敗する
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('kura.rebuild.strategy');

        // When
        $this->application()->make(KuraManager::class);
    }

    #[Test]
    public function callback_strategy_throws_when_callback_not_set(): void
    {
        // Given
        $this->application()['config']->set('kura.rebuild.strategy', 'callback');
        $this->application()['config']->set('kura.rebuild.callback', null);

        $this->application()->forgetInstance(KuraManager::class);
        (new KuraServiceProvider($this->application()))->register();

        // When / Then — exception thrown when KuraManager is resolved
        $this->expectException(\InvalidArgumentException::class);
        $this->application()->make(KuraManager::class);
    }

    #[Test]
    public function version_resolver_reads_the_configured_csv_and_pins_the_version_for_the_request(): void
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
