<?php

declare(strict_types=1);

namespace Kura\Tests\Support;

use Kura\Loader\LoaderInterface;

/**
 * Simple in-memory LoaderInterface implementation for tests.
 */
final readonly class InMemoryLoader implements LoaderInterface
{
    /**
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, string>  $columns
     * @param  list<array{columns: list<string>, unique: bool}>  $indexes
     */
    public function __construct(
        private array $records,
        private array $columns = [],
        private array $indexes = [],
        private string $version = 'v1',
        private string $primaryKeyColumn = 'id',
    ) {}

    #[\Override]
    public function load(): \Generator
    {
        yield from $this->records;
    }

    #[\Override]
    public function columns(): array
    {
        return $this->columns;
    }

    #[\Override]
    public function indexes(): array
    {
        return $this->indexes;
    }

    #[\Override]
    public function primaryKey(): string
    {
        return $this->primaryKeyColumn;
    }

    #[\Override]
    public function version(): string
    {
        return $this->version;
    }
}
