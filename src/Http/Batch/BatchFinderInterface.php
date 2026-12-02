<?php

declare(strict_types=1);

namespace Kura\Http\Batch;

interface BatchFinderInterface
{
    public function find(string $batchId): ?BatchSummary;
}
