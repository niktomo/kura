<?php

declare(strict_types=1);

namespace Kura\Tests\Feature;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Kura\Contracts\VersionResolverInterface;
use Kura\KuraManager;
use Kura\KuraServiceProvider;
use Kura\Store\ArrayStore;
use Kura\Store\StoreInterface;
use Kura\Tests\Support\InMemoryLoader;
use Kura\Tests\Support\ResolvesApplication;
use Laravel\Octane\Events\RequestReceived;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Feature: a Laravel Octane worker does not carry one request's state into the next
 *
 * Octane boots the application once and serves many requests with it, so the KuraManager
 * singleton and the version resolver outlive a request. Octane dispatches RequestReceived
 * at the start of every request, and Kura resets its per-request state there.
 * Testbench serves every request of a test with one application, like an Octane worker.
 */
class OctaneTest extends TestCase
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

        $app['config']->set('kura.warm.enabled', true);
        $app['config']->set('kura.warm.token', 'test-token');
        $app['config']->set('kura.version.driver', 'csv');
        $app['config']->set('kura.version.csv_path', '');
        $app['config']->set('kura.version.cache_ttl', 0);
    }

    /**
     * What Octane does at the start of every request it hands to a worker.
     */
    private function startNextOctaneRequest(): void
    {
        $app = $this->application();
        $app->make('events')->dispatch(new RequestReceived($app, $app, Request::create('/')));
    }

    #[Test]
    public function a_version_requested_from_the_warm_endpoint_does_not_carry_over_to_the_next_request(): void
    {
        // Given: items のデータは v1。このワーカーで warm エンドポイントが version=v2.0.0 で作り直した
        $manager = $this->application()->make(KuraManager::class);
        $manager->register('items', new InMemoryLoader([['id' => 1, 'name' => 'A']], version: 'v1'));
        Route::get('/items/version', static fn (KuraManager $manager): JsonResponse => new JsonResponse([
            'version' => $manager->repository('items')->version(),
        ]));
        $this->postJson('/kura/warm?tables=items&version=v2.0.0', [], ['Authorization' => 'Bearer test-token'])->assertOk();

        // When: 同じワーカーで次のリクエストが始まる
        $this->startNextOctaneRequest();
        $response = $this->getJson('/items/version');

        // Then: 前のリクエストが指定した v2.0.0 ではなく、データのバージョンを使う
        $response->assertExactJson(['version' => 'v1']);
    }

    #[Test]
    public function a_reference_version_activated_after_a_request_is_used_from_the_next_request(): void
    {
        // Given: versions.csv では v1.0.0 が有効で、このワーカーの最初のリクエストがそれを使った
        $csv = tempnam(sys_get_temp_dir(), 'kura-versions-') ?: $this->fail('一時ファイルを作れること');
        File::put($csv, "id,version,activated_at\n1,v1.0.0,2020-01-01 00:00:00\n");
        $this->application()['config']->set('kura.version.csv_path', $csv);

        try {
            $resolver = $this->application()->make(VersionResolverInterface::class);
            $first = $resolver->resolve();
            File::put($csv, "id,version,activated_at\n1,v1.0.0,2020-01-01 00:00:00\n2,v2.0.0,2020-06-01 00:00:00\n");

            // When: v2.0.0 が有効になったあと、同じワーカーで次のリクエストが始まる
            $this->startNextOctaneRequest();
            $next = $resolver->resolve();
        } finally {
            File::delete($csv);
        }

        // Then
        $this->assertSame('v1.0.0', $first, '最初のリクエストでは、その時点で有効なバージョンを使うこと');
        $this->assertSame('v2.0.0', $next, '次のリクエストでは、新しく有効になったバージョンを使うこと');
    }
}
