<?php

declare(strict_types=1);

namespace Kura\Tests\Unit\Http;

use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Kura\Http\Warm\HttpWarmClient;
use Kura\KuraConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * HttpWarmClient asks the web server, through the warm endpoint, to rebuild the cache in its own processes.
 */
class HttpWarmClientTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $warm
     */
    private static function config(array $warm): KuraConfig
    {
        return new KuraConfig(new Repository([
            'app' => ['url' => 'https://example.com'],
            'kura' => ['lock_ttl' => 60, 'warm' => $warm],
        ]));
    }

    /**
     * @return iterable<string, array{list<string>, string|null, string}>
     */
    public static function requests(): iterable
    {
        yield 'tables and version' => [['products', 'categories'], 'v2.0.0', 'http://127.0.0.1/kura/warm?tables=products%2Ccategories&version=v2.0.0'];
        yield 'all tables, current version' => [[], null, 'http://127.0.0.1/kura/warm'];
    }

    /**
     * @param  list<string>  $tables
     */
    #[Test]
    #[DataProvider('requests')]
    public function warm_posts_a_warm_request_with_the_token(array $tables, ?string $version, string $expectedUrl): void
    {
        // Arrange
        $http = new Factory;
        $http->fake(['*' => Factory::response(['message' => 'All tables warmed.'])]);
        $client = HttpWarmClient::fromConfig($http, self::config(['enabled' => true, 'token' => 'secret', 'path' => 'kura/warm']));

        // Act
        $message = $client->warm($tables, $version);

        // Assert
        $this->assertSame('All tables warmed.', $message, 'The message of the warm endpoint must be returned');
        $http->assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === $expectedUrl
            && $request->hasHeader('Authorization', 'Bearer secret'));
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function baseUrls(): iterable
    {
        yield 'warm.url unset: this server, not app.url (which may lead to another server)' => [null, 'http://127.0.0.1/kura/warm'];
        yield 'warm.url set: that URL' => ['http://127.0.0.1:8080/', 'http://127.0.0.1:8080/kura/warm'];
        yield 'warm.url with a sub path' => ['http://localhost/shop/', 'http://localhost/shop/kura/warm'];
    }

    #[Test]
    #[DataProvider('baseUrls')]
    public function warm_sends_the_request_to_the_configured_url(?string $warmUrl, string $expectedUrl): void
    {
        // Arrange
        $http = new Factory;
        $http->fake(['*' => Factory::response(['message' => 'All tables warmed.'])]);
        $client = HttpWarmClient::fromConfig($http, self::config(['enabled' => true, 'token' => 'secret', 'path' => '/kura/warm', 'url' => $warmUrl]));

        // Act
        $client->warm([], null);

        // Assert
        $http->assertSent(static fn (Request $request): bool => $request->url() === $expectedUrl);
    }

    #[Test]
    public function warm_fails_with_the_status_and_the_body_when_the_web_server_does_not_answer_with_success(): void
    {
        // Arrange
        $http = new Factory;
        $http->fake(['*' => Factory::response(['message' => 'Some tables failed.'], 500)]);
        $client = HttpWarmClient::fromConfig($http, self::config(['enabled' => true, 'token' => 'secret', 'path' => 'kura/warm']));

        // Assert
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Warm request to http://127.0.0.1/kura/warm failed with HTTP 500: {"message":"Some tables failed."}');

        // Act
        $client->warm(['products'], null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function unusableWarmEndpoints(): iterable
    {
        yield 'warm endpoint disabled' => [['enabled' => false, 'token' => 'secret'], 'kura.warm.enabled'];
        yield 'no token' => [['enabled' => true, 'token' => ''], 'kura.warm.token'];
        yield 'null token' => [['enabled' => true, 'token' => null], 'kura.warm.token'];
    }

    /**
     * @param  array<string, mixed>  $warm
     */
    #[Test]
    #[DataProvider('unusableWarmEndpoints')]
    public function from_config_refuses_a_warm_endpoint_that_cannot_be_called(array $warm, string $missingKey): void
    {
        // Assert
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($missingKey);

        // Act
        HttpWarmClient::fromConfig(new Factory, self::config($warm));
    }
}
