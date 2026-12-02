<?php

declare(strict_types=1);

namespace Kura\Tests\Unit\Store;

use Kura\Store\ArrayStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ArrayStoreTest extends TestCase
{
    private ArrayStore $store;

    private string $version = 'v1';

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new ArrayStore;
    }

    // -------------------------------------------------------------------------
    // IDs
    // -------------------------------------------------------------------------

    #[Test]
    public function get_ids_returns_false_when_not_stored(): void
    {
        $this->assertFalse(
            $this->store->getPks('users', $this->version),
            'getIds should return false when no ids have been stored for the table',
        );
    }

    #[Test]
    public function get_ids_returns_stored_ids(): void
    {
        $ids = [1, 2, 3];
        $this->store->putPks('users', $this->version, $ids, 3600);

        $this->assertSame(
            $ids,
            $this->store->getPks('users', $this->version),
            'getIds should return the exact ids list that was stored',
        );
    }

    #[Test]
    public function ids_are_isolated_per_table(): void
    {
        $this->store->putPks('users', $this->version, [1, 2], 3600);
        $this->store->putPks('products', $this->version, [10, 20], 3600);

        $this->assertSame(
            [1, 2],
            $this->store->getPks('users', $this->version),
            'Users table ids should be isolated from products',
        );
        $this->assertSame(
            [10, 20],
            $this->store->getPks('products', $this->version),
            'Products table ids should be isolated from users',
        );
    }

    // -------------------------------------------------------------------------
    // Records
    // -------------------------------------------------------------------------

    #[Test]
    public function get_record_returns_false_when_not_stored(): void
    {
        $this->assertFalse(
            $this->store->getRecord('users', $this->version, 1),
            'getRecord should return false when record has not been stored',
        );
    }

    #[Test]
    public function get_record_returns_stored_record(): void
    {
        $record = ['id' => 1, 'name' => 'Alice'];
        $this->store->putRecord('users', $this->version, 1, $record, 3600);

        $this->assertSame(
            $record,
            $this->store->getRecord('users', $this->version, 1),
            'getRecord should return the exact record that was stored',
        );
    }

    #[Test]
    public function records_are_isolated_per_table(): void
    {
        $this->store->putRecord('users', $this->version, 1, ['id' => 1, 'name' => 'Alice'], 3600);
        $this->store->putRecord('products', $this->version, 1, ['id' => 1, 'name' => 'Widget'], 3600);

        $this->assertSame(
            ['id' => 1, 'name' => 'Alice'],
            $this->store->getRecord('users', $this->version, 1),
            'User record should contain Alice, not Widget',
        );
        $this->assertSame(
            ['id' => 1, 'name' => 'Widget'],
            $this->store->getRecord('products', $this->version, 1),
            'Product record should contain Widget, not Alice',
        );
    }

    // -------------------------------------------------------------------------
    // Index
    // -------------------------------------------------------------------------

    #[Test]
    public function get_index_returns_false_when_not_stored(): void
    {
        $this->assertFalse(
            $this->store->getIndex('users', $this->version, 'status'),
            'getIndex should return false when no index has been stored for the column',
        );
    }

    #[Test]
    public function get_index_returns_stored_entries(): void
    {
        $entries = [['active', [1, 2, 3]], ['inactive', [4]]];
        $this->store->putIndex('users', $this->version, 'status', $entries, 3600);

        $this->assertSame(
            $entries,
            $this->store->getIndex('users', $this->version, 'status'),
            'getIndex should return the exact entries that were stored',
        );
    }

    // -------------------------------------------------------------------------
    // Lock
    // -------------------------------------------------------------------------

    #[Test]
    public function is_locked_returns_false_when_not_locked(): void
    {
        $this->assertFalse(
            $this->store->isLocked('users'),
            'isLocked should return false when no lock has been acquired',
        );
    }

    #[Test]
    public function acquire_lock_returns_true_on_first_call(): void
    {
        $this->assertTrue(
            $this->store->acquireLock('users', 30),
            'acquireLock should return true when no lock exists',
        );
    }

    #[Test]
    public function acquire_lock_returns_false_when_already_locked(): void
    {
        $this->store->acquireLock('users', 30);

        $this->assertFalse(
            $this->store->acquireLock('users', 30),
            'acquireLock should return false when the table is already locked',
        );
    }

    #[Test]
    public function is_locked_returns_true_after_acquire(): void
    {
        $this->store->acquireLock('users', 30);

        $this->assertTrue(
            $this->store->isLocked('users'),
            'isLocked should return true after acquiring a lock',
        );
    }

    #[Test]
    public function release_lock_allows_reacquire(): void
    {
        $this->store->acquireLock('users', 30);
        $this->store->releaseLock('users');

        $this->assertTrue(
            $this->store->acquireLock('users', 30),
            'acquireLock should succeed after releasing the lock',
        );
    }

    // -------------------------------------------------------------------------
    // Flush
    // -------------------------------------------------------------------------

    #[Test]
    public function flush_removes_all_data_for_table_and_version(): void
    {
        $this->store->putPks('users', $this->version, [1, 2], 3600);
        $this->store->putRecord('users', $this->version, 1, ['id' => 1], 3600);
        $entries = [['active', [1]]];
        $this->store->putIndex('users', $this->version, 'status', $entries, 3600);

        $this->store->flush('users', $this->version);

        $this->assertFalse(
            $this->store->getPks('users', $this->version),
            'Ids should be removed after flush',
        );
        $this->assertFalse(
            $this->store->getRecord('users', $this->version, 1),
            'Records should be removed after flush',
        );
        $this->assertFalse(
            $this->store->getIndex('users', $this->version, 'status'),
            'Indexes should be removed after flush',
        );
    }

    #[Test]
    public function flush_does_not_affect_other_tables(): void
    {
        $this->store->putPks('users', $this->version, [1], 3600);
        $this->store->putPks('products', $this->version, [10], 3600);

        $this->store->flush('users', $this->version);

        $this->assertSame(
            [10],
            $this->store->getPks('products', $this->version),
            'Flushing users should not affect products',
        );
    }

    #[Test]
    public function flush_does_not_affect_other_versions(): void
    {
        $this->store->putPks('users', 'v1', [1], 3600);
        $this->store->putPks('users', 'v2', [2], 3600);

        $this->store->flush('users', 'v1');

        $this->assertFalse(
            $this->store->getPks('users', 'v1'),
            'v1 ids should be removed after flush',
        );
        $this->assertSame(
            [2],
            $this->store->getPks('users', 'v2'),
            'v2 ids should not be affected by flushing v1',
        );
    }
}
