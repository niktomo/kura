<?php

declare(strict_types=1);

namespace Kura\Contracts;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;

/**
 * Builds the paginators that ReferenceQueryBuilder::paginate() and simplePaginate() return,
 * and tells the builder which page the current request asks for.
 *
 * Kura binds Kura\Pagination\LaravelPaginatorFactory; bind another implementation to change
 * how pages are resolved or which paginator classes are returned.
 */
interface PaginatorFactoryInterface
{
    public function currentPage(string $pageName): int;

    /**
     * @param  list<array<string, mixed>>  $items  the records on the page
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function lengthAware(array $items, int $total, int $perPage, int $currentPage, string $pageName): LengthAwarePaginator;

    /**
     * @param  list<array<string, mixed>>  $items  up to $perPage + 1 records; one more than $perPage means a next page exists
     * @return Paginator<int, array<string, mixed>>
     */
    public function simple(array $items, int $perPage, int $currentPage, string $pageName): Paginator;
}
