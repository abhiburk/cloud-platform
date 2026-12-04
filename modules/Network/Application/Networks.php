<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Commitments;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\ResourceBilling;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Application\ComputeQuotas;
use Modules\Compute\Domain\Machine;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Cidr;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Isolated guest networks (docs/NETWORKING.md). Created Allocated; the first machine deployed into one implements it
 * (virtual router, outbound address) and from then it is billed (network.network, at its offering's price for the
 * chosen cycle) until deleted. Deleting needs it empty. Provider state is read when a network is read and every minute
 * (platform:networks:sync); CloudBill calls are retried until they succeed.
 */
final readonly class Networks
{
    /** A network's cloud id until it is made there (provision). */
    public const string PENDING = 'pending:';

    /** How long a new resource may wait to be made in the cloud before it counts as failed. */
    public const int PROVISION_MINUTES = 10;

    public function __construct(private Connections $connections, private BillableResources $billing, private Ordering $ordering, private Commitments $commitments, private Quotas $quotas) {}

    /** @param  array{name: string, region_id: string, offering_id: string, cidr: string|null, billing_cycle: string, paid_monthly?: bool, project_id: string}  $input */
    public function create(Organization $organization, User $user, array $input): Network
    {
        $cycle = BillingCycle::tryFrom($input['billing_cycle']) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose one of the billing options on offer.']);
        $paidMonthly = Commitments::paidMonthly($cycle, $input['paid_monthly'] ?? false);
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered regions.']);
        $offering = NetworkOffering::query()->offered()->whereIn('kind', [NetworkOffering::ISOLATED, NetworkOffering::L2])->find($input['offering_id']) ?? throw ValidationException::withMessages(['offering_id' => 'Choose one of the offered network types.']);
        $l2 = $offering->kind === NetworkOffering::L2;
        $mapped = $offering->offeringIn($region->id) ?? throw ValidationException::withMessages(['offering_id' => "{$offering->name} is not offered in {$region->name}."]);
        $price = $offering->reference($cycle) ?? throw ValidationException::withMessages(['billing_cycle' => "{$offering->name} is not offered {$cycle->label()}."]);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $paidMonthly ? $this->ordering->checkPaidMonthly($profile, [$price]) : $this->ordering->check($profile, [$price], $cycle->isHourly() ? null : $cycle->unit());

        return DB::transaction(function () use ($organization, $user, $input, $region, $offering, $price, $cycle, $paidMonthly, $l2): Network {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time per organization
            $live = Network::query()->where('organization_id', $organization->id)->where('status', '!=', 'deleted')->get();
            $this->quotas->check($organization->id, $input['project_id'], $region->id, ['network.networks' => 1], 'name');
            // Names, and private ranges in a region, are the project's own (each project's networks have their own routers).
            $mine = $live->where('project_id', $input['project_id']);
            if ($mine->contains(fn (Network $n): bool => $n->name === $input['name'])) {
                throw ValidationException::withMessages(['name' => 'This project already has a network with this name.']);
            }
            $range = null;
            if (! $l2) {
                $cidr = $input['cidr'] ?? self::suggestCidr(array_values(array_map(strval(...), $mine->where('region_id', $region->id)->pluck('cidr')->all())));
                $range = Cidr::parse($cidr) ?? throw ValidationException::withMessages(['cidr' => 'Use a private range (10.x, 172.16–31.x or 192.168.x) from /16 to /28, like 10.1.2.0/24.']);
                foreach ($mine->where('region_id', $region->id)->whereNotNull('cidr') as $other) {
                    if (Cidr::overlaps($range, Cidr::parse((string) $other->cidr))) {
                        throw ValidationException::withMessages(['cidr' => "It overlaps {$other->name} ({$other->cidr}). Choose another range."]);
                    }
                }
            }
            // Made in the cloud after the response (provision): the first one of an organization or project also makes its
            // cloud account or project, which can take a while. Until then its cloud id is a placeholder.
            $network = Network::query()->create([
                'organization_id' => $organization->id, 'project_id' => $input['project_id'], 'name' => $input['name'], 'region_id' => $region->id, 'offering_id' => $offering->id,
                'kind' => $l2 ? NetworkOffering::L2 : NetworkOffering::ISOLATED, 'cidr' => $range === null ? null : long2ip($range[0]).'/'.$range[1], 'gateway' => $range === null ? null : long2ip($range[0] + 1),   // the cloud's: the range's first address
                'billing_cycle' => $cycle->value, 'paid_monthly' => $paidMonthly, 'price_reference' => $price->toArray(), 'status' => NetworkStatus::Allocated,
                'pending_operation' => 'create', 'provider_network_id' => self::PENDING.Str::uuid7(), 'created_by' => $user->id,
            ]);
            $id = $network->id;
            DB::afterCommit(fn () => Background::run(fn () => $this->provision($id)));

            return $network;
        });
    }

    /**
     * Makes a new network in the cloud (after its order's response): once, by whoever claims it. A failure deletes the
     * record, with the reason (its task says so).
     */
    public function provision(string $networkId): Network
    {
        $network = Network::query()->findOrFail($networkId);
        if (Network::query()->whereKey($networkId)->where('pending_operation', 'create')->update(['pending_operation' => 'creating']) !== 1) {
            return $network;   // made, failed, or someone else is making it
        }
        $l2 = $network->kind === NetworkOffering::L2;
        $service = $l2 ? 'l2_networks' : 'isolated_networks';
        $region = Region::query()->findOrFail($network->region_id);
        try {
            $mapped = NetworkOffering::query()->findOrFail($network->offering_id)->offeringIn($region->id) ?? throw new ProviderError('This network type is no longer offered here.');
            $cloud = $this->connections->forOrganization($region->id, $service, $network->organization_id, $network->project_id);
            $created = $l2 ? $cloud->createL2Network($network->name, $region->provider_zone_id, $mapped->offering_id)
                : $cloud->createNetwork($network->name, $region->provider_zone_id, $mapped->offering_id, (string) $network->cidr);
            $network->forceFill(['provider_network_id' => $created->id, 'cidr' => $l2 ? null : ($created->cidr ?: $network->cidr), 'gateway' => $created->gateway ?: $network->gateway, 'pending_operation' => null,
                'provider_account' => $this->connections->accountOf($region->id, $service, $network->organization_id),
                'provider_project' => $this->connections->projectOf($region->id, $service, $network->project_id)])->save();
        } catch (Throwable $error) {
            report($error);
            $network->forceFill(['status' => NetworkStatus::Deleted, 'pending_operation' => null, 'removed_at' => now(), 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
        }

        return $network;
    }

    /**
     * A project's default network in a region, created when a first machine there needs one ("default-<region>",
     * the first offered network type, billed like the machine).
     */
    public function defaultFor(Organization $organization, User $user, Region $region, BillingCycle $cycle, string $projectId, bool $paidMonthly = false): Network
    {
        $name = 'default-'.$region->code;
        $existing = Network::query()->where('project_id', $projectId)->where('region_id', $region->id)->where('name', $name)->where('status', '!=', 'deleted')->first();
        if ($existing !== null) {
            return $existing;
        }
        [$offering, $price] = $this->defaultOffering($organization, $region, $cycle) ?? throw ValidationException::withMessages(['network_id' => 'Networks are not offered right now.']);
        // Billed like the machine, or monthly when its type has no price for the machine's term (every 6 months…).
        $own = $price->billingCycle === $cycle->cloudBillCycle();

        return $this->create($organization, $user, ['name' => $name, 'region_id' => $region->id, 'offering_id' => $offering->id, 'cidr' => null, 'billing_cycle' => $own ? $cycle->value : BillingCycle::MONTHLY, 'paid_monthly' => $own && $paidMonthly, 'project_id' => $projectId]);
    }

    /**
     * The price a new default network would have in a region (null when the region already has a used default network,
     * since it then costs nothing more).
     */
    public function defaultPrice(Organization $organization, Region $region, BillingCycle $cycle, string $projectId): ?PriceReference
    {
        $existing = Network::query()->where('organization_id', $organization->id)->where('project_id', $projectId)->where('region_id', $region->id)->where('name', 'default-'.$region->code)->where('status', '!=', 'deleted')->first();
        if ($existing !== null) {
            return $existing->status === NetworkStatus::Allocated ? PriceReference::fromArray($existing->price_reference) : null;
        }

        return $this->defaultOffering($organization, $region, $cycle)[1] ?? null;
    }

    /**
     * The first offered network type available in the region and priced for this account on the cycle (or monthly, for a long term it has no rate
     * for), with that price.
     *
     * @return array{0: NetworkOffering, 1: PriceReference}|null
     */
    private function defaultOffering(Organization $organization, Region $region, BillingCycle $cycle): ?array
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        foreach (NetworkOffering::query()->offered()->where('kind', NetworkOffering::ISOLATED)->orderBy('sort')->orderBy('name')->get()->filter(fn (NetworkOffering $o): bool => $o->offeringIn($region->id) !== null) as $offering) {
            $price = $profile === null ? ($offering->candidates($cycle)[0] ?? null) : $this->ordering->first($profile, $offering->candidates($cycle));
            if ($price !== null) {
                return [$offering, $price];
            }
        }

        return null;
    }

    /** Changes a network's billing: now (prorated; unused prepaid time credited) or at the end of its term. */
    public function changeBilling(Network $network, string $to, bool $paidMonthly, string $timing = 'now', bool $scheduled = false): Network
    {
        $cycle = BillingCycle::tryFrom($to) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose one of the billing options on offer.']);
        if ($network->vpc_id !== null) {
            throw new ConflictHttpException('A VPC tier is billed with its VPC.');
        }
        if (! in_array($network->status, [NetworkStatus::Allocated, NetworkStatus::Implemented], true)) {
            throw new ConflictHttpException("This network is {$network->status->value}; its billing can't change now.");
        }
        $billing = app(ResourceBilling::class);
        if ($timing === 'term_end') {
            $billing->schedule($network, "network:{$network->id}", $cycle, $paidMonthly);

            return $network;
        }
        $offering = NetworkOffering::query()->find($network->offering_id);
        $price = $offering?->reference($cycle) ?? throw ValidationException::withMessages(['billing_cycle' => "This network type is not offered {$cycle->label()}."]);
        $billing->change($network, 'network.network', "network:{$network->id}", $price, $cycle, $paidMonthly, $scheduled);

        return $network;
    }

    public function cancelBillingSwitch(Network $network): Network
    {
        app(ResourceBilling::class)->cancel($network);

        return $network;
    }

    /** Makes the scheduled changes that are due; one that fails stays scheduled and is tried again. */
    public function runBillingSwitches(): int
    {
        $done = 0;
        foreach (Network::query()->whereNotNull('billing_switch_to')->where('billing_switch_at', '<=', now())->limit(200)->get() as $network) {
            try {
                $this->changeBilling($network, (string) $network->billing_switch_to, $network->billing_switch_paid_monthly, 'now', scheduled: true);
                $done++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $done;
    }

    /**
     * Moves a network to another project of the organization with everything on it: its machines and their disks (a
     * project's machines are on its own networks, as in CloudStack). Refused while something on it is busy, when a name
     * is taken in that project, or when its range overlaps one of that project's networks in the region. Billing goes
     * on unchanged; costs follow the new project.
     */
    public function move(Network $network, string $projectId): Network
    {
        $target = DB::table('projects')->where('organization_id', $network->organization_id)->whereNull('deleted_at')->where('id', $projectId)->first(['id', 'name'])
            ?? throw ValidationException::withMessages(['project_id' => 'Choose one of your projects.']);
        if ($network->project_id === $target->id) {
            return $network;
        }
        if ($network->vpc_id !== null) {
            throw new ConflictHttpException('A VPC tier stays in its VPC\'s project.');
        }
        if ($network->provider_project !== null) {
            throw new ConflictHttpException('This network is in its project\'s own cloud project, so it stays in this project.');
        }
        if (! in_array($network->status, [NetworkStatus::Allocated, NetworkStatus::Implemented], true)) {
            throw new ConflictHttpException("This network is {$network->status->value}; it can't move now.");
        }

        return DB::transaction(function () use ($network, $target): Network {
            Organization::query()->whereKey($network->organization_id)->lockForUpdate()->first();   // one change at a time per organization
            $machines = Machine::query()->where('network_id', $network->id)->whereNotIn('status', ['destroyed', 'failed'])->with('size')->lockForUpdate()->get();
            if ($machines->contains(fn (Machine $m): bool => $m->status->isBusy())) {
                throw new ConflictHttpException('A machine on this network is busy. Try again when it has finished.');
            }
            $machineIds = $machines->pluck('id')->all();
            // shortcut: reads and moves the volumes' rows directly (Storage has no move of its own for attached disks).
            $volumes = $machineIds === [] ? collect() : DB::table('volumes')->whereIn('machine_id', $machineIds)->whereNotIn('status', ['deleted', 'failed'])->get(['id', 'name']);
            $clash = fn (string $table, array $names): array => $names === [] ? [] : DB::table($table)->where('project_id', $target->id)->whereIn('name', $names)
                ->whereNotIn('status', $table === 'machines' ? ['destroyed', 'failed'] : ['deleted', 'failed'])->pluck('name')->all();
            $taken = [...$clash('networks', [$network->name]), ...$clash('machines', $machines->pluck('name')->all()), ...$clash('volumes', $volumes->pluck('name')->all())];
            if ($taken !== []) {
                throw ValidationException::withMessages(['project_id' => "{$target->name} already has ".implode(', ', array_unique($taken)).'. Rename first.']);
            }
            $range = $network->cidr === null ? null : Cidr::parse($network->cidr);
            foreach (Network::query()->where('project_id', $target->id)->where('region_id', $network->region_id)->where('status', '!=', 'deleted')->get() as $other) {
                if ($range !== null && $other->cidr !== null && Cidr::overlaps($range, Cidr::parse($other->cidr))) {
                    throw ValidationException::withMessages(['project_id' => "Its range overlaps {$other->name} ({$other->cidr}) in {$target->name}."]);
                }
            }
            $this->quotas->check($network->organization_id, $target->id, null, ['network.networks' => 1, 'compute.machines' => $machines->count(),
                'compute.vcpus' => $machines->sum(fn (Machine $m): int => $m->size->cpu), 'compute.memory_gb' => $machines->sum(fn (Machine $m): int => ComputeQuotas::memoryGb($m->size->memory_mb)),
                'network.public_ipv4' => $machines->where('public_ipv4', true)->count(), 'storage.disk_gb' => (int) DB::table('volumes')->whereIn('id', $volumes->pluck('id')->all())->sum('size_gb'),
                'storage.volumes' => (int) DB::table('volumes')->whereIn('id', $volumes->pluck('id')->all())->where('kind', 'data')->count()], 'project_id', projectOnly: true);
            $network->forceFill(['project_id' => $target->id])->save();
            Machine::query()->whereIn('id', $machineIds)->update(['project_id' => $target->id]);
            DB::table('volumes')->whereIn('id', $volumes->pluck('id')->all())->update(['project_id' => $target->id]);

            return $network;
        });
    }

    /**
     * A project's record of a shared network (docs/NETWORKING.md): staff created it in the cloud for many customers; the
     * project's machines join it. Free; never deleted by a customer.
     */
    public function sharedFor(Organization $organization, User $user, Region $region, string $typeId, string $projectId): Network
    {
        $type = NetworkOffering::query()->offered()->where('kind', NetworkOffering::SHARED)->find($typeId) ?? throw ValidationException::withMessages(['shared_network_type_id' => 'Choose one of the offered shared networks.']);
        $mapped = $type->offeringIn($region->id) ?? throw ValidationException::withMessages(['shared_network_type_id' => "{$type->name} is not offered in {$region->name}."]);
        $existing = Network::query()->where('project_id', $projectId)->where('kind', NetworkOffering::SHARED)->where('provider_network_id', $mapped->offering_id)->where('status', '!=', 'deleted')->first();
        if ($existing !== null) {
            return $existing;
        }
        $remote = $this->connections->forRegion($region->id, 'shared_networks')->network($mapped->offering_id);
        $name = Str::limit(Str::slug($type->name), 50, '');
        if (Network::query()->where('project_id', $projectId)->where('name', $name)->where('status', '!=', 'deleted')->exists()) {
            $name = Str::limit($name, 44, '').'-'.Str::lower(Str::random(5));
        }

        return Network::query()->create(['organization_id' => $organization->id, 'project_id' => $projectId, 'name' => $name, 'region_id' => $region->id, 'offering_id' => $type->id,
            'kind' => NetworkOffering::SHARED, 'cidr' => $remote?->cidr ?: null, 'gateway' => $remote?->gateway ?: null, 'billing_cycle' => BillingCycle::HOURLY, 'price_reference' => null,
            'status' => NetworkStatus::Implemented, 'implemented_at' => now(), 'provider_network_id' => $mapped->offering_id, 'created_by' => $user->id]);
    }

    public function delete(Network $network): Network
    {
        if ($network->kind === NetworkOffering::SHARED) {
            throw new ConflictHttpException('A shared network belongs to the provider: it can\'t be deleted. Machines can leave it by being destroyed.');
        }
        $network = $this->refresh($network);
        if ($network->isProvisioning()) {
            throw new ConflictHttpException('This network is still being made in the cloud. Delete it once it is ready.');
        }
        if ($network->status->isBusy() || $network->status === NetworkStatus::Deleted) {
            throw new ConflictHttpException('This network is already being deleted.');
        }
        $machines = Machine::query()->where('network_id', $network->id)->whereNotIn('status', ['destroyed', 'failed'])->count();
        if ($machines > 0) {
            throw new ConflictHttpException("The network still has {$machines} ".($machines === 1 ? 'machine' : 'machines').'. Destroy them first.');
        }
        try {
            $job = $this->connections->forRegion($network->region_id, 'isolated_networks')->deleteNetwork($network->provider_network_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $network->forceFill(['status' => NetworkStatus::Deleting, 'pending_operation' => 'delete', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $network;
    }

    /** The cloud no longer has it (platform:cloud:reconcile): deleted, so its billing ends. */
    public function markGone(Network $network): Network
    {
        $network->forceFill(['status' => NetworkStatus::Deleted, 'pending_operation' => null, 'provider_job_id' => null, 'removed_at' => now(), 'source_nat_ip' => null,
            'missing_since' => null, 'failure_message' => 'It no longer exists in the cloud.'])->save();

        return $this->refresh($network);
    }

    /** Reads the provider's state (implemented by a machine, deleted), then finishes any CloudBill call still open. */
    public function refresh(Network $network): Network
    {
        if ($network->status === NetworkStatus::Deleting && $network->provider_job_id !== null) {
            $job = $this->connections->forRegion($network->region_id, 'isolated_networks')->job($network->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                $network->forceFill(['pending_operation' => null, 'status' => $ok ? NetworkStatus::Deleted : ($network->implemented_at !== null ? NetworkStatus::Implemented : NetworkStatus::Allocated),
                    'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500), ...($ok ? ['removed_at' => now(), 'source_nat_ip' => null] : [])])->save();
                // The person who created it hears when deleting fails (networks don't record who started a later operation).
                $creator = $ok || $network->created_by === null ? null : User::query()->find($network->created_by);
                if ($creator !== null) {
                    app(Notifier::class)->toUser($creator, new PortalMessage(Category::Resources, "Couldn't delete {$network->name}", $network->failure_message ?? 'The cloud reported an error.',
                        "/networks/{$network->id}", 'danger', $network->organization_id, template: 'network.delete_failed'));
                }
            }
        }
        if ($network->isProvisioning()) {
            // Never made in the cloud (its process stopped first): it fails rather than wait for ever.
            if ($network->created_at->lt(now()->subMinutes(self::PROVISION_MINUTES))) {
                $network->forceFill(['status' => NetworkStatus::Deleted, 'pending_operation' => null, 'removed_at' => now(), 'failure_message' => 'It could not be made in the cloud. Try again.'])->save();
            }

            return $network;
        }
        if ($network->status === NetworkStatus::Allocated) {
            $remote = $this->connections->forRegion($network->region_id, 'isolated_networks')->network($network->provider_network_id);
            if ($remote?->state === 'Implemented') {
                $network->forceFill(['status' => NetworkStatus::Implemented, 'implemented_at' => now(), 'source_nat_ip' => $remote->sourceNatIp])->save();
            }
        } elseif ($network->status === NetworkStatus::Implemented && $network->source_nat_ip === null && $network->kind === NetworkOffering::ISOLATED && $network->vpc_id === null) {
            // Implemented before its outbound address was read (or the cloud had none yet): read it now.
            $nat = $this->connections->forRegion($network->region_id, 'isolated_networks')->network($network->provider_network_id)?->sourceNatIp;
            if ($nat !== null) {
                $network->forceFill(['source_nat_ip' => $nat])->save();
            }
        }
        $this->syncBilling($network);

        return $network;
    }

    /**
     * The first 10.1.N.0/24 that overlaps none of the given ranges.
     *
     * @param  list<string>  $taken
     */
    public static function suggestCidr(array $taken): string
    {
        for ($n = 1; $n < 255; $n++) {
            $candidate = Cidr::parse("10.1.{$n}.0/24");
            if (! array_filter($taken, static fn (string $c): bool => Cidr::overlaps($candidate, Cidr::parse($c)))) {
                return "10.1.{$n}.0/24";
            }
        }

        return '10.2.0.0/24';
    }

    private function syncBilling(Network $network): void
    {
        $implementedAt = $network->implemented_at;
        $reference = $network->price_reference;
        if ($reference === null) {
            return;   // a VPC tier nobody bills (docs/NETWORKING.md, VPCs)
        }
        $type = $network->vpc_id === null ? 'network.network' : 'network.vpc_tier';
        $needsRegistration = $network->billed_at === null;
        $needsTermination = $network->status === NetworkStatus::Deleted && $network->billed_at !== null && $network->billing_ended_at === null;
        if (($implementedAt === null || ! $needsRegistration) && ! $needsTermination) {
            return;
        }
        try {
            if ($needsRegistration && $implementedAt !== null) {
                $profile = BillingProfile::query()->where('organization_id', $network->organization_id)->firstOrFail();
                $this->billing->register($profile, $type, $network->id, $reference['offering'], ($network->vpc_id === null ? 'Network ' : 'VPC tier ').$network->name, $implementedAt,
                    ['cidr' => (string) $network->cidr, 'project_id' => $network->project_id, 'project' => (string) $network->project->name], $reference['billing_cycle'], $reference['quantity'] ?? '1',
                    $this->commitments->forReference($network->paid_monthly, $reference));
                $network->forceFill(['billed_at' => now()])->save();
            }
            if ($network->status === NetworkStatus::Deleted && $network->billed_at !== null && $network->billing_ended_at === null) {
                $this->billing->terminate($type, $network->id, $network->removed_at ?? now());
                $network->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:networks:sync tries again
        }
    }
}
