<?php

declare(strict_types=1);

namespace Kura\Tests\Unit;

use Kura\CacheRepository;
use Kura\Contracts\PaginatorFactoryInterface;
use Kura\ReferenceQueryBuilder;
use Kura\Store\ArrayStore;
use Kura\Tests\Support\InMemoryLoader;
use Kura\Tests\Support\SpyPaginatorFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * paginate() and simplePaginate() hand the page to the configured PaginatorFactoryInterface.
 */
class ReferenceQueryBuilderPaginatorFactoryTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $users = [
        ['id' => 1, 'name' => 'Alice', 'country' => 'JP'],
        ['id' => 2, 'name' => 'Bob',   'country' => 'US'],
        ['id' => 3, 'name' => 'Carol', 'country' => 'JP'],
        ['id' => 4, 'name' => 'Dave',  'country' => 'US'],
        ['id' => 5, 'name' => 'Eve',   'country' => 'UK'],
        ['id' => 6, 'name' => 'Frank', 'country' => 'JP'],
        ['id' => 7, 'name' => 'Grace', 'country' => 'US'],
        ['id' => 8, 'name' => 'Heidi', 'country' => 'JP'],
    ];

    private function builder(?PaginatorFactoryInterface $paginators): ReferenceQueryBuilder
    {
        $repository = new CacheRepository(
            table: 'users',
            primaryKey: 'id',
            loader: new InMemoryLoader($this->users),
            store: new ArrayStore,
        );

        return new ReferenceQueryBuilder(
            table: 'users',
            repository: $repository,
            paginators: $paginators,
        );
    }

    #[Test]
    public function paginate_hands_the_requested_page_and_the_total_to_the_factory(): void
    {
        // Arrange
        $paginators = new SpyPaginatorFactory;

        // Act
        $paginator = $this->builder($paginators)->where('country', 'JP')->paginate(2, 'p', 2);

        // Assert
        $this->assertSame([6, 8], array_column($paginators->handedOver['items'] ?? [], 'id'), 'Page 2 of the JP users, two per page, must be handed over');
        $this->assertSame(
            ['total' => 4, 'perPage' => 2, 'currentPage' => 2, 'pageName' => 'p'],
            array_diff_key($paginators->handedOver ?? [], ['items' => true]),
            'The total of matching users and the requested page must be handed over',
        );
        $this->assertSame($paginators->made, $paginator, 'paginate() must return the paginator the factory made');
    }

    #[Test]
    public function paginate_asks_the_factory_for_the_current_page_when_none_is_given(): void
    {
        // Arrange
        $paginators = new SpyPaginatorFactory(currentPage: 3);

        // Act
        $this->builder($paginators)->paginate(3);

        // Assert
        $this->assertSame(3, $paginators->handedOver['currentPage'] ?? null, 'The page the factory reports as current must be used');
        $this->assertSame([7, 8], array_column($paginators->handedOver['items'], 'id'), 'Page 3, three per page, must hold the seventh and eighth users');
    }

    #[Test]
    public function simple_paginate_hands_one_extra_record_so_the_factory_can_tell_a_next_page_exists(): void
    {
        // Arrange
        $paginators = new SpyPaginatorFactory;

        // Act
        $paginator = $this->builder($paginators)->simplePaginate(3, 'p', 1);

        // Assert
        $this->assertSame([1, 2, 3, 4], array_column($paginators->handedOver['items'] ?? [], 'id'), 'One record more than the page size must be handed over');
        $this->assertSame(
            ['total' => null, 'perPage' => 3, 'currentPage' => 1, 'pageName' => 'p'],
            array_diff_key($paginators->handedOver ?? [], ['items' => true]),
            'The requested page must be handed over without a total',
        );
        $this->assertSame($paginators->made, $paginator, 'simplePaginate() must return the paginator the factory made');
    }

    #[Test]
    public function paginate_without_a_paginator_factory_fails_with_a_message_naming_the_missing_factory(): void
    {
        // Arrange
        $builder = $this->builder(null);

        // Assert
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(PaginatorFactoryInterface::class);

        // Act
        $builder->paginate();
    }
}
