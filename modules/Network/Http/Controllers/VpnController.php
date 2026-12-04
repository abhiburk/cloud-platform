<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Region;
use Modules\Network\Application\Vpns;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpnConnection;
use Modules\Network\Domain\VpnCustomerGateway;
use Modules\Network\Domain\VpnGateway;
use Modules\Network\Http\Requests\VpnCustomerGatewayRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Site-to-site VPN (docs/NETWORKING.md): a VPC's VPN gateway and connections, and the organization's customer gateways. */
final class VpnController
{
    public function __construct(private Vpns $vpns) {}

    /** A VPC's VPN: its gateway, its connections, the customer gateways of its region, and what a connection costs. */
    public function show(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->vpc($request, $organization, $vpc);
        $connections = VpnConnection::query()->with(['customerGateway', 'vpc'])->where('vpc_id', $found->id)->where(fn ($q) => $q->where('status', '!=', 'deleted')
            ->where(fn ($f) => $f->where('status', '!=', 'failed')->orWhere('updated_at', '>', now()->subDay())))->orderBy('created_at')->get()
            ->map(fn (VpnConnection $c): VpnConnection => $this->vpns->settleConnection($c))->filter(fn (VpnConnection $c): bool => $c->status !== 'deleted');
        $customers = $this->customers($organization, $found->region_id);
        $gateway = $this->vpns->gatewayOf($found);
        $price = Vpns::connectionPrice();
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $quote = null;
        if ($price !== null && $profile !== null) {
            try {
                $quote = app(Prices::class)->quote($profile, ['c' => $price])['c'] ?? null;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return new JsonResponse(['data' => ['object' => 'vpc_vpn', 'offered' => Vpns::offered(),
            'gateway' => $gateway === null || $gateway->status === 'deleted' ? null : self::gateway($gateway),
            'connections' => array_values($connections->map(self::connection(...))->all()),
            'customer_gateways' => array_values($customers->map(self::customer(...))->all()),
            /** per connection-hour; null with billed false: free */
            'connection_price' => $quote, 'connections_billed' => $price !== null]]);
    }

    public function enableGateway(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::gateway($this->vpns->enableGateway($this->vpc($request, $organization, $vpc)))], 201);
    }

    public function deleteGateway(Request $request, Organization $organization, string $vpnGateway): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $gateway = VpnGateway::query()->with('vpc')->where('organization_id', $organization->id)->find($vpnGateway) ?? throw new NotFoundHttpException;
        $this->vpc($request, $organization, $gateway->vpc_id);

        return new JsonResponse(['data' => self::gateway($this->vpns->deleteGateway($gateway))]);
    }

    /** The organization's customer gateways, of one region when region_id is given. */
    public function customerGateways(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['region_id' => ['nullable', 'uuid']]);

        return new JsonResponse(['data' => array_values($this->customers($organization, $request->filled('region_id') ? $request->string('region_id')->toString() : null)->map(self::customer(...))->all())]);
    }

    public function storeCustomerGateway(VpnCustomerGatewayRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $region = Region::query()->offered()->find($request->string('region_id')->toString()) ?? throw new NotFoundHttpException('Choose one of the offered regions.');

        return new JsonResponse(['data' => self::customer($this->vpns->createCustomerGateway($organization, $region, [...$request->gateway(), 'preshared_key' => $request->string('preshared_key')->toString()], $user))], 201);
    }

    /** Change a customer gateway; send preshared_key only to change it. */
    public function updateCustomerGateway(VpnCustomerGatewayRequest $request, Organization $organization, string $customerGateway): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $gateway = VpnCustomerGateway::query()->where('organization_id', $organization->id)->find($customerGateway) ?? throw new NotFoundHttpException;

        return new JsonResponse(['data' => self::customer($this->vpns->updateCustomerGateway($gateway, $request->gateway()))]);
    }

    /** The organization's site-to-site VPN across its VPCs (the Network → Site-to-site VPN page): each VPN gateway with its connections. */
    public function overview(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $allowed = Membership::of($request, $organization)->projectIds();
        $vpcs = Vpc::query()->with('region')->where('organization_id', $organization->id)->where('status', '!=', 'deleted')
            ->when($allowed !== null, fn ($q) => $q->whereIn('project_id', $allowed ?? []))->orderBy('name')->get();
        $rows = [];
        foreach ($vpcs as $vpc) {
            $gateway = $this->vpns->gatewayOf($vpc);
            $connections = VpnConnection::query()->with(['customerGateway', 'vpc'])->where('vpc_id', $vpc->id)->whereNotIn('status', ['deleted', 'failed'])->orderBy('created_at')->get()
                ->map(fn (VpnConnection $c): VpnConnection => $this->vpns->settleConnection($c))->filter(fn (VpnConnection $c): bool => $c->status !== 'deleted');
            if (($gateway === null || $gateway->status === 'deleted') && $connections->isEmpty()) {
                continue;
            }
            $rows[] = ['vpc' => ['id' => $vpc->id, 'name' => $vpc->name, 'region' => ['name' => $vpc->region->name, 'country_code' => $vpc->region->country_code]],
                'gateway' => $gateway === null || $gateway->status === 'deleted' ? null : self::gateway($gateway), 'connections' => array_values($connections->map(self::connection(...))->all())];
        }

        return new JsonResponse(['data' => $rows, 'meta' => ['offered' => Vpns::offered(), 'vpcs' => array_values($vpcs->filter(fn (Vpc $v): bool => $v->status->value === 'ready')
            ->map(fn (Vpc $v): array => ['id' => $v->id, 'name' => $v->name])->all())]]);
    }

    public function deleteCustomerGateway(Request $request, Organization $organization, string $customerGateway): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $gateway = VpnCustomerGateway::query()->where('organization_id', $organization->id)->find($customerGateway) ?? throw new NotFoundHttpException;

        return new JsonResponse(['data' => self::customer($this->vpns->deleteCustomerGateway($gateway))]);
    }

    public function connect(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['customer_gateway_id' => ['required', 'uuid'], 'passive' => ['sometimes', 'boolean']]);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $connection = $this->vpns->connect($this->vpc($request, $organization, $vpc), $request->string('customer_gateway_id')->toString(), $request->boolean('passive'), $user);

        return new JsonResponse(['data' => self::connection($connection->load(['customerGateway', 'vpc']))], 201);
    }

    public function reset(Request $request, Organization $organization, string $vpnConnection): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::connection($this->vpns->reset($this->connectionOf($request, $organization, $vpnConnection)))]);
    }

    public function disconnect(Request $request, Organization $organization, string $vpnConnection): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::connection($this->vpns->delete($this->connectionOf($request, $organization, $vpnConnection)))]);
    }

    /** @return Collection<int, VpnCustomerGateway> */
    private function customers(Organization $organization, ?string $regionId): Collection
    {
        return VpnCustomerGateway::query()->where('organization_id', $organization->id)->when($regionId !== null, fn ($q) => $q->where('region_id', $regionId))
            ->where('status', '!=', 'deleted')->orderBy('name')->get()->map(fn (VpnCustomerGateway $g): VpnCustomerGateway => $this->vpns->settleCustomerGateway($g))
            ->filter(fn (VpnCustomerGateway $g): bool => $g->status !== 'deleted')->values();
    }

    /** @return array<string, mixed> */
    private static function gateway(VpnGateway $g): array
    {
        return ['object' => 'vpn_gateway', 'id' => $g->id, 'status' => $g->status, 'busy' => $g->provider_job_id !== null, 'public_ip' => $g->public_ip, 'failure_message' => $g->failure_message,
            'created_at' => $g->created_at->toIso8601ZuluString()];
    }

    /** @return array<string, mixed> The pre-shared key is never sent back. */
    private static function customer(VpnCustomerGateway $g): array
    {
        return ['object' => 'vpn_customer_gateway', 'id' => $g->id, 'region_id' => $g->region_id, 'name' => $g->name, 'gateway' => $g->gateway, 'cidrs' => $g->cidrs,
            'ike_policy' => $g->ike_policy, 'esp_policy' => $g->esp_policy, 'ike_lifetime' => $g->ike_lifetime, 'esp_lifetime' => $g->esp_lifetime,
            'dead_peer_detection' => $g->dead_peer_detection, 'ike_version' => $g->ike_version, 'force_encapsulation' => $g->force_encapsulation, 'split_connections' => $g->split_connections, 'status' => $g->status, 'busy' => $g->provider_job_id !== null, 'failure_message' => $g->failure_message];
    }

    /** @return array<string, mixed> */
    private static function connection(VpnConnection $c): array
    {
        return ['object' => 'vpn_connection', 'id' => $c->id, 'vpc' => ['id' => $c->vpc->id, 'name' => $c->vpc->name], 'status' => $c->status, 'busy' => $c->provider_job_id !== null, 'passive' => $c->passive, 'failure_message' => $c->failure_message,
            'customer_gateway' => ['id' => $c->customerGateway->id, 'name' => $c->customerGateway->name, 'gateway' => $c->customerGateway->gateway, 'cidrs' => $c->customerGateway->cidrs],
            'billed' => $c->price_reference !== null, 'created_at' => $c->created_at->toIso8601ZuluString()];
    }

    private function connectionOf(Request $request, Organization $organization, string $id): VpnConnection
    {
        $connection = VpnConnection::query()->with(['vpc', 'customerGateway'])->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $this->vpc($request, $organization, $connection->vpc_id);

        return $connection;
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
