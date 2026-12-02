<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kura;

use Illuminate\Http\JsonResponse;
use Kura\Http\Controllers\WarmStatusController as KuraWarmStatusController;

/**
 * The status endpoint of this application: GET /kura/warm/status/{batchId}.
 *
 * Kura's controller reads the batch, so fixes in Kura reach this endpoint when you update
 * the package. Add what your application needs around it — authorization, extra metadata, etc.
 *
 * Registered in config/kura.php:
 *   'warm' => ['status_controller' => \App\Http\Controllers\Kura\WarmStatusController::class]
 */
class WarmStatusController extends KuraWarmStatusController
{
    #[\Override]
    public function __invoke(string $batchId): JsonResponse
    {
        return parent::__invoke($batchId);
    }
}
