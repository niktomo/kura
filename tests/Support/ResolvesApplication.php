<?php

declare(strict_types=1);

namespace Kura\Tests\Support;

use Illuminate\Foundation\Application;

/**
 * For Testbench tests: returns the booted application without assert().
 */
trait ResolvesApplication
{
    private function application(): Application
    {
        return $this->app ?? $this->fail('Application が初期化されていること');
    }
}
