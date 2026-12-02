<?php

declare(strict_types=1);

namespace Kura\Tests\Support;

use Kura\Store\ArrayStore;
use Kura\Store\StoreInterface;

/**
 * An ArrayStore that also records the TTLs a rebuild writes with.
 */
final class TtlRecordingStore implements StoreInterface
{
    /** @var list<int> */
    public array $pksTtls = [];

    /** @var list<int> */
    public array $lockTtls = [];

    private readonly ArrayStore $store;

    public function __construct()
    {
        $this->store = new ArrayStore;
    }

    #[\Override]
    public function getPks(string $table, string $version): array|false
    {
        return $this->store->getPks($table, $version);
    }

    #[\Override]
    public function putPks(string $table, string $version, array $pks, int $ttl): void
    {
        $this->pksTtls[] = $ttl;
        $this->store->putPks($table, $version, $pks, $ttl);
    }

    #[\Override]
    public function getRecord(string $table, string $version, int|string $id): array|false
    {
        return $this->store->getRecord($table, $version, $id);
    }

    #[\Override]
    public function putRecord(string $table, string $version, int|string $id, array $record, int $ttl): void
    {
        $this->store->putRecord($table, $version, $id, $record, $ttl);
    }

    #[\Override]
    public function getIndex(string $table, string $version, string $column): array|false
    {
        return $this->store->getIndex($table, $version, $column);
    }

    #[\Override]
    public function putIndex(string $table, string $version, string $column, array $entries, int $ttl): void
    {
        $this->store->putIndex($table, $version, $column, $entries, $ttl);
    }

    #[\Override]
    public function getCompositeIndex(string $table, string $version, string $name): array|false
    {
        return $this->store->getCompositeIndex($table, $version, $name);
    }

    #[\Override]
    public function putCompositeIndex(string $table, string $version, string $name, array $map, int $ttl): void
    {
        $this->store->putCompositeIndex($table, $version, $name, $map, $ttl);
    }

    #[\Override]
    public function acquireLock(string $table, int $ttl): bool
    {
        $this->lockTtls[] = $ttl;

        return $this->store->acquireLock($table, $ttl);
    }

    #[\Override]
    public function releaseLock(string $table): void
    {
        $this->store->releaseLock($table);
    }

    #[\Override]
    public function isLocked(string $table): bool
    {
        return $this->store->isLocked($table);
    }

    #[\Override]
    public function flush(string $table, string $version): void
    {
        $this->store->flush($table, $version);
    }
}
