<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Cidr;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkAclList;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\PrivateGateway;
use Modules\Network\Domain\StaticRoute;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpcStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * VPC private gateways (as CloudStack's VPC → Private gateways): the VPC gets an address on another network of the
 * organization (an L2 or isolated network of its region, outside any VPC), and static routes send chosen ranges
 * through it, e.g. to an office reached over that network. Jobs, settled when read and by platform:networks:sync. Free.
 */
final class PrivateGateways
{
    public const int MAX_ROUTES = 50;

    public function __construct(private Connections $connections) {}

    /**
     * @param  array{network_id: string, ip_address: string, gateway: string, netmask: string, source_nat: bool, acl_list_id: string|null}  $input
     */
    public function create(Vpc $vpc, array $input, User $user): PrivateGateway
    {
        if ($vpc->status !== VpcStatus::Ready) {
            throw new ConflictHttpException('The VPC is not ready yet.');
        }
        $network = Network::query()->where('organization_id', $vpc->organization_id)->where('region_id', $vpc->region_id)->whereNull('vpc_id')
            ->whereIn('kind', ['l2', 'isolated'])->whereIn('status', [NetworkStatus::Allocated, NetworkStatus::Implemented])->find($input['network_id'])
            ?? throw ValidationException::withMessages(['network_id' => 'Choose one of your L2 or isolated networks in the VPC\'s region.']);
        [$ip, $gateway, $mask] = [ip2long($input['ip_address']), ip2long($input['gateway']), ip2long($input['netmask'])];
        $hostBits = $mask === false ? 1 : ~$mask & 0xFFFFFFFF;   // a netmask is ones then zeros: its host part + 1 is a power of two
        if ($ip === false || $gateway === false || $mask === false || ($hostBits & ($hostBits + 1)) !== 0 || $hostBits === 0xFFFFFFFF) {
            throw ValidationException::withMessages(['netmask' => 'Use a netmask like 255.255.255.0.']);
        }
        if (($ip & $mask) !== ($gateway & $mask) || $ip === $gateway) {
            throw ValidationException::withMessages(['ip_address' => 'The address and the gateway must differ and be in the same subnet.']);
        }
        if ($network->cidr !== null && ($range = Cidr::parse($network->cidr)) !== null && ($ip & ((-1 << (32 - $range[1])) & 0xFFFFFFFF)) !== $range[0]) {
            throw ValidationException::withMessages(['ip_address' => "Use an address inside {$network->name}'s range {$network->cidr}."]);
        }
        $acl = $input['acl_list_id'] === null ? null : NetworkAclList::query()->where('vpc_id', $vpc->id)->where('status', 'ready')->find($input['acl_list_id'])
            ?? throw ValidationException::withMessages(['acl_list_id' => 'Choose one of the VPC\'s ready ACL lists.']);

        return DB::transaction(function () use ($vpc, $network, $input, $acl, $user): PrivateGateway {
            Vpc::query()->whereKey($vpc->id)->lockForUpdate()->first();
            if (PrivateGateway::query()->where('network_id', $network->id)->whereIn('status', ['creating', 'ready', 'deleting'])->exists()) {
                throw ValidationException::withMessages(['network_id' => "{$network->name} already has a private gateway."]);
            }
            try {
                $job = $this->cloud($vpc)->createPrivateGateway($vpc->provider_vpc_id, (string) $network->provider_network_id, $input['ip_address'], $input['gateway'], $input['netmask'],
                    $input['source_nat'], $acl?->provider_acl_list_id);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['network_id' => $error->getMessage()]);
            }

            return PrivateGateway::query()->create(['organization_id' => $vpc->organization_id, 'vpc_id' => $vpc->id, 'network_id' => $network->id, 'ip_address' => $input['ip_address'],
                'gateway' => $input['gateway'], 'netmask' => $input['netmask'], 'source_nat' => $input['source_nat'], 'acl_list_id' => $acl?->id, 'status' => 'creating',
                'provider_gateway_id' => $job->resourceId ?: null, 'provider_job_id' => $job->id, 'created_by' => $user->id]);
        });
    }

    public function delete(PrivateGateway $gateway): PrivateGateway
    {
        $gateway = $this->settle($gateway);
        if ($gateway->status === 'failed') {
            $gateway->forceFill(['status' => 'deleted'])->save();

            return $gateway;
        }
        if ($gateway->status !== 'ready') {
            throw new ConflictHttpException("The private gateway is {$gateway->status}.");
        }
        if (StaticRoute::query()->where('private_gateway_id', $gateway->id)->whereIn('status', ['adding', 'active', 'deleting'])->exists()) {
            throw new ConflictHttpException('Delete its static routes first.');
        }
        try {
            $job = $this->cloud($gateway->vpc)->deletePrivateGateway((string) $gateway->provider_gateway_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $gateway->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $gateway;
    }

    public function addRoute(PrivateGateway $gateway, string $cidr): StaticRoute
    {
        $gateway = $this->settle($gateway);
        if ($gateway->status !== 'ready') {
            throw ValidationException::withMessages(['cidr' => 'The private gateway is not ready yet.']);
        }
        if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#D', $cidr, $m) !== 1 || ($base = ip2long($m[1])) === false || (int) $m[2] < 8 || (int) $m[2] > 32) {
            throw ValidationException::withMessages(['cidr' => 'Use an IPv4 range from /8 to /32, like 192.168.50.0/24.']);
        }
        $bits = (int) $m[2];
        $network = $base & ((-1 << (32 - $bits)) & 0xFFFFFFFF);
        $cidr = long2ip($network)."/{$bits}";
        $vpcRange = Cidr::parse($gateway->vpc->cidr);
        if ($vpcRange !== null && Cidr::overlaps($vpcRange, [$network, $bits])) {
            throw ValidationException::withMessages(['cidr' => "It overlaps the VPC's range {$gateway->vpc->cidr}."]);
        }

        return DB::transaction(function () use ($gateway, $cidr): StaticRoute {
            PrivateGateway::query()->whereKey($gateway->id)->lockForUpdate()->first();
            $vpcRoutes = StaticRoute::query()->whereIn('private_gateway_id', PrivateGateway::query()->where('vpc_id', $gateway->vpc_id)->select('id'))->whereIn('status', ['adding', 'active'])->get();
            if ($vpcRoutes->contains('cidr', $cidr)) {
                throw ValidationException::withMessages(['cidr' => "The VPC already routes {$cidr}."]);
            }
            if ($vpcRoutes->where('private_gateway_id', $gateway->id)->count() >= self::MAX_ROUTES) {
                throw ValidationException::withMessages(['cidr' => 'A private gateway has at most '.self::MAX_ROUTES.' static routes.']);
            }
            try {
                $job = $this->cloud($gateway->vpc)->createStaticRoute((string) $gateway->provider_gateway_id, $cidr);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['cidr' => $error->getMessage()]);
            }

            return StaticRoute::query()->create(['organization_id' => $gateway->organization_id, 'private_gateway_id' => $gateway->id, 'cidr' => $cidr, 'status' => 'adding',
                'provider_route_id' => $job->resourceId ?: null, 'provider_job_id' => $job->id]);
        });
    }

    public function deleteRoute(StaticRoute $route): StaticRoute
    {
        $this->settle($route->privateGateway);
        $route->refresh();
        if ($route->status !== 'active') {
            throw new ConflictHttpException("This route is {$route->status}.");
        }
        try {
            $job = $this->cloud($route->privateGateway->vpc)->deleteStaticRoute((string) $route->provider_route_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $route->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $route;
    }

    /** Moves the gateway and its routes along. */
    public function settle(PrivateGateway $gateway): PrivateGateway
    {
        $gateway->loadMissing('vpc');
        $cloud = $this->cloud($gateway->vpc);
        if ($gateway->provider_job_id !== null && ($job = $cloud->job($gateway->provider_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            $failure = $ok ? null : mb_substr((string) $job->error, 0, 500);
            $gateway->forceFill($gateway->status === 'creating'
                ? ($ok ? ['status' => 'ready', 'provider_job_id' => null, 'provider_gateway_id' => $gateway->provider_gateway_id ?? $job->resourceId] : ['status' => 'failed', 'provider_job_id' => null, 'failure_message' => $failure])
                : ($ok ? ['status' => 'deleted', 'provider_job_id' => null] : ['status' => 'ready', 'provider_job_id' => null, 'failure_message' => $failure]))->save();
        }
        foreach (StaticRoute::query()->where('private_gateway_id', $gateway->id)->whereIn('status', ['adding', 'deleting'])->whereNotNull('provider_job_id')->get() as $route) {
            $job = $cloud->job((string) $route->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                $route->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                    'status' => $route->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'deleted' : 'active')])->save();
            }
        }

        return $gateway;
    }

    public function settleAll(): int
    {
        $gateways = PrivateGateway::query()->with('vpc')->where(fn ($q) => $q->whereNotNull('provider_job_id')
            ->orWhereIn('id', StaticRoute::query()->select('private_gateway_id')->whereIn('status', ['adding', 'deleting'])))->limit(200)->get();
        foreach ($gateways as $gateway) {
            try {
                $this->settle($gateway);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $gateways->count();
    }

    private function cloud(Vpc $vpc): CloudProvider
    {
        return $this->connections->forOwner($vpc->region_id, 'vpc', $vpc->organization_id, $vpc->provider_account, $vpc->provider_project);   // the gateway joins the VPC's account
    }
}
