<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Contracts\VpnCustomerGateway as CustomerGatewaySpec;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpcStatus;
use Modules\Network\Domain\VpnConnection;
use Modules\Network\Domain\VpnCustomerGateway;
use Modules\Network\Domain\VpnGateway;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Site-to-site VPN (as CloudStack's VPC → VPN gateway, VPN connections, and VPN customer gateways): a VPC gets one
 * VPN gateway on its public address; customer gateways describe the other side; a connection joins the two. All are
 * jobs, settled when read and by platform:networks:sync. A connection is billed per hour (CloudBill
 * `network.vpn_connection`) from creation to deletion when the tenant prices it (Cloud services → Site-to-site VPN).
 */
final class Vpns
{
    public const string SERVICE = 'vpn_site_to_site';

    public const int MAX_CUSTOMER_GATEWAYS = 20;

    public function __construct(private Connections $connections, private Ordering $ordering, private BillableResources $billing) {}

    /** What a connection costs per hour (Cloud services → Site-to-site VPN); null: free. */
    public static function connectionPrice(): ?PriceReference
    {
        $extraId = CloudServiceCharge::query()->where('service_key', self::SERVICE)->where('unit', 'connection_hour')->value('extra_id');
        $extra = $extraId === null ? null : Extra::query()->whereKey($extraId)->where('is_enabled', true)->first();

        return $extra?->priceReference();
    }

    public static function offered(): bool
    {
        return CloudService::query()->where('key', self::SERVICE)->where('is_enabled', true)->exists();
    }

    public function gatewayOf(Vpc $vpc): ?VpnGateway
    {
        $gateway = VpnGateway::query()->where('vpc_id', $vpc->id)->whereIn('status', ['creating', 'ready', 'deleting', 'failed'])->latest()->first();

        return $gateway === null ? null : $this->settleGateway($gateway);
    }

    public function enableGateway(Vpc $vpc): VpnGateway
    {
        $this->offeredOrRefuse();
        if ($vpc->status !== VpcStatus::Ready) {
            throw new ConflictHttpException('The VPC is not ready yet.');
        }

        return DB::transaction(function () use ($vpc): VpnGateway {
            Vpc::query()->whereKey($vpc->id)->lockForUpdate()->first();
            if (VpnGateway::query()->where('vpc_id', $vpc->id)->whereIn('status', ['creating', 'ready', 'deleting'])->exists()) {
                throw new ConflictHttpException('The VPC already has a VPN gateway.');
            }
            try {
                $job = $this->cloud($vpc->region_id)->createVpnGateway($vpc->provider_vpc_id);
            } catch (ProviderError $error) {
                throw new ConflictHttpException($error->getMessage());
            }

            return VpnGateway::query()->create(['organization_id' => $vpc->organization_id, 'vpc_id' => $vpc->id, 'status' => 'creating',
                'provider_gateway_id' => $job->resourceId ?: null, 'provider_job_id' => $job->id]);
        });
    }

    public function deleteGateway(VpnGateway $gateway): VpnGateway
    {
        $gateway = $this->settleGateway($gateway);
        if ($gateway->status === 'failed') {
            $gateway->forceFill(['status' => 'deleted'])->save();

            return $gateway;
        }
        if ($gateway->status !== 'ready') {
            throw new ConflictHttpException("The VPN gateway is {$gateway->status}.");
        }
        if (VpnConnection::query()->where('vpn_gateway_id', $gateway->id)->whereNotIn('status', ['deleted', 'failed'])->exists()) {
            throw new ConflictHttpException('Delete its VPN connections first.');
        }
        try {
            $job = $this->cloud($gateway->vpc->region_id)->deleteVpnGateway((string) $gateway->provider_gateway_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $gateway->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $gateway;
    }

    /**
     * @param  array{name: string, gateway: string, cidrs: list<string>, preshared_key: string, ike_policy: string, esp_policy: string, ike_lifetime: int, esp_lifetime: int, dead_peer_detection: bool, ike_version: 'ike'|'ikev1'|'ikev2', force_encapsulation: bool, split_connections: bool}  $input
     */
    public function createCustomerGateway(Organization $organization, Region $region, array $input, User $user): VpnCustomerGateway
    {
        $this->offeredOrRefuse();

        return DB::transaction(function () use ($organization, $region, $input, $user): VpnCustomerGateway {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $live = VpnCustomerGateway::query()->where('organization_id', $organization->id)->whereNotIn('status', ['deleted', 'failed'])->get();
            if ($live->count() >= self::MAX_CUSTOMER_GATEWAYS) {
                throw ValidationException::withMessages(['name' => 'An organization has at most '.self::MAX_CUSTOMER_GATEWAYS.' customer gateways.']);
            }
            if ($live->contains(fn (VpnCustomerGateway $g): bool => $g->name === $input['name'] && $g->region_id === $region->id)) {
                throw ValidationException::withMessages(['name' => 'There is already a customer gateway with this name in the region.']);
            }
            try {
                $job = $this->connections->forOrganization($region->id, self::SERVICE, $organization->id)->createVpnCustomerGateway(self::spec($organization->id, $input));
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['gateway' => $error->getMessage()]);
            }

            return VpnCustomerGateway::query()->create([...$input, 'organization_id' => $organization->id, 'region_id' => $region->id, 'status' => 'creating',
                'provider_customer_gateway_id' => $job->resourceId ?: null, 'provider_job_id' => $job->id, 'created_by' => $user->id]);
        });
    }

    /**
     * Changes the other side's details; the pre-shared key stays unless a new one is given. Its connections pick the
     * change up when reset.
     *
     * @param  array{name: string, gateway: string, cidrs: list<string>, preshared_key: string|null, ike_policy: string, esp_policy: string, ike_lifetime: int, esp_lifetime: int, dead_peer_detection: bool, ike_version: 'ike'|'ikev1'|'ikev2', force_encapsulation: bool, split_connections: bool}  $input
     */
    public function updateCustomerGateway(VpnCustomerGateway $gateway, array $input): VpnCustomerGateway
    {
        $gateway = $this->settleCustomerGateway($gateway);
        if ($gateway->status !== 'ready') {
            throw new ConflictHttpException("The customer gateway is {$gateway->status}.");
        }
        if (VpnCustomerGateway::query()->where('organization_id', $gateway->organization_id)->where('region_id', $gateway->region_id)->where('name', $input['name'])
            ->whereKeyNot($gateway->id)->whereNotIn('status', ['deleted', 'failed'])->exists()) {
            throw ValidationException::withMessages(['name' => 'There is already a customer gateway with this name in the region.']);
        }
        $input = [...$input, 'preshared_key' => $input['preshared_key'] ?? $gateway->preshared_key];
        try {
            $job = $this->cloud($gateway->region_id)->updateVpnCustomerGateway((string) $gateway->provider_customer_gateway_id, self::spec($gateway->organization_id, $input));
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['gateway' => $error->getMessage()]);
        }
        $gateway->forceFill([...$input, 'status' => 'updating', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $gateway;
    }

    /**
     * The customer gateway as CloudStack takes it (its name made unique to the organization in the shared account).
     *
     * @param  array{name: string, gateway: string, cidrs: list<string>, preshared_key: string, ike_policy: string, esp_policy: string, ike_lifetime: int, esp_lifetime: int, dead_peer_detection: bool, ike_version: string, force_encapsulation: bool, split_connections: bool}  $input
     */
    private static function spec(string $organizationId, array $input): CustomerGatewaySpec
    {
        return new CustomerGatewaySpec("{$input['name']}-".substr($organizationId, -6), $input['gateway'], $input['cidrs'], $input['preshared_key'], $input['ike_policy'], $input['esp_policy'],
            $input['ike_lifetime'], $input['esp_lifetime'], $input['dead_peer_detection'], $input['ike_version'], $input['force_encapsulation'], $input['split_connections']);
    }

    public function deleteCustomerGateway(VpnCustomerGateway $gateway): VpnCustomerGateway
    {
        $gateway = $this->settleCustomerGateway($gateway);
        if ($gateway->status === 'failed') {
            $gateway->forceFill(['status' => 'deleted'])->save();

            return $gateway;
        }
        if ($gateway->status !== 'ready') {
            throw new ConflictHttpException("The customer gateway is {$gateway->status}.");
        }
        if (VpnConnection::query()->where('customer_gateway_id', $gateway->id)->whereNotIn('status', ['deleted', 'failed'])->exists()) {
            throw new ConflictHttpException('Delete its VPN connections first.');
        }
        try {
            $job = $this->cloud($gateway->region_id)->deleteVpnCustomerGateway((string) $gateway->provider_customer_gateway_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $gateway->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $gateway;
    }

    public function connect(Vpc $vpc, string $customerGatewayId, bool $passive, User $user): VpnConnection
    {
        $this->offeredOrRefuse();
        if ($vpc->provider_project !== null) {
            throw ValidationException::withMessages(['customer_gateway_id' => 'This VPC is in its project\'s own cloud project, and customer gateways belong to your organization\'s account: CloudStack can\'t connect them.']);
        }
        if ($vpc->provider_account === null) {
            throw ValidationException::withMessages(['customer_gateway_id' => 'This VPC was made before your organization had its own cloud account: CloudStack only connects a gateway to customer gateways of the same account. Use a VPC made since.']);
        }
        $gateway = $this->gatewayOf($vpc);
        if ($gateway?->status !== 'ready') {
            throw ValidationException::withMessages(['customer_gateway_id' => 'Turn on the VPC\'s VPN gateway first.']);
        }
        $customer = VpnCustomerGateway::query()->where('organization_id', $vpc->organization_id)->find($customerGatewayId);
        $customer = $customer === null ? null : $this->settleCustomerGateway($customer);
        if ($customer === null || $customer->status !== 'ready' || $customer->region_id !== $vpc->region_id) {
            throw ValidationException::withMessages(['customer_gateway_id' => 'Choose a ready customer gateway in the VPC\'s region.']);
        }
        $price = self::connectionPrice();
        if ($price !== null) {
            $profile = BillingProfile::query()->where('organization_id', $vpc->organization_id)->firstOrFail();
            $price = $this->ordering->first($profile, [$price]) ?? throw ValidationException::withMessages(['customer_gateway_id' => 'VPN connections are not offered right now.']);
            $this->ordering->check($profile, [$price], null);
        }

        return DB::transaction(function () use ($vpc, $gateway, $customer, $passive, $user, $price): VpnConnection {
            Vpc::query()->whereKey($vpc->id)->lockForUpdate()->first();
            if (VpnConnection::query()->where('vpn_gateway_id', $gateway->id)->where('customer_gateway_id', $customer->id)->whereNotIn('status', ['deleted', 'failed'])->exists()) {
                throw ValidationException::withMessages(['customer_gateway_id' => "The VPC is already connected to {$customer->name}."]);
            }
            try {
                $job = $this->cloud($vpc->region_id)->createVpnConnection((string) $gateway->provider_gateway_id, (string) $customer->provider_customer_gateway_id, $passive);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['customer_gateway_id' => $error->getMessage()]);
            }

            return VpnConnection::query()->create(['organization_id' => $vpc->organization_id, 'vpc_id' => $vpc->id, 'vpn_gateway_id' => $gateway->id, 'customer_gateway_id' => $customer->id,
                'passive' => $passive, 'status' => 'creating', 'provider_connection_id' => $job->resourceId ?: null, 'provider_job_id' => $job->id,
                'price_reference' => $price?->toArray(), 'created_by' => $user->id]);
        });
    }

    public function reset(VpnConnection $connection): VpnConnection
    {
        $connection = $this->settleConnection($connection);
        if (! in_array($connection->status, ['pending', 'connected', 'disconnected', 'error'], true)) {
            throw new ConflictHttpException("The connection is {$connection->status}.");
        }
        try {
            $job = $this->cloud($connection->vpc->region_id)->resetVpnConnection((string) $connection->provider_connection_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $connection->forceFill(['status' => 'resetting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $connection;
    }

    public function delete(VpnConnection $connection): VpnConnection
    {
        $connection = $this->settleConnection($connection);
        if (! in_array($connection->status, ['pending', 'connected', 'disconnected', 'error'], true)) {
            throw new ConflictHttpException("The connection is {$connection->status}.");
        }
        try {
            $job = $this->cloud($connection->vpc->region_id)->deleteVpnConnection((string) $connection->provider_connection_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $connection->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $connection;
    }

    public function settleGateway(VpnGateway $gateway): VpnGateway
    {
        $gateway->loadMissing('vpc');
        if ($gateway->provider_job_id === null || ! ($job = $this->cloud($gateway->vpc->region_id)->job($gateway->provider_job_id))->isFinished()) {
            return $gateway;
        }
        $ok = $job->status === 'succeeded';
        $failure = $ok ? null : mb_substr((string) $job->error, 0, 500);
        if ($gateway->status === 'creating') {
            $id = $gateway->provider_gateway_id ?? $job->resourceId;
            $gateway->forceFill($ok ? ['status' => 'ready', 'provider_job_id' => null, 'provider_gateway_id' => $id, 'public_ip' => $id === null ? null : $this->cloud($gateway->vpc->region_id)->vpnGatewayAddress($id)]
                : ['status' => 'failed', 'provider_job_id' => null, 'failure_message' => $failure])->save();
        } else {
            $gateway->forceFill($ok ? ['status' => 'deleted', 'provider_job_id' => null] : ['status' => 'ready', 'provider_job_id' => null, 'failure_message' => $failure])->save();
        }

        return $gateway;
    }

    public function settleCustomerGateway(VpnCustomerGateway $gateway): VpnCustomerGateway
    {
        if ($gateway->provider_job_id === null || ! ($job = $this->cloud($gateway->region_id)->job($gateway->provider_job_id))->isFinished()) {
            return $gateway;
        }
        $ok = $job->status === 'succeeded';
        $failure = $ok ? null : mb_substr((string) $job->error, 0, 500);
        $gateway->forceFill(match ($gateway->status) {
            'updating' => ['status' => 'ready', 'provider_job_id' => null, 'failure_message' => $failure],
            'creating' => $ok ? ['status' => 'ready', 'provider_job_id' => null, 'provider_customer_gateway_id' => $gateway->provider_customer_gateway_id ?? $job->resourceId]
                : ['status' => 'failed', 'provider_job_id' => null, 'failure_message' => $failure],
            default => $ok ? ['status' => 'deleted', 'provider_job_id' => null] : ['status' => 'ready', 'provider_job_id' => null, 'failure_message' => $failure],
        })->save();

        return $gateway;
    }

    /** Moves the connection's job along, reads its tunnel's state, and bills it. */
    public function settleConnection(VpnConnection $connection): VpnConnection
    {
        $connection->loadMissing('vpc');
        $cloud = $this->cloud($connection->vpc->region_id);
        if ($connection->provider_job_id !== null && ($job = $cloud->job($connection->provider_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            $failure = $ok ? null : mb_substr((string) $job->error, 0, 500);
            $connection->forceFill(match ($connection->status) {
                'creating' => $ok ? ['status' => 'pending', 'provider_job_id' => null, 'provider_connection_id' => $connection->provider_connection_id ?? $job->resourceId]
                    : ['status' => 'failed', 'provider_job_id' => null, 'failure_message' => $failure],
                'deleting' => $ok ? ['status' => 'deleted', 'provider_job_id' => null, 'removed_at' => now()] : ['status' => 'error', 'provider_job_id' => null, 'failure_message' => $failure],
                default => ['status' => 'pending', 'provider_job_id' => null, 'failure_message' => $failure],   // reset
            })->save();
        }
        if (in_array($connection->status, ['pending', 'connected', 'disconnected', 'error'], true) && $connection->provider_job_id === null && $connection->provider_connection_id !== null) {
            $state = $cloud->vpnConnectionState($connection->provider_connection_id);
            $status = match ($state) {
                'Connected' => 'connected', 'Disconnected' => 'disconnected', 'Error' => 'error', null => 'deleted', default => 'pending',
            };
            if ($status !== $connection->status) {
                $connection->forceFill(['status' => $status, ...($status === 'deleted' ? ['removed_at' => now()] : [])])->save();
            }
        }
        $this->syncBilling($connection);

        return $connection;
    }

    public function settleAll(): int
    {
        $gateways = VpnGateway::query()->whereNotNull('provider_job_id')->limit(200)->get();
        $customers = VpnCustomerGateway::query()->whereNotNull('provider_job_id')->limit(200)->get();
        $connections = VpnConnection::query()->where(fn ($q) => $q->whereNotIn('status', ['deleted', 'failed'])
            ->orWhere(fn ($b) => $b->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at')))->limit(500)->get();
        foreach ([...$gateways->all(), ...$customers->all(), ...$connections->all()] as $item) {
            try {
                match (true) {
                    $item instanceof VpnGateway => $this->settleGateway($item),
                    $item instanceof VpnCustomerGateway => $this->settleCustomerGateway($item),
                    default => $this->settleConnection($item),
                };
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $gateways->count() + $customers->count() + $connections->count();
    }

    private function syncBilling(VpnConnection $connection): void
    {
        $reference = $connection->price_reference;
        if ($reference === null) {
            return;
        }
        try {
            if ($connection->billed_at === null && $connection->status !== 'creating' && $connection->status !== 'failed') {
                $connection->loadMissing(['vpc', 'customerGateway']);
                $profile = BillingProfile::query()->where('organization_id', $connection->organization_id)->firstOrFail();
                $this->billing->register($profile, 'network.vpn_connection', $connection->id, $reference['offering'], "VPN {$connection->vpc->name} ↔ {$connection->customerGateway->name}",
                    $connection->created_at, ['vpc' => $connection->vpc->name, 'customer_gateway' => $connection->customerGateway->name, 'project_id' => $connection->vpc->project_id],
                    $reference['billing_cycle'], $reference['quantity'] ?? '1');
                $connection->forceFill(['billed_at' => now()])->save();
            }
            if ($connection->status === 'deleted' && $connection->billed_at !== null && $connection->billing_ended_at === null) {
                $this->billing->terminate('network.vpn_connection', $connection->id, $connection->removed_at ?? now());
                $connection->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:networks:sync tries again
        }
    }

    private function offeredOrRefuse(): void
    {
        if (! self::offered()) {
            throw new ConflictHttpException('Site-to-site VPN is not offered yet.');
        }
    }

    private function cloud(string $regionId): CloudProvider
    {
        return $this->connections->forRegion($regionId, self::SERVICE);
    }
}
