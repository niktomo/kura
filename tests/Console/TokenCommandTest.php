<?php

namespace Kura\Tests\Console;

use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Kura\KuraServiceProvider;
use Orchestra\Testbench\TestCase;

class TokenCommandTest extends TestCase
{
    private string $envPath;

    protected function getPackageProviders($app): array
    {
        return [KuraServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $app = $this->app ?? $this->fail('The application must be booted');
        $this->envPath = $app->environmentFilePath();
    }

    protected function tearDown(): void
    {
        File::delete($this->envPath);

        parent::tearDown();
    }

    public function test_token_is_written_when_env_only_mentions_the_key_in_other_lines(): void
    {
        // Given: .env has a commented-out token line and another key that ends in KURA_WARM_TOKEN, but no active line
        $env = "# KURA_WARM_TOKEN=old\nOLD_KURA_WARM_TOKEN=older\n";
        File::put($this->envPath, $env);

        // When
        $command = $this->artisan('kura:token');
        $this->assertInstanceOf(PendingCommand::class, $command, 'artisan() must return a PendingCommand');
        $command->assertSuccessful()->run();

        // Then
        $contents = File::get($this->envPath);
        $this->assertSame(1, preg_match_all('/^KURA_WARM_TOKEN=[A-Za-z0-9]{64}$/m', $contents), 'Exactly one active KURA_WARM_TOKEN line with a 64-character token must be written');
        $this->assertStringStartsWith($env, $contents, 'The existing lines must be kept as they were');
    }
}
