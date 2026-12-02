<?php

declare(strict_types=1);

namespace Modules\Organizations\Http;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Request;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Keeps a member limited to some projects (docs/OPEN_ITEMS.md #7c) to those: lists show only their resources, and a
 * resource elsewhere is "not found" (as for another organization's), so other projects can't be probed.
 */
final class ProjectScope
{
    /**
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function apply(Request $request, Organization $organization, Builder $query, string $column = 'project_id'): Builder
    {
        $ids = Membership::of($request, $organization)->projectIds();
        if ($ids !== null) {
            $query->whereIn($column, $ids);
        }

        return $query;
    }

    /** 404 when the member may not see this project. */
    public static function check(Request $request, Organization $organization, ?string $projectId): void
    {
        if (! Membership::of($request, $organization)->canUseProject($projectId)) {
            throw new NotFoundHttpException;
        }
    }
}
