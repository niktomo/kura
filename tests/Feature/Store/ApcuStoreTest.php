<?php

declare(strict_types=1);

namespace Kura\Tests\Feature\Store;

use Kura\Store\ApcuStore;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ApcuStore を実際の APCu に対して検証する（APCu の無い環境ではスキップ）。
 * 別の ApcuStore インスタンスは「同じホスト上の別プロセス」とみなす。
 */
#[RequiresPhpExtension('apcu')]
class ApcuStoreTest extends TestCase
{
    private string $prefix;

    #[\Override]
    protected function setUp(): void
    {
        if (! apcu_enabled()) {
            $this->markTestSkipped('APCu is not enabled for the CLI (apc.enable_cli=0).');
        }

        $this->prefix = 'kura-test-'.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        apcu_delete(new \APCUIterator('/^'.preg_quote($this->prefix, '/').':/'));
    }

    private function process(): ApcuStore
    {
        return new ApcuStore(prefix: $this->prefix);
    }

    #[Test]
    public function stored_data_is_returned_for_the_same_table_and_version_only(): void
    {
        // Given
        $store = $this->process();

        // When
        $store->putPks('products', 'v1', [1, 2], 60);
        $store->putRecord('products', 'v1', 1, ['id' => 1, 'name' => 'A'], 60);
        $store->putIndex('products', 'v1', 'name', [['A', [1]]], 60);
        $store->putCompositeIndex('products', 'v1', 'name|id', ['A|1' => [1]], 60);

        // Then
        $this->assertSame([1, 2], $store->getPks('products', 'v1'), '保存した PK 一覧が同じテーブル・バージョンで取得できること');
        $this->assertSame(['id' => 1, 'name' => 'A'], $store->getRecord('products', 'v1', 1), '保存したレコードが取得できること');
        $this->assertSame([['A', [1]]], $store->getIndex('products', 'v1', 'name'), '保存したインデックスが取得できること');
        $this->assertSame(['A|1' => [1]], $store->getCompositeIndex('products', 'v1', 'name|id'), '保存した複合インデックスが取得できること');
        $this->assertFalse($store->getPks('products', 'v2'), '別バージョンのデータは見えないこと');
        $this->assertFalse($store->getRecord('categories', 'v1', 1), '別テーブルのデータは見えないこと');
    }

    #[Test]
    public function flush_removes_only_the_given_table_and_version(): void
    {
        // Given
        $store = $this->process();
        $store->putPks('products', 'v1', [1], 60);
        $store->putPks('products', 'v2', [2], 60);
        $store->putPks('categories', 'v1', [3], 60);

        // When
        $store->flush('products', 'v1');

        // Then
        $this->assertFalse($store->getPks('products', 'v1'), '指定したテーブル・バージョンのデータが消えること');
        $this->assertSame([2], $store->getPks('products', 'v2'), '同じテーブルの別バージョンは残ること');
        $this->assertSame([3], $store->getPks('categories', 'v1'), '別テーブルは残ること');
    }

    #[Test]
    public function lock_is_exclusive_across_processes(): void
    {
        // Given
        $first = $this->process();
        $second = $this->process();

        // When
        $firstAcquired = $first->acquireLock('products', 60);
        $secondAcquired = $second->acquireLock('products', 60);
        $first->releaseLock('products');
        $secondAcquiredAfterRelease = $second->acquireLock('products', 60);

        // Then
        $this->assertTrue($firstAcquired, '空いているロックは取得できること');
        $this->assertFalse($secondAcquired, '他プロセスが保持中のロックは取得できないこと');
        $this->assertTrue($secondAcquiredAfterRelease, '保持者が解放したロックは取得できること');
    }

    #[Test]
    public function releasing_a_lock_held_by_another_process_keeps_it(): void
    {
        // Given
        $holder = $this->process();
        $other = $this->process();
        $holder->acquireLock('products', 60);

        // When
        $other->releaseLock('products');

        // Then
        $this->assertTrue($other->isLocked('products'), '保持していないプロセスの解放ではロックが外れないこと');
        $this->assertFalse($other->acquireLock('products', 60), '保持者のロックが有効なままであること');
    }

    #[Test]
    public function release_after_expiry_does_not_remove_the_lock_reacquired_by_another_process(): void
    {
        // Given: 1 つ目のプロセスの再構築が TTL を超え、その間に 2 つ目のプロセスがロックを取り直した
        $slow = $this->process();
        $next = $this->process();
        $slow->acquireLock('products', 60);
        apcu_delete($slow->lockKey('products')); // TTL 切れを再現
        $next->acquireLock('products', 60);

        // When: 遅れて終わった 1 つ目のプロセスが finally で解放する
        $slow->releaseLock('products');

        // Then
        $this->assertTrue($next->isLocked('products'), '取り直された他プロセスのロックは解放されないこと');
        $this->assertFalse($slow->acquireLock('products', 60), '2 つ目のプロセスのロックが有効なままであること');
    }
}
