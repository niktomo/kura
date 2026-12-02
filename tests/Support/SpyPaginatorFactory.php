<?php

declare(strict_types=1);

namespace Kura\Tests\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Contracts\Pagination\Paginator as PaginatorContract;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Kura\Contracts\PaginatorFactoryInterface;

/**
 * Records what the query builder hands over and returns a paginator made from it.
 */
final class SpyPaginatorFactory implements PaginatorFactoryInterface
{
    /** @var array{items: list<array<string, mixed>>, total: int|null, perPage: int, currentPage: int, pageName: string}|null */
    public ?array $handedOver = null;

    /** @var LengthAwarePaginatorContract<int, array<string, mixed>>|PaginatorContract<int, array<string, mixed>>|null */
    public LengthAwarePaginatorContract|PaginatorContract|null $made = null;

    public function __construct(private readonly int $currentPage = 1) {}

    #[\Override]
    public function currentPage(string $pageName): int
    {
        return $this->currentPage;
    }

    #[\Override]
    public function lengthAware(array $items, int $total, int $perPage, int $currentPage, string $pageName): LengthAwarePaginatorContract
    {
        $this->handedOver = ['items' => $items, 'total' => $total, 'perPage' => $perPage, 'currentPage' => $currentPage, 'pageName' => $pageName];

        return $this->made = new LengthAwarePaginator($items, $total, $perPage, $currentPage);
    }

    #[\Override]
    public function simple(array $items, int $perPage, int $currentPage, string $pageName): PaginatorContract
    {
        $this->handedOver = ['items' => $items, 'total' => null, 'perPage' => $perPage, 'currentPage' => $currentPage, 'pageName' => $pageName];

        return $this->made = new Paginator($items, $perPage, $currentPage);
    }
}
