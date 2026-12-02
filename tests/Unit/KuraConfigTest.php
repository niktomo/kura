<?php

declare(strict_types=1);

namespace Kura\Tests\Unit;

use Illuminate\Config\Repository;
use Kura\CacheRepository;
use Kura\KuraConfig;
use Kura\Store\ArrayStore;
use Kura\Tests\Support\InMemoryLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class KuraConfigTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $kura
     */
    private function config(array $kura): KuraConfig
    {
        return new KuraConfig(new Repository(['kura' => $kura]));
    }

    // -------------------------------------------------------------------------
    // Scalars
    // -------------------------------------------------------------------------

    #[Test]
    public function string_returns_the_configured_value_or_the_default(): void
    {
        // Arrange
        $config = $this->config(['prefix' => 'app']);

        // Act & Assert
        $this->assertSame('app', $config->string('kura.prefix', 'kura'), '設定された文字列が返ること');
        $this->assertSame('sync', $config->string('kura.rebuild.strategy', 'sync'), '未設定ならデフォルトが返ること');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function integers(): iterable
    {
        yield 'int' => [120];
        yield 'env() から来る数字の文字列' => ['120'];
    }

    #[Test]
    #[DataProvider('integers')]
    public function integer_accepts_ints_and_digit_strings(mixed $value): void
    {
        // Arrange
        $config = $this->config(['lock_ttl' => $value]);

        // Act
        $lockTtl = $config->integer('kura.lock_ttl', 60);

        // Assert
        $this->assertSame(120, $lockTtl, 'int と数字だけの文字列は整数として読めること');
    }

    #[Test]
    public function nullable_string_returns_null_when_unset(): void
    {
        // Arrange
        $config = $this->config(['rebuild' => ['queue' => ['connection' => 'redis']]]);

        // Act & Assert
        $this->assertSame('redis', $config->nullableString('kura.rebuild.queue.connection'), '設定された文字列が返ること');
        $this->assertNull($config->nullableString('kura.rebuild.queue.queue'), '未設定なら null が返ること');
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function booleans(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield '1' => [1, true];
        yield '0' => [0, false];
        yield "'true'" => ['true', true];
        yield "'false'" => ['false', false];
    }

    #[Test]
    #[DataProvider('booleans')]
    public function boolean_accepts_bools_and_their_common_spellings(mixed $value, bool $expected): void
    {
        // Arrange
        $config = $this->config(['warm' => ['enabled' => $value]]);

        // Act
        $enabled = $config->boolean('kura.warm.enabled', false);

        // Assert
        $this->assertSame($expected, $enabled, '真偽値と、その一般的な表記が真偽値として読めること');
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'string に配列' => ['string', ['prefix' => ['a']], 'Configuration value for key [kura.prefix] must be a string, array given.'];
        yield 'integer に数字以外の文字列' => ['integer', ['lock_ttl' => '60s'], 'Configuration value for key [kura.lock_ttl] must be an integer, string given.'];
        yield 'integer に小数' => ['integer', ['lock_ttl' => 1.5], 'Configuration value for key [kura.lock_ttl] must be an integer, float given.'];
        yield 'nullableString に整数' => ['nullableString', ['rebuild' => ['queue' => ['connection' => 1]]], 'Configuration value for key [kura.rebuild.queue.connection] must be a string or null, int given.'];
        yield 'boolean に解釈できない文字列' => ['boolean', ['warm' => ['enabled' => 'maybe']], 'Configuration value for key [kura.warm.enabled] must be a boolean, string given.'];
    }

    /**
     * @param  array<string, mixed>  $kura
     */
    #[Test]
    #[DataProvider('invalidValues')]
    public function a_value_of_the_wrong_type_is_rejected_with_its_key(string $method, array $kura, string $message): void
    {
        // Arrange
        $config = $this->config($kura);
        $read = match ($method) {
            'string' => static fn () => $config->string('kura.prefix', 'kura'),
            'integer' => static fn () => $config->integer('kura.lock_ttl', 60),
            'nullableString' => static fn () => $config->nullableString('kura.rebuild.queue.connection'),
            'boolean' => static fn () => $config->boolean('kura.warm.enabled', false),
            default => $this->fail("unknown method {$method}"),
        };

        // Assert
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // Act
        $read();
    }

    // -------------------------------------------------------------------------
    // TTL
    // -------------------------------------------------------------------------

    #[Test]
    public function ttl_keeps_the_known_keys_as_integers(): void
    {
        // Arrange
        $config = $this->config(['ttl' => ['pks' => 3600, 'record' => '4800', 'pks_jitter' => 600, 'meta' => 1]]);

        // Act
        $ttl = $config->ttl('kura.ttl');

        // Assert
        $this->assertSame(['pks' => 3600, 'record' => 4800, 'pks_jitter' => 600], $ttl, '既知のキーだけが整数として返り、未知のキーは無視されること');
    }

    #[Test]
    public function ttl_rejects_a_non_integer_entry_with_its_key(): void
    {
        // Arrange
        $config = $this->config(['ttl' => ['pks' => 'one hour']]);

        // Assert
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Configuration value for key [kura.ttl.pks] must be an integer, string given.');

        // Act
        $config->ttl('kura.ttl');
    }

    // -------------------------------------------------------------------------
    // Per-table settings
    // -------------------------------------------------------------------------

    #[Test]
    public function table_settings_are_split_into_ttls_and_primary_keys(): void
    {
        // Arrange
        $config = $this->config(['tables' => [
            'products' => ['ttl' => ['pks' => 60], 'primary_key' => 'code'],
            'categories' => ['primary_key' => 'slug'],
            'users' => [],
        ]]);

        // Act
        $ttls = $config->tableTtls();
        $primaryKeys = $config->primaryKeyOverrides();

        // Assert
        $this->assertSame(['products' => ['ttl' => ['pks' => 60]], 'categories' => [], 'users' => []], $ttls, 'テーブルごとの TTL が取り出せること');
        $this->assertSame(['products' => 'code', 'categories' => 'slug'], $primaryKeys, 'テーブルごとの主キーの上書きが取り出せること');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidTables(): iterable
    {
        yield 'tables が配列でない' => [['tables' => 'products'], 'Configuration value for key [kura.tables] must be an array, string given.'];
        yield 'テーブルの設定が配列でない' => [['tables' => ['products' => 60]], 'Configuration value for key [kura.tables.products] must be an array, int given.'];
        yield '主キーが文字列でない' => [['tables' => ['products' => ['primary_key' => ['id']]]], 'Configuration value for key [kura.tables.products.primary_key] must be a string, array given.'];
    }

    /**
     * @param  array<string, mixed>  $kura
     */
    #[Test]
    #[DataProvider('invalidTables')]
    public function malformed_table_settings_are_rejected_with_their_key(array $kura, string $message): void
    {
        // Arrange
        $config = $this->config($kura);

        // Assert
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // Act
        $config->primaryKeyOverrides();
    }

    // -------------------------------------------------------------------------
    // Rebuild callback
    // -------------------------------------------------------------------------

    #[Test]
    public function rebuild_callback_is_null_when_unset(): void
    {
        // Arrange
        $config = $this->config([]);

        // Act & Assert
        $this->assertNull($config->rebuildCallback(), 'コールバック未設定なら null が返ること');
    }

    #[Test]
    public function rebuild_callback_receives_the_repository(): void
    {
        // Arrange
        $received = [];
        $config = $this->config(['rebuild' => ['callback' => static function (CacheRepository $repository) use (&$received): void {
            $received[] = $repository;
        }]]);
        $repository = new CacheRepository('products', 'id', new ArrayStore, new InMemoryLoader([]));

        // Act
        $callback = $config->rebuildCallback() ?? $this->fail('コールバックが返ること');
        $callback($repository);

        // Assert
        $this->assertSame([$repository], $received, '設定したコールバックにリポジトリが渡ること');
    }

    #[Test]
    public function rebuild_callback_rejects_a_non_callable(): void
    {
        // Arrange
        $config = $this->config(['rebuild' => ['callback' => 'not_a_function']]);

        // Assert
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Configuration value for key [kura.rebuild.callback] must be a callable or null, string given.');

        // Act
        $config->rebuildCallback();
    }
}
