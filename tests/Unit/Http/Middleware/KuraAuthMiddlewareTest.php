<?php

declare(strict_types=1);

namespace Kura\Tests\Unit\Http\Middleware;

use Illuminate\Config\Repository;
use Illuminate\Http\Request;
use Kura\Http\Middleware\KuraAuthMiddleware;
use Kura\KuraConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

class KuraAuthMiddlewareTest extends TestCase
{
    private function handle(mixed $configuredToken, ?string $bearer): Response
    {
        $middleware = new KuraAuthMiddleware(new KuraConfig(new Repository(['kura' => ['warm' => ['token' => $configuredToken]]])));
        $server = $bearer === null ? [] : ['HTTP_AUTHORIZATION' => "Bearer {$bearer}"];

        return $middleware->handle(Request::create('/kura/warm', 'POST', server: $server), static fn (): Response => new Response('passed', 200));
    }

    /**
     * @return iterable<string, array{mixed, ?string, int}>
     */
    public static function requests(): iterable
    {
        yield 'トークン未設定（空文字）' => ['', 'anything', 403];
        yield 'トークン未設定（.env に null）' => [null, 'anything', 403];
        yield 'Authorization ヘッダーなし' => ['secret', null, 401];
        yield 'トークン違い' => ['secret', 'wrong', 401];
        yield 'トークン一致' => ['secret', 'secret', 200];
    }

    #[Test]
    #[DataProvider('requests')]
    public function only_requests_with_the_configured_token_pass(mixed $configuredToken, ?string $bearer, int $expectedStatus): void
    {
        // Act
        $response = $this->handle($configuredToken, $bearer);

        // Assert
        $this->assertSame($expectedStatus, $response->getStatusCode(), '設定済みのトークンと一致するリクエストだけが通り、未設定なら 403・不一致なら 401 になること');
    }
}
