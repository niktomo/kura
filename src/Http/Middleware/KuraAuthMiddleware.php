<?php

declare(strict_types=1);

namespace Kura\Http\Middleware;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kura\KuraConfig;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates warm endpoint requests via Bearer token.
 *
 * Token is configured in kura.warm.token.
 * If no token is configured (empty or null), all requests are denied.
 */
class KuraAuthMiddleware
{
    public function __construct(
        private readonly KuraConfig $config,
    ) {}

    /**
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        $configuredToken = $this->config->nullableString('kura.warm.token') ?? '';

        if ($configuredToken === '') {
            return new JsonResponse(
                ['message' => 'Warm endpoint is not configured. Set kura.warm.token.'],
                403,
            );
        }

        $bearerToken = $request->bearerToken();

        if ($bearerToken === null || ! hash_equals($configuredToken, $bearerToken)) {
            return new JsonResponse(
                ['message' => 'Unauthorized.'],
                401,
            );
        }

        return $next($request);
    }
}
