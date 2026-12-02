<?php

declare(strict_types=1);

namespace Modules\Marketplace\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Marketplace\Application\Apps;
use Modules\Marketplace\Domain\App;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The marketplace: apps on offer, each a ready machine (an image plus a startup script). */
final class MarketplaceController
{
    public function __construct(private Apps $apps) {}

    /**
     * Apps that can be created now (with the images they run on, requirements and ports), in staff's order.
     *
     * @response array{data: list<array{id: string, slug: string, name: string, summary: string, category: string, category_name: string, logo_url: string|null, images: list<string>, requirements: array{vcpus: int|null, memory_mb: int|null, disk_gb: int|null, public_ip: bool}, ports: list<array{port: int, protocol: string, purpose: string}>, install_minutes: int|null}>}
     */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization);

        return new JsonResponse(['data' => $this->apps->catalog()]);
    }

    /** One app, with its description and after-install notes (placeholders still in them). */
    public function show(Request $request, Organization $organization, string $app): JsonResponse
    {
        $this->authorize($request, $organization);
        $found = collect($this->apps->catalog())->firstWhere('slug', $app) ?? throw new NotFoundHttpException;
        $model = App::query()->whereKey((string) $found['id'])->firstOrFail();

        return new JsonResponse(['data' => Apps::json($model, $found['images'], full: true)]);
    }

    private function authorize(Request $request, Organization $organization): void
    {
        if (! Membership::of($request, $organization)->can(Permission::ViewResources)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
