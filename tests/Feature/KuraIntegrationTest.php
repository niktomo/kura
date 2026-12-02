<?php

declare(strict_types=1);

namespace Kura\Tests\Feature;

use Kura\Facades\Kura;
use Kura\KuraManager;
use Kura\KuraServiceProvider;
use Kura\Store\ArrayStore;
use Kura\Store\StoreInterface;
use Kura\Tests\Support\InMemoryLoader;
use Kura\Tests\Support\ResolvesApplication;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Kura を入れた Laravel アプリで、テーブルの登録・キャッシュ構築・Facade からの問い合わせがつながることを確認する。
 * where / 集計 / 並び替えなどの演算子ごとの場合分けは Unit（ReferenceQueryBuilder*Test ほか）で検証する。
 */
class KuraIntegrationTest extends TestCase
{
    use ResolvesApplication;

    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [KuraServiceProvider::class];
    }

    #[\Override]
    protected function getPackageAliases($app): array
    {
        return ['Kura' => Kura::class];
    }

    #[\Override]
    protected function defineEnvironment($app): void
    {
        // APCu の代わりに ArrayStore を使う
        $app->singleton(StoreInterface::class, static fn (): StoreInterface => new ArrayStore);
    }

    private function manager(): KuraManager
    {
        return $this->application()->make(KuraManager::class);
    }

    #[Test]
    public function a_table_registered_and_built_in_the_container_is_queried_through_the_facade(): void
    {
        // Given: コンテナの KuraManager に users を登録し、キャッシュを構築した
        $this->manager()->register('users', new InMemoryLoader([
            ['id' => 1, 'name' => 'Alice', 'country' => 'JP', 'age' => 28],
            ['id' => 2, 'name' => 'Bob', 'country' => 'US', 'age' => 35],
            ['id' => 3, 'name' => 'Charlie', 'country' => 'JP', 'age' => 22],
        ]));
        $this->manager()->rebuild('users');

        // When: Facade から DB::table() と同じ書き方で問い合わせる
        $names = Kura::table('users')->where('country', 'JP')->orderBy('age')->pluck('name');

        // Then
        $this->assertSame(['Charlie', 'Alice'], $names, 'Facade の問い合わせが、コンテナで登録・構築したキャッシュに届くこと');
    }

    #[Test]
    public function querying_a_table_that_was_never_built_loads_it_from_the_loader(): void
    {
        // Given: 登録だけしてキャッシュは構築していない
        $this->manager()->register('users', new InMemoryLoader([
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]));

        // When
        $count = Kura::table('users')->count();

        // Then
        $this->assertSame(2, $count, 'キャッシュが無いときはローダーから読み込んで結果を返すこと（自己修復）');
    }

    #[Test]
    public function rebuild_all_builds_every_registered_table_independently(): void
    {
        // Given
        $this->manager()->register('users', new InMemoryLoader([['id' => 1, 'name' => 'Alice']]));
        $this->manager()->register('products', new InMemoryLoader([
            ['id' => 1, 'title' => 'Widget'],
            ['id' => 2, 'title' => 'Gadget'],
        ]));

        // When
        $this->manager()->rebuildAll();

        // Then
        $this->assertSame(1, Kura::table('users')->count(), 'users は users のローダーの件数になること');
        $this->assertSame(2, Kura::table('products')->count(), 'products は products のローダーの件数になること');
    }
}
