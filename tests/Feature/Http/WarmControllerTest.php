<?php

declare(strict_types=1);

namespace Kura\Tests\Feature\Http;

use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Kura\Jobs\RebuildCacheJob;
use Kura\KuraManager;
use Kura\KuraServiceProvider;
use Kura\Store\ArrayStore;
use Kura\Store\StoreInterface;
use Kura\Tests\Support\InMemoryLoader;
use Kura\Tests\Support\ResolvesApplication;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Feature: Warm endpoint rebuilds APCu cache via HTTP
 *
 * Given warm endpoint is enabled with a valid token,
 * When POST /kura/warm is called,
 * Then all registered tables should be rebuilt and cached.
 */
class WarmControllerTest extends TestCase
{
    use ResolvesApplication;

    private ArrayStore $store;

    /** @var list<array<string, mixed>> */
    private array $products = [
        ['id' => 1, 'name' => 'Widget A', 'price' => 500],
        ['id' => 2, 'name' => 'Widget B', 'price' => 200],
    ];

    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [KuraServiceProvider::class];
    }

    #[\Override]
    protected function defineEnvironment($app): void
    {
        $this->store = new ArrayStore;
        $app->singleton(StoreInterface::class, fn () => $this->store);

        $app['config']->set('kura.warm.enabled', true);
        $app['config']->set('kura.warm.token', 'test-secret-token');
        $app['config']->set('kura.version.driver', 'csv');
        $app['config']->set('kura.version.csv_path', __DIR__.'/../Support/versions.csv');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $manager = $this->application()->make(KuraManager::class);

        $manager->register('products', new InMemoryLoader(
            records: $this->products,
            columns: ['id' => 'int', 'name' => 'string', 'price' => 'int'],
        ));
    }

    // =========================================================================
    // Authentication
    // =========================================================================

    #[Test]
    public function warm_rejects_request_without_token(): void
    {
        // Given: no Authorization header
        // When: POST /kura/warm
        $response = $this->postJson('/kura/warm');

        // Then: 401 Unauthorized
        $response->assertStatus(401);
        $response->assertJson(['message' => 'Unauthorized.']);
    }

    // =========================================================================
    // Successful warm
    // =========================================================================

    #[Test]
    public function warm_rebuilds_all_tables(): void
    {
        // Given: products table is registered
        // When: POST /kura/warm with valid token
        $response = $this->postJson('/kura/warm', [], [
            'Authorization' => 'Bearer test-secret-token',
        ]);

        // Then: 200 with success
        $response->assertStatus(200);
        $response->assertJson([
            'message' => 'All tables warmed.',
            'tables' => [
                'products' => ['status' => 'ok'],
            ],
        ]);
    }

    #[Test]
    public function warm_rebuilds_specific_tables(): void
    {
        // Given: products table is registered
        // When: POST /kura/warm?tables=products
        $response = $this->postJson('/kura/warm?tables=products', [], [
            'Authorization' => 'Bearer test-secret-token',
        ]);

        // Then: only products table is rebuilt
        $response->assertStatus(200);
        $response->assertJsonCount(1, 'tables');
    }

    #[Test]
    public function warm_rejects_tables_given_as_an_array(): void
    {
        // Given: products table is registered
        // When: tables is sent as an array (tables[]=products) instead of a comma-separated string
        $response = $this->postJson('/kura/warm?tables[]=products', [], [
            'Authorization' => 'Bearer test-secret-token',
        ]);

        // Then: the request is rejected instead of falling back to every table
        $response->assertStatus(422);
        $response->assertJson(['message' => 'The version and tables query parameters must be strings.']);
    }

    #[Test]
    public function warm_with_version_override(): void
    {
        // Given: products table is registered
        // When: POST /kura/warm?version=v2.0.0
        $response = $this->postJson('/kura/warm?version=v2.0.0', [], [
            'Authorization' => 'Bearer test-secret-token',
        ]);

        // Then: rebuilt with overridden version
        $response->assertStatus(200);
        $response->assertJsonPath('tables.products.version', 'v2.0.0');
    }

    #[Test]
    public function warm_returns_empty_when_no_tables(): void
    {
        // Given: no tables registered (fresh manager)
        $this->application()->singleton(KuraManager::class, fn ($app) => new KuraManager(
            store: $app->make(StoreInterface::class),
        ));

        // When: POST /kura/warm
        $response = $this->postJson('/kura/warm', [], [
            'Authorization' => 'Bearer test-secret-token',
        ]);

        // Then: 200 with empty tables
        $response->assertStatus(200);
        $response->assertJson(['message' => 'No tables registered.', 'tables' => []]);
    }

    // =========================================================================
    // Configuration
    // =========================================================================

    protected function useCustomWarmPath(Application $app): void
    {
        $app['config']->set('kura.warm.path', 'custom/warm');
    }

    #[Test]
    #[DefineEnvironment('useCustomWarmPath')]
    public function warm_endpoint_is_served_at_the_configured_path(): void
    {
        // Given: kura.warm.path = custom/warm（起動前に設定）
        // When
        $response = $this->postJson('/custom/warm', [], [
            'Authorization' => 'Bearer test-secret-token',
        ]);

        // Then
        $response->assertStatus(200);
        $response->assertJsonPath('tables.products.status', 'ok');
    }

    // =========================================================================
    // Queue strategy — Bus::batch() dispatch
    // =========================================================================

    #[Test]
    public function queue_strategy_dispatches_one_configured_job_per_registered_table(): void
    {
        // Given: strategy = queue、接続とキュー名を設定、テーブルは products と categories
        Bus::fake();
        Schema::shouldReceive('hasTable')->with('job_batches')->andReturn(true);
        $this->application()['config']->set('kura.rebuild.strategy', 'queue');
        $this->application()['config']->set('kura.rebuild.queue.connection', 'redis');
        $this->application()['config']->set('kura.rebuild.queue.queue', 'kura-jobs');
        $this->application()->make(KuraManager::class)->register('categories', new InMemoryLoader(
            records: [['id' => 1, 'name' => 'Electronics']],
            columns: ['id' => 'int', 'name' => 'string'],
        ));

        // When: POST /kura/warm?version=v2.0.0
        $response = $this->postJson('/kura/warm?version=v2.0.0', [], [
            'Authorization' => 'Bearer test-secret-token',
        ]);

        // Then: 202 で batch_id を返し、テーブルごとに設定どおりのジョブが 1 つずつ投入される
        $response->assertStatus(202);
        $response->assertJsonStructure(['message', 'batch_id', 'tables']);
        $response->assertJsonPath('tables.products.status', 'dispatched');
        Bus::assertBatched(static function (PendingBatch $batch): bool {
            $tables = [];
            foreach ($batch->jobs as $job) {
                if (! $job instanceof RebuildCacheJob || $job->connection !== 'redis' || $job->queue !== 'kura-jobs' || $job->version !== 'v2.0.0') {
                    return false;
                }
                $tables[] = $job->table;
            }
            sort($tables);

            return $tables === ['categories', 'products'];
        });
    }

    #[Test]
    public function warm_returns_500_when_job_batches_table_is_missing(): void
    {
        // Given: strategy = queue but job_batches table does not exist
        Bus::fake();
        $this->application()['config']->set('kura.rebuild.strategy', 'queue');

        // Simulate missing job_batches table via Schema mock
        Schema::shouldReceive('hasTable')
            ->with('job_batches')
            ->andReturn(false);

        // When: POST /kura/warm
        $response = $this->postJson('/kura/warm', [], [
            'Authorization' => 'Bearer test-secret-token',
        ]);

        // Then: 500 with helpful message
        $response->assertStatus(500);
        $response->assertJsonFragment(['message' => 'job_batches table is missing. Run: php artisan queue:batches-table && php artisan migrate']);
    }
}
