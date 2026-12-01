<?php

declare(strict_types=1);

namespace App\Http;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * One page of a resource list with its status filter: `?status=` (one of the list's filters), `?page=`, `?per_page=`
 * (10 by default, up to 100), plus how many records each filter holds (the tab counts).
 *
 * @template TModel of Model
 */
final readonly class FilteredPage
{
    /** Rows per page in every list of the portal unless asked otherwise (`per_page`, up to 100). */
    public const int PER_PAGE = 10;

    /**
     * @param  Collection<int, TModel>  $items
     * @param  array{page: int, per_page: int, total: int, last_page: int, status: string, counts: array<string, int>}  $meta
     */
    private function __construct(public Collection $items, public array $meta) {}

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query  the whole list (already scoped to the organization)
     * @param  array<string, Closure(Builder<T>): mixed>  $filters  status => constraint; 'all' is added
     * @return self<T>
     */
    public static function of(Request $request, Builder $query, array $filters): self
    {
        $filters = ['all' => static fn (Builder $q): Builder => $q, ...$filters];
        $request->validate(['status' => ['nullable', 'in:'.implode(',', array_keys($filters))], 'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100']]);
        $status = $request->string('status')->toString() ?: 'all';
        $counts = array_map(static function (Closure $filter) use ($query): int {
            $copy = clone $query;
            $filter($copy);

            return $copy->count();
        }, $filters);
        $page = clone $query;
        $filters[$status]($page);
        $paginator = $page->paginate(perPage: $request->integer('per_page', self::PER_PAGE) ?: self::PER_PAGE, page: $request->integer('page', 1) ?: 1);

        /** @var Collection<int, T> $items */
        $items = new Collection($paginator->items());

        return new self($items, ['page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(), 'status' => $status, 'counts' => $counts]);
    }
}
