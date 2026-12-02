<?php

declare(strict_types=1);

namespace Kura\Tests\Feature\Version;

use Kura\Contracts\VersionsLoaderInterface;
use Kura\Tests\Support\FrozenClock;
use Kura\Version\CachedVersionResolver;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * CachedVersionResolver が実際の APCu を介してバージョン行を共有することを確認する（APCu が無い環境ではスキップ）。
 * 有効なバージョンの選び方の場合分けは Unit の CachedVersionResolverTest で検証する。
 */
#[RequiresPhpExtension('apcu')]
class CachedVersionResolverApcuTest extends TestCase
{
    private string $cacheKey;

    #[\Override]
    protected function setUp(): void
    {
        if (! apcu_enabled()) {
            $this->markTestSkipped('APCu is not enabled for the CLI (apc.enable_cli=0).');
        }

        $this->cacheKey = 'kura-test-'.bin2hex(random_bytes(4)).':reference_versions';
    }

    #[\Override]
    protected function tearDown(): void
    {
        apcu_delete($this->cacheKey);
    }

    /**
     * @param  list<array{version: string, activated_at: string}>  $rows
     */
    private function resolver(array $rows): CachedVersionResolver
    {
        $loader = new readonly class($rows) implements VersionsLoaderInterface
        {
            /** @param list<array{version: string, activated_at: string}> $rows */
            public function __construct(private array $rows) {}

            #[\Override]
            public function loadAll(): array
            {
                return $this->rows;
            }
        };

        return new CachedVersionResolver(
            inner: $loader,
            clock: new FrozenClock(new \DateTimeImmutable('2026-06-01 00:00:00')),
            cacheKey: $this->cacheKey,
        );
    }

    #[Test]
    public function version_rows_cached_by_one_process_are_used_by_another(): void
    {
        // Given: 1 つ目のプロセスが v1 を読み込んで APCu に載せた
        $this->resolver([['version' => 'v1', 'activated_at' => '2026-01-01 00:00:00']])->resolve();

        // When: 2 つ目のプロセス（ソースでは v2 が有効）が解決する
        $version = $this->resolver([['version' => 'v2', 'activated_at' => '2026-01-01 00:00:00']])->resolve();

        // Then
        $this->assertSame('v1', $version, 'TTL の間は APCu に載ったバージョン行が使われること');
    }

    #[Test]
    public function malformed_rows_in_apcu_are_ignored_and_reloaded_from_the_source(): void
    {
        // Given: 別の形式のデータが同じキーに残っている（例: 古いバージョンの kura が書いたもの）
        apcu_store($this->cacheKey, [['version' => 1]]);

        // When
        $version = $this->resolver([['version' => 'v2', 'activated_at' => '2026-01-01 00:00:00']])->resolve();

        // Then
        $this->assertSame('v2', $version, '形式の合わない APCu のデータは使わず、ソースから読み直すこと');
    }
}
