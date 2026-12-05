<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Commitments;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Cidr;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkAclList;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\PrivateGateway;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpcStatus;
use Modules\Network\Domain\VpnGateway;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * VPCs and their tiers (docs/NETWORKING.md, VPCs). A VPC is of a VPC type (its VPC offering in the region, its price);
 * it is billed from when the cloud has its router running, until deleted. Tiers are networks in it, with the region's
 * tier network offering; billed per tier-hour only when the tenant set a price for VPC tiers in Cloud services.
 * Provider jobs settle on the next read (platform:networks:sync); CloudBill calls are retried until they succeed.
 */
final readonly class Vpcs
{
    public function __construct(private Connections $connections, private BillableResources $billing, private Ordering $ordering, private Commitments $commitments, private Quotas $quotas) {}

    /** @param  array{name: string, region_id: string, type_id: string, cidr: string|null, billing_cycle: string, paid_monthly?: bool, project_id: string}  $input */
    public function create(Organization $organization, User $user, array $input): Vpc
    {
        $cycle = BillingCycle::tryFrom($input['billing_cycle']) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose one of the billing options on offer.']);
        $paidMonthly = Commitments::paidMonthly($cycle, $input['paid_monthly'] ?? false);
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered regions.']);
        $type = NetworkOffering::query()->offered()->where('kind', NetworkOffering::VPC)->find($input['type_id']) ?? throw ValidationException::withMessages(['type_id' => 'Choose one of the offered VPC types.']);
        $mapped = $type->offeringIn($region->id) ?? throw ValidationException::withMessages(['type_id' => "{$type->name} is not offered in {$region->name}."]);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $price = $this->ordering->offered($profile, $type->reference($cycle), 'billing_cycle', "{$type->name} is not offered {$cycle->label()}.");
        $paidMonthly ? $this->ordering->checkPaidMonthly($profile, [$price]) : $this->ordering->check($profile, [$price], $cycle->isHourly() ? null : $cycle->unit());

        $vpc = DB::transaction(function () use ($organization, $user, $input, $region, $type, $price, $cycle, $paidMonthly): Vpc {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time per organization
            $this->quotas->check($organization->id, $input['project_id'], $region->id, ['network.vpcs' => 1], 'name');
            $mine = Vpc::query()->where('project_id', $input['project_id'])->whereNotIn('status', ['deleted', 'failed'])->get();
            if ($mine->contains(fn (Vpc $v): bool => $v->name === $input['name'])) {
                throw ValidationException::withMessages(['name' => 'This project already has a VPC with this name.']);
            }
            $cidr = $input['cidr'] ?? self::suggestCidr(array_values(array_map(strval(...), $mine->where('region_id', $region->id)->pluck('cidr')->all())));
            $range = Cidr::parse($cidr) ?? throw ValidationException::withMessages(['cidr' => 'Use a private range (10.x, 172.16–31.x or 192.168.x) from /16 to /24, like 10.10.0.0/16.']);
            if ($range[1] > 24) {
                throw ValidationException::withMessages(['cidr' => 'A VPC needs room for tiers: use /16 to /24.']);
            }

            return Vpc::query()->create(['organization_id' => $organization->id, 'project_id' => $input['project_id'], 'name' => $input['name'], 'region_id' => $region->id, 'type_id' => $type->id,
                'cidr' => long2ip($range[0]).'/'.$range[1], 'billing_cycle' => $cycle->value, 'paid_monthly' => $paidMonthly, 'price_reference' => $price->toArray(),
                'status' => VpcStatus::Creating, 'pending_operation' => 'create', 'provider_vpc_id' => 'pending:'.$user->id.':'.microtime(true), 'created_by' => $user->id]);
        });
        // Made in the cloud after the response: the organization's first one there also makes its cloud account or project.
        Background::run(function () use ($vpc, $region, $mapped): void {
            try {
                $job = $this->connections->forOrganization($region->id, 'vpc', $vpc->organization_id, $vpc->project_id)->createVpc($vpc->name, $region->provider_zone_id, $mapped->offering_id, $vpc->cidr);
                $vpc->forceFill(['provider_vpc_id' => (string) $job->resourceId, 'provider_job_id' => $job->id, 'provider_account' => $this->connections->accountOf($region->id, 'vpc', $vpc->organization_id),
                    'provider_project' => $this->connections->projectOf($region->id, 'vpc', $vpc->project_id)])->save();
            } catch (Throwable $error) {
                $vpc->forceFill(['status' => VpcStatus::Failed, 'pending_operation' => null, 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
            }
        });

        return $vpc;
    }

    /**
     * A tier in a ready VPC: a range inside the VPC's (the next free /24 when not given), with the region's tier
     * network offering. Billed per tier-hour only where the tenant priced VPC tiers.
     *
     * @param  array{name: string, cidr: string|null, gateway?: string|null, netmask?: string|null, acl_list_id?: string|null}  $input
     */
    public function addTier(Vpc $vpc, User $user, array $input): Network
    {
        $vpc = $this->refresh($vpc);
        if ($vpc->status !== VpcStatus::Ready) {
            throw new ConflictHttpException('The VPC is not ready yet.');
        }
        $offering = $this->connections->regionSetting($vpc->region_id, 'vpc', 'tier_network_offering');
        if (! is_string($offering) || $offering === '') {
            throw new ConflictHttpException('Tiers are not available in this region yet: our team has to finish setting it up.');
        }
        $price = self::tierPrice();

        return DB::transaction(function () use ($vpc, $user, $input, $offering, $price): Network {
            Organization::query()->whereKey($vpc->organization_id)->lockForUpdate()->first();
            $this->quotas->check($vpc->organization_id, $vpc->project_id, $vpc->region_id, ['network.networks' => 1], 'name');
            $tiers = Network::query()->where('vpc_id', $vpc->id)->where('status', '!=', 'deleted')->get();
            if (Network::query()->where('project_id', $vpc->project_id)->where('name', $input['name'])->where('status', '!=', 'deleted')->exists()) {
                throw ValidationException::withMessages(['name' => 'This project already has a network with this name.']);
            }
            $gateway = $input['gateway'] ?? null;
            if ($gateway !== null) {
                // CloudStack's way: gateway + netmask make the range; the gateway is a host address of it.
                $mask = ip2long((string) ($input['netmask'] ?? ''));
                $hostBits = $mask === false ? 1 : ~$mask & 0xFFFFFFFF;
                if ($mask === false || ($hostBits & ($hostBits + 1)) !== 0) {
                    throw ValidationException::withMessages(['netmask' => 'Use a netmask like 255.255.255.0.']);
                }
                $bits = 32 - (int) log($hostBits + 1, 2);
                $network = (int) ip2long($gateway) & $mask;
                if ((int) ip2long($gateway) === $network || (int) ip2long($gateway) === ($network | $hostBits)) {
                    throw ValidationException::withMessages(['gateway' => 'The gateway must be a host address, not the range\'s first or last.']);
                }
                $input['cidr'] = long2ip($network)."/{$bits}";
            }
            $cidr = $input['cidr'] ?? self::nextTier($vpc->cidr, array_values(array_map(strval(...), $tiers->pluck('cidr')->all())));
            $range = Cidr::parse((string) $cidr) ?? throw ValidationException::withMessages(['cidr' => 'Use a range inside the VPC, like '.self::nextTier($vpc->cidr, []).'.']);
            $outer = Cidr::parse($vpc->cidr);
            if ($outer === null || $range[1] < $outer[1] || ($range[0] & (-1 << (32 - $outer[1]))) !== $outer[0]) {
                throw ValidationException::withMessages(['cidr' => "The tier must be inside the VPC's {$vpc->cidr}."]);
            }
            foreach ($tiers as $other) {
                if (Cidr::overlaps($range, Cidr::parse((string) $other->cidr))) {
                    throw ValidationException::withMessages(['cidr' => "It overlaps the tier {$other->name} ({$other->cidr})."]);
                }
            }
            $cloud = $this->connections->forOwner($vpc->region_id, 'vpc', $vpc->organization_id, $vpc->provider_account, $vpc->provider_project);   // tiers stay in the VPC's account
            $aclChoice = $input['acl_list_id'] ?? 'default_allow';
            $list = in_array($aclChoice, ['default_allow', 'default_deny'], true) ? null
                : (NetworkAclList::query()->where('vpc_id', $vpc->id)->where('status', 'ready')->find($aclChoice) ?? throw ValidationException::withMessages(['acl_list_id' => 'Choose one of the VPC\'s ready ACL lists.']));
            try {
                $providerAcl = $list !== null ? $list->provider_acl_list_id : ($aclChoice === 'default_deny' ? $cloud->defaultNetworkAclList('default_deny') : null);
                $created = $cloud->createVpcTier($input['name'], (string) $vpc->region->provider_zone_id, $offering, $vpc->provider_vpc_id, long2ip($range[0]).'/'.$range[1], $gateway, $providerAcl);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['cidr' => $error->getMessage()]);
            }
            $tier = Network::query()->create(['organization_id' => $vpc->organization_id, 'project_id' => $vpc->project_id, 'name' => $input['name'], 'region_id' => $vpc->region_id,
                'offering_id' => $vpc->type_id, 'vpc_id' => $vpc->id, 'provider_account' => $vpc->provider_account, 'provider_project' => $vpc->provider_project, 'kind' => 'vpc_tier', 'cidr' => $created->cidr, 'gateway' => $created->gateway, 'billing_cycle' => BillingCycle::HOURLY,
                'price_reference' => $price?->toArray(), 'status' => NetworkStatus::Implemented, 'implemented_at' => now(), 'source_nat_ip' => $vpc->source_nat_ip,
                'provider_network_id' => $created->id, 'created_by' => $user->id, 'acl_list_id' => $list?->id, 'acl_default' => $aclChoice === 'default_deny' ? 'deny' : null,
                'provider_acl_list_id' => $providerAcl]);
            app(Notifier::class)->toUser($user, new PortalMessage(Category::Resources, "Tier {$tier->name} is ready in {$vpc->name}", "{$tier->name} ({$tier->cidr}) is ready.",
                "/vpcs/{$vpc->id}", 'success', $vpc->organization_id, template: 'vpc.tier_ready', vars: ['vpc' => $vpc->name, 'tier' => $tier->name, 'cidr' => $tier->cidr]));

            return $tier;
        });
    }

    public function delete(Vpc $vpc): Vpc
    {
        $vpc = $this->refresh($vpc);
        if ($vpc->status->isBusy() || $vpc->status === VpcStatus::Deleted) {
            throw new ConflictHttpException("This VPC is {$vpc->status->value}.");
        }
        if ($vpc->status === VpcStatus::Failed) {
            return $vpc;
        }
        $tiers = Network::query()->where('vpc_id', $vpc->id)->where('status', '!=', 'deleted')->count();
        if ($tiers > 0) {
            throw new ConflictHttpException("The VPC still has {$tiers} ".($tiers === 1 ? 'tier' : 'tiers').'. Delete them first.');
        }
        if (VpnGateway::query()->where('vpc_id', $vpc->id)->whereIn('status', ['creating', 'ready', 'deleting'])->exists()) {
            throw new ConflictHttpException('Turn off its site-to-site VPN gateway first.');
        }
        if (PrivateGateway::query()->where('vpc_id', $vpc->id)->whereIn('status', ['creating', 'ready', 'deleting'])->exists()) {
            throw new ConflictHttpException('Delete its private gateways first.');
        }
        try {
            $job = $this->connections->forRegion($vpc->region_id, 'vpc')->deleteVpc($vpc->provider_vpc_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $vpc->forceFill(['status' => VpcStatus::Deleting, 'pending_operation' => 'delete', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $vpc;
    }

    /** Reads the provider's job (created, deleted), then finishes any CloudBill call still open. */
    /** The cloud no longer has it (platform:cloud:reconcile): deleted, so its billing ends; its tiers go with it. */
    public function markGone(Vpc $vpc): Vpc
    {
        $vpc->forceFill(['status' => VpcStatus::Deleted, 'pending_operation' => null, 'provider_job_id' => null, 'removed_at' => now(), 'source_nat_ip' => null,
            'missing_since' => null, 'failure_message' => 'It no longer exists in the cloud.'])->save();

        return $this->refresh($vpc);
    }

    public function refresh(Vpc $vpc): Vpc
    {
        // Never made in the cloud (its process stopped first): it fails rather than wait for ever.
        if ($vpc->status === VpcStatus::Creating && $vpc->provider_job_id === null && $vpc->created_at->lt(now()->subMinutes(Networks::PROVISION_MINUTES))) {
            $vpc->forceFill(['status' => VpcStatus::Failed, 'pending_operation' => null, 'failure_message' => 'It could not be made in the cloud. Try again.'])->save();
        }
        if ($vpc->status === VpcStatus::Ready && in_array($vpc->pending_operation, ['update', 'restart'], true) && $vpc->provider_job_id !== null
            && ($job = $this->connections->forRegion($vpc->region_id, 'vpc')->job($vpc->provider_job_id))->isFinished()) {
            $vpc->forceFill(['pending_operation' => null, 'provider_job_id' => null, 'failure_message' => $job->status === 'succeeded' ? null : mb_substr((string) $job->error, 0, 500)])->save();
        }
        if ($vpc->status->isBusy() && $vpc->provider_job_id !== null) {
            $connector = $this->connections->forRegion($vpc->region_id, 'vpc');
            $job = $connector->job($vpc->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                if ($vpc->status === VpcStatus::Creating) {
                    $remote = $ok ? $connector->vpc($vpc->provider_vpc_id) : null;
                    $vpc->forceFill(['pending_operation' => null, 'status' => $ok ? VpcStatus::Ready : VpcStatus::Failed, 'ready_at' => $ok ? now() : null,
                        'source_nat_ip' => $remote?->sourceNatIp, 'failure_message' => $ok ? null : mb_substr((string) ($job->error ?? 'The cloud reported an error.'), 0, 500)])->save();
                    $this->tellCreator($vpc, $ok);
                } else {
                    $vpc->forceFill(['pending_operation' => null, 'status' => $ok ? VpcStatus::Deleted : VpcStatus::Ready, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                        ...($ok ? ['removed_at' => now(), 'source_nat_ip' => null] : [])])->save();
                    if ($ok) {
                        NetworkAclList::query()->where('vpc_id', $vpc->id)->whereNotIn('status', ['deleted', 'failed'])->update(['status' => 'deleted', 'provider_job_id' => null]);   // the cloud deletes them with it
                    }
                }
            }
        }
        $this->syncBilling($vpc);

        return $vpc;
    }

    /** VPCs with a job to settle or a CloudBill call to finish (platform:networks:sync). */
    public function syncAll(): int
    {
        $n = 0;
        foreach (Vpc::query()->where(fn ($q) => $q->whereIn('status', ['creating', 'deleting'])
            ->orWhere(fn ($b) => $b->where('status', 'ready')->whereNull('billed_at'))
            ->orWhere(fn ($b) => $b->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at')))->get() as $vpc) {
            $this->refresh($vpc);
            $n++;
        }

        return $n;
    }

    /** What a tier costs per hour, when the tenant bills VPC tiers (Cloud services → VPC tiers); null: free. */
    public static function tierPrice(): ?PriceReference
    {
        $extraId = CloudServiceCharge::query()->where('service_key', 'vpc_tiers')->where('unit', 'tier_hour')->value('extra_id');
        $extra = $extraId === null ? null : Extra::query()->whereKey($extraId)->where('is_enabled', true)->first();

        return $extra?->priceReference();
    }

    /**
     * The first 10.N.0.0/16 that overlaps none of the given ranges.
     *
     * @param  list<string>  $taken
     */
    public static function suggestCidr(array $taken): string
    {
        for ($n = 10; $n < 250; $n++) {
            $candidate = Cidr::parse("10.{$n}.0.0/16");
            if (! array_filter($taken, static fn (string $c): bool => Cidr::overlaps($candidate, Cidr::parse($c)))) {
                return "10.{$n}.0.0/16";
            }
        }

        return '10.250.0.0/16';
    }

    /**
     * The first /24 inside the VPC that no tier uses.
     *
     * @param  list<string>  $taken
     */
    public static function nextTier(string $vpcCidr, array $taken): string
    {
        $outer = Cidr::parse($vpcCidr) ?? [0, 16];
        $size = 1 << (24 - min(24, $outer[1]));
        for ($i = 1; $i < max(2, $size); $i++) {
            $candidate = long2ip($outer[0] + ($i << 8)).'/24';
            if (! array_filter($taken, static fn (string $c): bool => Cidr::overlaps(Cidr::parse($candidate), Cidr::parse($c)))) {
                return $candidate;
            }
        }

        return long2ip($outer[0]).'/24';
    }

    private function tellCreator(Vpc $vpc, bool $ok): void
    {
        $creator = $vpc->created_by === null ? null : User::query()->find($vpc->created_by);
        if ($creator === null) {
            return;
        }
        app(Notifier::class)->toUser($creator, $ok
            ? new PortalMessage(Category::Resources, "{$vpc->name} is ready", "Your VPC {$vpc->name} ({$vpc->cidr}) is ready: add tiers for your machines.", "/vpcs/{$vpc->id}", 'success',
                $vpc->organization_id, template: 'vpc.ready', vars: ['vpc' => $vpc->name, 'cidr' => $vpc->cidr])
            : new PortalMessage(Category::Resources, "Couldn't create {$vpc->name}", $vpc->failure_message ?? 'The cloud reported an error.', '/vpcs', 'danger', $vpc->organization_id,
                template: 'vpc.failed', vars: ['vpc' => $vpc->name, 'error' => $vpc->failure_message ?? 'The cloud reported an error.']));
    }

    private function syncBilling(Vpc $vpc): void
    {
        try {
            if ($vpc->ready_at !== null && $vpc->billed_at === null) {
                $profile = BillingProfile::query()->where('organization_id', $vpc->organization_id)->firstOrFail();
                $r = $vpc->price_reference;
                $this->billing->register($profile, 'network.vpc', $vpc->id, $r['offering'], "VPC {$vpc->name}", $vpc->ready_at,
                    ['cidr' => $vpc->cidr, 'project_id' => $vpc->project_id, 'project' => (string) $vpc->project->name], $r['billing_cycle'], $r['quantity'] ?? '1',
                    $this->commitments->forReference($vpc->paid_monthly, $r));
                $vpc->forceFill(['billed_at' => now()])->save();
            }
            if ($vpc->status === VpcStatus::Deleted && $vpc->billed_at !== null && $vpc->billing_ended_at === null) {
                $this->billing->terminate('network.vpc', $vpc->id, $vpc->removed_at ?? now());
                $vpc->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:networks:sync tries again
        }
    }
}
