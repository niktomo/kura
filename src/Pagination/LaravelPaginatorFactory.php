<?php

declare(strict_types=1);

namespace Kura\Pagination;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Kura\Contracts\PaginatorFactoryInterface;

/**
 * Laravel's paginators, with the current page and path taken from the request
 * through the resolvers Laravel's PaginationServiceProvider registers.
 */
final class LaravelPaginatorFactory implements PaginatorFactoryInterface
{
    #[\Override]
    public function currentPage(string $pageName): int
    {
        return Paginator::resolveCurrentPage($pageName);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    #[\Override]
    public function lengthAware(array $items, int $total, int $perPage, int $currentPage, string $pageName): LengthAwarePaginator
    {
        return new LengthAwarePaginator(
            items: $items,
            total: $total,
            perPage: $perPage,
            currentPage: $currentPage,
            options: $this->options($pageName),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return Paginator<int, array<string, mixed>>
     */
    #[\Override]
    public function simple(array $items, int $perPage, int $currentPage, string $pageName): Paginator
    {
        return new Paginator(
            items: $items,
            perPage: $perPage,
            currentPage: $currentPage,
            options: $this->options($pageName),
        );
    }

    /** @return array{path: string, pageName: string} */
    private function options(string $pageName): array
    {
        return [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ];
    }
}
