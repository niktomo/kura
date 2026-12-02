<?php

declare(strict_types=1);

namespace Kura\Tests\Feature\Console;

use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Kura\KuraServiceProvider;
use Kura\Tests\Support\ResolvesApplication;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * kura:token がトークン生成・.env 書き込みをつなぐことを確認する。
 * .env の書き換え方（追記・置換・コメント行の扱い）の場合分けは Unit の EnvFileTest で検証する。
 */
class TokenCommandTest extends TestCase
{
    use ResolvesApplication;

    private string $envPath;

    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [KuraServiceProvider::class];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->envPath = $this->application()->environmentFilePath();
    }

    #[\Override]
    protected function tearDown(): void
    {
        File::delete($this->envPath);

        parent::tearDown();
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
    public function generated_token_is_written_to_env_next_to_a_commented_out_line(): void
    {
        // Given: .env にはコメントアウトされた古いトークン行だけがある
        File::put($this->envPath, "# KURA_WARM_TOKEN=old\n");

        // When
        $this->runArtisan('kura:token')->assertSuccessful();

        // Then
        $matched = preg_match_all('/^KURA_WARM_TOKEN=([A-Za-z0-9]{64})$/m', File::get($this->envPath));
        $this->assertSame(1, $matched, '64 文字のトークンを持つ有効な KURA_WARM_TOKEN 行がちょうど 1 行書き込まれること');
    }

    #[Test]
    public function show_option_prints_the_configured_token_without_touching_env(): void
    {
        // Given
        File::put($this->envPath, "APP_NAME=Kura\n");
        $this->application()['config']->set('kura.warm.token', 'configured-token');

        // When
        $this->runArtisan('kura:token', ['--show' => true])
            ->expectsOutputToContain('configured-token')
            ->assertSuccessful();

        // Then
        $this->assertSame("APP_NAME=Kura\n", File::get($this->envPath), '--show では .env を変更しないこと');
    }
}
