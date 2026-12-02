<?php

declare(strict_types=1);

namespace Kura\Http\Warm;

use Illuminate\Http\Client\Factory;
use Kura\KuraConfig;

/**
 * Calls the warm endpoint (POST kura.warm.path, Bearer kura.warm.token), so the web process
 * that handles the request rebuilds the cache.
 *
 * Each web server has its own APCu, so the endpoint is reached on this server: at kura.warm.url,
 * or at http://127.0.0.1 when that is unset. app.url is not used: through a load balancer it
 * may reach, and warm, another server.
 */
final readonly class HttpWarmClient implements WarmClientInterface
{
    public function __construct(
        private Factory $http,
        private string $endpoint,
        private string $token,
        private int $timeoutSeconds,
    ) {}

    /**
     * @throws \InvalidArgumentException when the warm endpoint is disabled or has no token
     */
    public static function fromConfig(Factory $http, KuraConfig $config): self
    {
        if (! $config->boolean('kura.warm.enabled', false)) {
            throw new \InvalidArgumentException(
                'Kura hands rebuilds to the web server through the warm endpoint, which is disabled. '
                .'Set kura.warm.enabled to true and set kura.warm.token (php artisan kura:token).',
            );
        }

        $token = $config->nullableString('kura.warm.token') ?? '';
        if ($token === '') {
            throw new \InvalidArgumentException(
                'Kura hands rebuilds to the web server through the warm endpoint, but kura.warm.token is empty. '
                .'Generate one with php artisan kura:token.',
            );
        }

        $baseUrl = $config->nullableString('kura.warm.url') ?? 'http://127.0.0.1';
        $path = $config->string('kura.warm.path', 'kura/warm');

        return new self(
            http: $http,
            endpoint: rtrim($baseUrl, '/').'/'.ltrim($path, '/'),
            token: $token,
            // A rebuild is expected to finish within the rebuild lock's lifetime.
            timeoutSeconds: $config->integer('kura.lock_ttl', 60),
        );
    }

    #[\Override]
    public function warm(array $tables, ?string $version): string
    {
        $query = http_build_query(array_filter(
            ['tables' => implode(',', $tables), 'version' => $version ?? ''],
            static fn (string $value): bool => $value !== '',
        ));

        $response = $this->http
            ->withToken($this->token)
            ->acceptJson()
            ->timeout($this->timeoutSeconds)
            ->post($query === '' ? $this->endpoint : $this->endpoint.'?'.$query);

        if (! $response->successful()) {
            throw new \RuntimeException(sprintf(
                'Warm request to %s failed with HTTP %d: %s',
                $this->endpoint,
                $response->status(),
                $response->body(),
            ));
        }

        $message = $response->json('message');

        return is_string($message) ? $message : $response->body();
    }
}
