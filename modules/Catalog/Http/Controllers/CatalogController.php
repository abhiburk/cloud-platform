<?php

declare(strict_types=1);

namespace Modules\Catalog\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Catalog\Application\CustomerCatalog;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class CatalogController
{
    public function __construct(private CustomerCatalog $catalog) {}

    /**
     * Regions, images and sizes this organization can choose, with CloudBill's prices for its billing account
     * (excluding tax; sizes CloudBill can't price are left out). Any member who can see resources.
     */
    public function show(Request $request, Organization $organization): JsonResponse
    {
        if (! Membership::of($request, $organization)->can(Permission::ViewResources)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot see resources.');
        }

        return new JsonResponse(['data' => $this->catalog->for($organization)]);
    }
}
