<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kura;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kura\Http\Controllers\WarmController as KuraWarmController;
use Kura\KuraConfig;
use Kura\KuraManager;

/**
 * The warm endpoint of this application: POST /kura/warm.
 *
 * Kura's controller does the rebuild, so fixes in Kura reach this endpoint when you update
 * the package. Add what your application needs around it — authorization, logging,
 * notifications, etc.
 *
 * Registered in config/kura.php:
 *   'warm' => ['controller' => \App\Http\Controllers\Kura\WarmController::class]
 */
class WarmController extends KuraWarmController
{
    #[\Override]
    public function __invoke(Request $request, KuraManager $manager, KuraConfig $config): JsonResponse
    {
        return parent::__invoke($request, $manager, $config);
    }
}
