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
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\RemoteAccessVpn;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpcStatus;
use Modules\Network\Domain\VpnUser;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Remote access VPN (as CloudStack's "Enable VPN" and VPN users): L2TP/IPsec on an isolated network's or a VPC's source
 * NAT address, for the organization's VPN users. Users belong to the organization's own cloud account, so the network
 * or VPC must have been made in it (provider_account). Jobs, settled when read and by platform:networks:sync. A VPN is
 * billed per hour (CloudBill network.remote_access_vpn) while on, when Cloud services → Remote access VPN is priced.
 */
final class RemoteAccessVpns
{
    public const string SERVICE = 'vpn_remote_access';

    public const int MAX_USERS = 50;

    public function __construct(private Connections $connections, private Ordering $ordering, private BillableResources $billing) {}

    /** What a remote access VPN costs per hour; null: free. */
    public static function price(): ?PriceReference
    {
        $extraId = CloudServiceCharge::query()->where('service_key', self::SERVICE)->where('unit', 'vpn_hour')->value('extra_id');
        $extra = $extraId === null ? null : Extra::query()->whereKey($extraId)->where('is_enabled', true)->first();

        return $extra?->priceReference();
    }

    public static function offered(): bool
    {
        return CloudService::query()->where('key', self::SERVICE)->where('is_enabled', true)->exists();
    }

    public function of(Network|Vpc $owner): ?RemoteAccessVpn
    {
        $vpn = RemoteAccessVpn::query()->where($owner instanceof Vpc ? 'vpc_id' : 'network_id', $owner->id)->whereIn('status', ['creating', 'ready', 'deleting', 'failed'])->latest()->first();

        return $vpn === null ? null : $this->settle($vpn);
    }

    public function enable(Network|Vpc $owner, User $user, ?string $ipRange): RemoteAccessVpn
    {
        if (! self::offered()) {
            throw new ConflictHttpException('Remote access VPN is not offered yet.');
        }
        $usable = $owner instanceof Vpc ? $owner->status === VpcStatus::Ready
            : $owner->kind === 'isolated' && in_array($owner->status, [NetworkStatus::Allocated, NetworkStatus::Implemented], true);
        if (! $usable) {
            throw ValidationException::withMessages(['ip_range' => 'Remote access VPN runs on an isolated network or a VPC that is ready.']);
        }
        if ($owner->provider_project !== null) {
            throw ValidationException::withMessages(['ip_range' => 'This is in its project\'s own cloud project, and VPN users belong to your organization\'s account: remote access VPN isn\'t available on it.']);
        }
        if ($owner->provider_account === null) {
            throw ValidationException::withMessages(['ip_range' => 'This was made before your organization had its own cloud account: VPN users can\'t reach it. Use a network or VPC made since.']);
        }
        $price = self::price();
        if ($price !== null) {
            $profile = BillingProfile::query()->where('organization_id', $owner->organization_id)->firstOrFail();
            $price = $this->ordering->first($profile, [$price]) ?? throw ValidationException::withMessages(['ip_range' => 'Remote access VPN is not offered right now.']);
            $this->ordering->check($profile, [$price], null);
        }
        $cloud = $this->cloud($owner->region_id);
        $ipId = $owner instanceof Vpc ? $cloud->sourceNatIpId(null, $owner->provider_vpc_id) : $cloud->sourceNatIpId((string) $owner->provider_network_id);
        if ($ipId === null) {
            throw ValidationException::withMessages(['ip_range' => 'It has no outbound address yet: start a machine on it first.']);
        }

        return DB::transaction(function () use ($owner, $user, $ipRange, $price, $cloud, $ipId): RemoteAccessVpn {
            ($owner instanceof Vpc ? Vpc::query() : Network::query())->whereKey($owner->id)->lockForUpdate()->first();
            if ($this->of($owner)?->status === 'creating' || $this->of($owner)?->status === 'ready') {
                throw new ConflictHttpException('Remote access VPN is already on.');
            }
            try {
                $job = $cloud->createRemoteAccessVpn($ipId, $ipRange);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['ip_range' => $error->getMessage()]);
            }

            return RemoteAccessVpn::query()->create(['organization_id' => $owner->organization_id, $owner instanceof Vpc ? 'vpc_id' : 'network_id' => $owner->id, 'status' => 'creating',
                'provider_ip_id' => $ipId, 'provider_job_id' => $job->id, 'price_reference' => $price?->toArray(), 'created_by' => $user->id]);
        });
    }

    public function disable(RemoteAccessVpn $vpn): RemoteAccessVpn
    {
        $vpn = $this->settle($vpn);
        if ($vpn->status === 'failed') {
            $vpn->forceFill(['status' => 'deleted', 'removed_at' => now()])->save();

            return $vpn;
        }
        if ($vpn->status !== 'ready') {
            throw new ConflictHttpException("Remote access VPN is {$vpn->status}.");
        }
        try {
            $job = $this->cloud($vpn->regionId())->deleteRemoteAccessVpn($vpn->provider_ip_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $vpn->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $vpn;
    }

    public function settle(RemoteAccessVpn $vpn): RemoteAccessVpn
    {
        $vpn->loadMissing(['network', 'vpc']);
        if ($vpn->provider_job_id !== null && ($job = $this->cloud($vpn->regionId())->job($vpn->provider_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            $failure = $ok ? null : mb_substr((string) $job->error, 0, 500);
            if ($vpn->status === 'creating') {
                $details = $ok ? $this->cloud($vpn->regionId())->remoteAccessVpn($vpn->provider_ip_id) : null;
                $vpn->forceFill($ok ? ['status' => 'ready', 'provider_job_id' => null, 'ready_at' => now(), 'public_ip' => $details['public_ip'] ?? null, 'ip_range' => $details['ip_range'] ?? null,
                    'preshared_key' => $details['preshared_key'] ?? null] : ['status' => 'failed', 'provider_job_id' => null, 'failure_message' => $failure])->save();
            } else {
                $vpn->forceFill($ok ? ['status' => 'deleted', 'provider_job_id' => null, 'removed_at' => now()] : ['status' => 'ready', 'provider_job_id' => null, 'failure_message' => $failure])->save();
            }
        }
        $this->syncBilling($vpn);

        return $vpn;
    }

    public function addUser(Organization $organization, Region $region, string $username, #[\SensitiveParameter] string $password, User $user): VpnUser
    {
        if (! self::offered()) {
            throw new ConflictHttpException('Remote access VPN is not offered yet.');
        }

        return DB::transaction(function () use ($organization, $region, $username, $password, $user): VpnUser {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $live = VpnUser::query()->where('organization_id', $organization->id)->where('region_id', $region->id)->whereIn('status', ['adding', 'active', 'removing'])->get();
            if ($live->contains('username', $username)) {
                throw ValidationException::withMessages(['username' => 'There is already a VPN user with this name in the region.']);
            }
            if ($live->count() >= self::MAX_USERS) {
                throw ValidationException::withMessages(['username' => 'A region has at most '.self::MAX_USERS.' VPN users.']);
            }
            try {
                $job = $this->connections->forOrganization($region->id, self::SERVICE, $organization->id)->addVpnUser($username, $password);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['username' => $error->getMessage()]);
            }

            return VpnUser::query()->create(['organization_id' => $organization->id, 'region_id' => $region->id, 'username' => $username, 'status' => 'adding',
                'provider_job_id' => $job->id, 'created_by' => $user->id]);
        });
    }

    public function removeUser(VpnUser $vpnUser): VpnUser
    {
        $vpnUser = $this->settleUser($vpnUser);
        if ($vpnUser->status === 'failed') {
            $vpnUser->forceFill(['status' => 'removed'])->save();

            return $vpnUser;
        }
        if ($vpnUser->status !== 'active') {
            throw new ConflictHttpException("This VPN user is {$vpnUser->status}.");
        }
        try {
            $job = $this->connections->forOrganization($vpnUser->region_id, self::SERVICE, $vpnUser->organization_id)->removeVpnUser($vpnUser->username);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $vpnUser->forceFill(['status' => 'removing', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $vpnUser;
    }

    public function settleUser(VpnUser $vpnUser): VpnUser
    {
        if ($vpnUser->provider_job_id !== null && ($job = $this->cloud($vpnUser->region_id)->job($vpnUser->provider_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            $vpnUser->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                'status' => $vpnUser->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'removed' : 'active')])->save();
        }

        return $vpnUser;
    }

    public function settleAll(): int
    {
        $vpns = RemoteAccessVpn::query()->where(fn ($q) => $q->whereNotNull('provider_job_id')
            ->orWhere(fn ($b) => $b->whereNotNull('price_reference')->where(fn ($x) => $x->where(fn ($y) => $y->where('status', 'ready')->whereNull('billed_at'))
                ->orWhere(fn ($y) => $y->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at')))))->limit(200)->get();
        $users = VpnUser::query()->whereNotNull('provider_job_id')->limit(200)->get();
        foreach ([...$vpns->all(), ...$users->all()] as $item) {
            try {
                $item instanceof RemoteAccessVpn ? $this->settle($item) : $this->settleUser($item);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $vpns->count() + $users->count();
    }

    private function syncBilling(RemoteAccessVpn $vpn): void
    {
        $reference = $vpn->price_reference;
        if ($reference === null) {
            return;
        }
        try {
            $readyAt = $vpn->ready_at;
            if ($vpn->billed_at === null && $readyAt !== null) {
                $profile = BillingProfile::query()->where('organization_id', $vpn->organization_id)->firstOrFail();
                $on = $vpn->vpc->name ?? $vpn->network->name ?? '';
                $this->billing->register($profile, 'network.remote_access_vpn', $vpn->id, $reference['offering'], "Remote access VPN on {$on}", $readyAt,
                    ['on' => $on, 'public_ip' => (string) $vpn->public_ip], $reference['billing_cycle'], $reference['quantity'] ?? '1');
                $vpn->forceFill(['billed_at' => now()])->save();
            }
            if ($vpn->status === 'deleted' && $vpn->billed_at !== null && $vpn->billing_ended_at === null) {
                $this->billing->terminate('network.remote_access_vpn', $vpn->id, $vpn->removed_at ?? now());
                $vpn->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:networks:sync tries again
        }
    }

    private function cloud(string $regionId): CloudProvider
    {
        return $this->connections->forRegion($regionId, self::SERVICE);
    }
}
