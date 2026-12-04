<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Network\Application\PrivateGateways;
use Modules\Network\Domain\NetworkAclList;
use Modules\Network\Domain\PrivateGateway;
use Modules\Network\Domain\StaticRoute;
use Modules\Network\Domain\Vpc;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A VPC's private gateways and their static routes (docs/NETWORKING.md). */
final class PrivateGatewayController
{
    public function __construct(private PrivateGateways $gateways) {}

    public function index(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->vpc($request, $organization, $vpc);
        $list = PrivateGateway::query()->with(['vpc', 'network'])->where('vpc_id', $found->id)->where('status', '!=', 'deleted')
            ->where(fn ($q) => $q->where('status', '!=', 'failed')->orWhere('updated_at', '>', now()->subDay()))->orderBy('created_at')->get()
            ->map(fn (PrivateGateway $g): PrivateGateway => $this->gateways->settle($g))->filter(fn (PrivateGateway $g): bool => $g->status !== 'deleted');

        return new JsonResponse(['data' => array_values($list->map(self::json(...))->all())]);
    }

    public function store(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            /** One of the organization's L2 or isolated networks in the VPC's region, outside any VPC. */
            'network_id' => ['required', 'uuid'],
            /** The VPC's address on that network. */
            'ip_address' => ['required', 'ip', 'ipv4'],
            /** The router on that network the VPC sends routed traffic to. */
            'gateway' => ['required', 'ip', 'ipv4'],
            'netmask' => ['required', 'ip', 'ipv4'],
            /** Hide the VPC's addresses behind the gateway's address. */
            'source_nat' => ['sometimes', 'boolean'],
            /** One of the VPC's ACL lists for traffic through the gateway; default_allow when left out. */
            'acl_list_id' => ['nullable', 'uuid'],
        ]);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $gateway = $this->gateways->create($this->vpc($request, $organization, $vpc), ['network_id' => $request->string('network_id')->toString(),
            'ip_address' => $request->string('ip_address')->toString(), 'gateway' => $request->string('gateway')->toString(), 'netmask' => $request->string('netmask')->toString(),
            'source_nat' => $request->boolean('source_nat'), 'acl_list_id' => $request->filled('acl_list_id') ? $request->string('acl_list_id')->toString() : null], $user);

        return new JsonResponse(['data' => self::json($gateway->load(['vpc', 'network']))], 201);
    }

    public function destroy(Request $request, Organization $organization, string $privateGateway): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->gateways->delete($this->find($request, $organization, $privateGateway)))]);
    }

    public function storeRoute(Request $request, Organization $organization, string $privateGateway): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['cidr' => ['required', 'string', 'max:18']]);
        $route = $this->gateways->addRoute($this->find($request, $organization, $privateGateway), $request->string('cidr')->trim()->toString());

        return new JsonResponse(['data' => self::route($route)], 201);
    }

    public function destroyRoute(Request $request, Organization $organization, string $staticRoute): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $route = StaticRoute::query()->with('privateGateway.vpc')->where('organization_id', $organization->id)->find($staticRoute) ?? throw new NotFoundHttpException;
        $this->vpc($request, $organization, $route->privateGateway->vpc_id);

        return new JsonResponse(['data' => self::route($this->gateways->deleteRoute($route))]);
    }

    /** @return array<string, mixed> */
    private static function json(PrivateGateway $g): array
    {
        $g->loadMissing('network');
        $routes = StaticRoute::query()->where('private_gateway_id', $g->id)->where('status', '!=', 'deleted')->orderBy('created_at')->get();

        return ['object' => 'private_gateway', 'id' => $g->id, 'network' => ['id' => $g->network->id, 'name' => $g->network->name, 'kind' => $g->network->kind],
            'ip_address' => $g->ip_address, 'gateway' => $g->gateway, 'netmask' => $g->netmask, 'source_nat' => $g->source_nat,
            'acl_list' => $g->acl_list_id === null ? null : ['id' => $g->acl_list_id, 'name' => NetworkAclList::query()->whereKey($g->acl_list_id)->value('name')],
            'status' => $g->status, 'busy' => $g->provider_job_id !== null || $routes->contains(fn (StaticRoute $r): bool => in_array($r->status, ['adding', 'deleting'], true)),
            'failure_message' => $g->failure_message, 'routes' => array_values($routes->map(self::route(...))->all()), 'created_at' => $g->created_at->toIso8601ZuluString()];
    }

    /** @return array<string, mixed> */
    private static function route(StaticRoute $r): array
    {
        return ['object' => 'static_route', 'id' => $r->id, 'cidr' => $r->cidr, 'status' => $r->status, 'busy' => in_array($r->status, ['adding', 'deleting'], true), 'failure_message' => $r->failure_message];
    }

    private function find(Request $request, Organization $organization, string $id): PrivateGateway
    {
        $gateway = PrivateGateway::query()->with(['vpc', 'network'])->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $this->vpc($request, $organization, $gateway->vpc_id);

        return $gateway;
    }

    private function vpc(Request $request, Organization $organization, string $id): Vpc
    {
        $vpc = Vpc::query()->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($vpc->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $vpc;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
