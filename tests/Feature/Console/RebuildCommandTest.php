<?php

declare(strict_types=1);

namespace Kura\Tests\Feature\Console;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Kura\KuraServiceProvider;
use Kura\Tests\Support\ResolvesApplication;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Feature: kura:rebuild asks the web server to rebuild the cache
 *
 * APCu belongs to the web server's processes, so the command does not build the cache
 * in its own CLI process: it sends the rebuild to the warm endpoint.
 */
class RebuildCommandTest extends TestCase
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
        $app['config']->set('app.url', 'http://app.test');
        $app['config']->set('kura.warm.enabled', true);
        $app['config']->set('kura.warm.token', 'test-secret-token');
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function runArtisan(string $command, array $parameters = []): PendingCommand
    {
        $result = $this->artisan($command, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $result, 'artisan() が PendingCommand を返すこと');

        return $result;
    }

    #[Test]
    public function rebuild_sends_the_tables_and_the_version_to_the_warm_endpoint(): void
    {
        // Given: Web サーバーの warm エンドポイントが成功を返す
        Http::fake(['*' => Http::response(['message' => 'All tables warmed.'])]);

        // When: users を v2.0.0 で作り直す
        $this->runArtisan('kura:rebuild', ['table' => ['users'], '--reference-version' => 'v2.0.0'])
            ->expectsOutputToContain('All tables warmed.')
            ->assertExitCode(0)
            ->run();

        // Then: Web サーバーに、その場で作り直す（strategy=sync）依頼が 1 件だけ送られている
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://app.test/kura/warm?tables=users&version=v2.0.0&strategy=sync'
            && $request->hasHeader('Authorization', 'Bearer test-secret-token'));
    }

    #[Test]
    public function rebuild_fails_with_the_reason_when_the_web_server_reports_an_error(): void
    {
        // Given: warm エンドポイントが 500 を返す
        Http::fake(['*' => Http::response(['message' => 'Some tables failed.'], 500)]);

        // When / Then: 理由を表示して失敗の終了コードで終わる
        $this->runArtisan('kura:rebuild')
            ->expectsOutputToContain('failed with HTTP 500')
            ->assertExitCode(1);
    }

    #[Test]
    public function rebuild_explains_that_the_warm_endpoint_must_be_enabled(): void
    {
        // Given: warm エンドポイントが無効
        Http::fake();
        $this->application()['config']->set('kura.warm.enabled', false);

        // When / Then: 有効にすべき設定を示して失敗し、何も送らない
        $this->runArtisan('kura:rebuild')
            ->expectsOutputToContain('kura.warm.enabled')
            ->assertExitCode(1)
            ->run();
        Http::assertNothingSent();
    }
}
