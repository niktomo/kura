<?php

declare(strict_types=1);

namespace Kura\Tests\Unit\Store;

use Kura\Store\ApcuStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Key generation logic only — no APCu calls, no Docker needed.
 */
class ApcuStoreKeyTest extends TestCase
{
    private ApcuStore $store;

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new ApcuStore(prefix: 'kura');
    }

    #[Test]
    public function ids_key(): void
    {
        $this->assertSame(
            'kura:users:v1:pks',
            $this->store->pksKey('users', 'v1'),
            'ids key should include prefix, table, and version',
        );
    }

    #[Test]
    public function record_key_with_integer_id(): void
    {
        $this->assertSame(
            'kura:users:v1:record:1',
            $this->store->recordKey('users', 'v1', 1),
            'record key should include prefix, table, version, and integer id',
        );
    }

    #[Test]
    public function record_key_with_string_id(): void
    {
        $this->assertSame(
            'kura:users:v1:record:abc',
            $this->store->recordKey('users', 'v1', 'abc'),
            'record key should include prefix, table, version, and string id',
        );
    }

    #[Test]
    public function index_key_single_column(): void
    {
        $this->assertSame(
            'kura:users:v1:idx:status',
            $this->store->indexKey('users', 'v1', 'status'),
            'index key for single column should include prefix, table, version, and column',
        );
    }

    #[Test]
    public function lock_key_has_no_version(): void
    {
        $this->assertSame(
            'kura:users:lock',
            $this->store->lockKey('users'),
            'lock key should not include version',
        );
    }
}
