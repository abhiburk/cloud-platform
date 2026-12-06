<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Domain\AffinityGroup;
use Modules\Compute\Domain\AutoscaleGroup;
use Modules\Compute\Domain\AutoscaleMember;
use Modules\Compute\Domain\SshKey;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\AutoscaleCondition;
use Modules\Infrastructure\Contracts\AutoscaleCounter;
use Modules\Infrastructure\Contracts\AutoscalePolicy;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\CreateAutoscaleGroup;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Application\LoadBalancers;
use Modules\Network\Domain\LoadBalancer;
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
 * Autoscale groups (docs/MACHINE_AUTOSCALING.md), as CloudStack's form has them: zone, template, plan, network, one of
 * its load balancers (kept when the group goes), scale-up and scale-down policies with conditions on the cloud's
 * counters, SSH keys, affinity groups, user data. Made in the cloud by platform:autoscale:sync.
 * CloudStack's operations take several jobs each, so they run after the response; the group shows as updating.
 */
final readonly class AutoscaleGroups
{
    public const string SERVICE = 'virtual_machines';

    public const int DEFAULT_DISK_GB = 30;

    public function __construct(private Connections $connections, private Quotas $quotas, private Ordering $ordering, private LoadBalancers $loadBalancers) {}

    /**
     * @param  array{name: string, project_id: string, region_id: string, image_id: string, size_id: string, boot_disk_gb?: int|null, network_id: string, load_balancer_id: string,
     *     policies: list<array<string, mixed>>, ssh_key_ids?: list<string>, affinity_group_ids?: list<string>, user_data?: string|null,
     *     expunge_grace_seconds: int, min_members: int, max_members: int, interval_seconds: int}  $input
     */
    public function create(Organization $organization, User $user, array $input): AutoscaleGroup
    {
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered zones.']);
        $network = Network::query()->where('organization_id', $organization->id)->where('region_id', $region->id)->where('status', NetworkStatus::Implemented)
            ->whereIn('kind', ['isolated', 'vpc_tier'])->find($input['network_id']) ?? throw ValidationException::withMessages(['network_id' => "Choose one of your isolated networks or VPC tiers in {$region->name} that is ready."]);
        $lb = $this->freeLoadBalancer($organization->id, $network->id, $input['load_balancer_id']);
        $size = Size::query()->offered()->find($input['size_id']) ?? throw ValidationException::withMessages(['size_id' => 'Choose one of the offered plans.']);
        $offering = $size->offeringIn($region->id);
        if ($offering === null || $size->is_custom || $offering->isCustom()) {
            throw ValidationException::withMessages(['size_id' => "{$size->name} can't be used for autoscaling in {$region->name}. Choose a fixed plan."]);
        }
        $image = Image::query()->offered()->usableBy($organization->id)->find($input['image_id']);
        if ($image === null || $image->offeringIn($region->id) === null) {
            throw ValidationException::withMessages(['image_id' => "Choose one of the templates available in {$region->name}."]);
        }
        if ($image->licence_extra_id !== null) {
            throw ValidationException::withMessages(['image_id' => 'Templates with a licence (Windows) are not available for autoscaling.']);
        }
        $keys = $this->sshKeys($organization->id, $input['project_id'], $input['ssh_key_ids'] ?? []);
        $affinity = $this->affinityGroups($organization->id, $input['project_id'], $region->id, $input['affinity_group_ids'] ?? []);
        [$min, $max] = [(int) $input['min_members'], (int) $input['max_members']];
        self::checkBounds($min, $max);
        $policies = $this->policies($network, $input['policies']);
        $diskGb = $size->disk_gb > 0 ? null : max((int) ($input['boot_disk_gb'] ?? self::DEFAULT_DISK_GB), $image->min_disk_gb);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $prices = $this->prices($profile, $size, $region->id, $diskGb ?? 0);
        $this->ordering->check($profile, self::parts($prices, $max, $diskGb ?? 0), null);   // it may grow to its maximum

        return DB::transaction(function () use ($organization, $user, $input, $network, $lb, $size, $image, $keys, $affinity, $diskGb, $min, $max, $prices, $policies): AutoscaleGroup {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time
            if (AutoscaleGroup::query()->where('load_balancer_id', $lb->id)->whereNotIn('status', ['deleted', 'failed'])->exists()) {
                throw ValidationException::withMessages(['load_balancer_id' => 'Another autoscale group uses this load balancer.']);
            }
            $this->quotas->check($organization->id, $input['project_id'], $network->region_id, ['compute.autoscale_groups' => 1], 'name');
            $this->quotas->check($organization->id, $input['project_id'], $network->region_id,
                ['compute.machines' => $max, 'compute.vcpus' => $max * $size->cpu, 'compute.memory_gb' => $max * ComputeQuotas::memoryGb($size->memory_mb)], 'max_members');
            if (AutoscaleGroup::query()->where('organization_id', $organization->id)->where('name', $input['name'])->whereNotIn('status', ['deleted', 'failed'])->exists()) {
                throw ValidationException::withMessages(['name' => 'You already have an autoscale group with this name.']);
            }

            return AutoscaleGroup::query()->create(['organization_id' => $organization->id, 'project_id' => $input['project_id'], 'region_id' => $network->region_id,
                'network_id' => $network->id, 'public_ip_id' => $lb->public_ip_id, 'load_balancer_id' => $lb->id, 'name' => $input['name'], 'status' => 'creating',
                'size_id' => $size->id, 'image_id' => $image->id, 'ssh_key_ids' => array_map(static fn (SshKey $k): string => $k->id, $keys),
                'ssh_key_name' => $keys === [] ? null : implode(', ', array_map(static fn (SshKey $k): string => $k->name, $keys)),
                'affinity_group_ids' => array_map(static fn (AffinityGroup $a): string => $a->id, $affinity), 'user_data' => $input['user_data'] ?? null,
                'boot_disk_gb' => $diskGb, 'min_members' => $min, 'max_members' => $max, 'interval_seconds' => $input['interval_seconds'],
                'expunge_grace_seconds' => $input['expunge_grace_seconds'], 'policies' => $policies,
                'price_reference' => $prices['member']->toArray(), 'disk_price_reference' => $prices['disk']?->toArray(), 'created_by' => $user->id]);
        });
    }

    /**
     * The network's counters (what conditions can measure): its load balancer is the VPC router for a tier, else the network's router.
     *
     * @return list<AutoscaleCounter>
     */
    public function counters(Network $network): array
    {
        return $this->connections->forRegion($network->region_id, self::SERVICE)->autoscaleCounters($network->kind === 'vpc_tier' ? 'VpcVirtualRouter' : 'VirtualRouter');
    }

    /** A load balancer of the network, active, without machines and not used by a group. */
    private function freeLoadBalancer(string $organizationId, string $networkId, string $id): LoadBalancer
    {
        $lb = LoadBalancer::query()->with('publicIp')->where('organization_id', $organizationId)->where('status', 'active')->find($id);
        if ($lb === null || $lb->publicIp->network_id !== $networkId) {
            throw ValidationException::withMessages(['load_balancer_id' => "Choose an active load balancer on this network's public IPs."]);
        }
        if ($lb->members()->whereNotIn('status', ['removed', 'failed'])->exists()) {
            throw ValidationException::withMessages(['load_balancer_id' => 'This load balancer already has machines: the group fills it. Choose one without machines.']);
        }

        return $lb;
    }

    /**
     * Policies as given, checked: at least one scale-up and one scale-down, each with conditions on the network's counters.
     *
     * @param  list<array<string, mixed>>  $given
     * @return list<array{action: string, name: string, duration_seconds: int, quiet_seconds: int, conditions: list<array{counter_id: string, counter_name: string, operator: string, threshold: int}>}>
     */
    private function policies(Network $network, array $given): array
    {
        $counters = [];
        try {
            foreach ($this->counters($network) as $c) {
                $counters[$c->id] = $c->name;
            }
        } catch (ProviderError $e) {
            throw ValidationException::withMessages(['policies' => "Couldn't read the cloud's counters: {$e->getMessage()}"]);
        }
        $out = [];
        foreach ($given as $i => $p) {
            $conditions = [];
            foreach (array_values((array) ($p['conditions'] ?? [])) as $k => $c) {
                $counter = (string) ($c['counter_id'] ?? '');
                if (! isset($counters[$counter])) {
                    throw ValidationException::withMessages(["policies.{$i}.conditions.{$k}.counter_id" => 'Choose one of the counters offered for this network.']);
                }
                $conditions[] = ['counter_id' => $counter, 'counter_name' => $counters[$counter], 'operator' => strtoupper((string) $c['operator']), 'threshold' => (int) $c['threshold']];
            }
            $out[] = ['action' => (string) $p['action'], 'name' => (string) $p['name'], 'duration_seconds' => (int) $p['duration_seconds'], 'quiet_seconds' => (int) $p['quiet_seconds'], 'conditions' => $conditions];
        }
        $actions = array_column($out, 'action');
        if (! in_array('ScaleUp', $actions, true) || ! in_array('ScaleDown', $actions, true)) {
            throw ValidationException::withMessages(['policies' => 'Add at least one scale-up and one scale-down policy.']);
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return list<SshKey>
     */
    private function sshKeys(string $organizationId, string $projectId, array $ids): array
    {
        $keys = SshKey::query()->where('organization_id', $organizationId)->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $projectId))->whereIn('id', $ids)->get();
        if ($keys->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['ssh_key_ids' => 'Choose SSH keys of this project or the whole organization.']);
        }

        return array_values($keys->all());
    }

    /**
     * @param  list<string>  $ids
     * @return list<AffinityGroup>
     */
    private function affinityGroups(string $organizationId, string $projectId, string $regionId, array $ids): array
    {
        $groups = AffinityGroup::query()->where('organization_id', $organizationId)->where('project_id', $projectId)->where('region_id', $regionId)->where('status', 'ready')->whereIn('id', $ids)->get();
        if ($groups->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['affinity_group_ids' => 'Choose ready affinity groups of this project in this zone.']);
        }

        return array_values($groups->all());
    }

    private static function checkBounds(int $min, int $max): void
    {
        if ($min < 1 || $max > AutoscaleGroup::MAX_MEMBERS || $max < $min) {
            throw ValidationException::withMessages(['max_members' => 'Choose a minimum of at least 1 and a maximum of up to '.AutoscaleGroup::MAX_MEMBERS.', not below the minimum.']);
        }
    }

    /**
     * Prices a member is billed at: the plan hourly, and its boot disk (per GB) for plans without one.
     *
     * @return array{member: PriceReference, disk: PriceReference|null}
     */
    public function prices(BillingProfile $profile, Size $size, string $regionId, int $diskGb): array
    {
        $hourly = BillingCycle::hourly();
        $member = $this->ordering->offered($profile, $size->reference($hourly), 'size_id', "{$size->name} is not offered hourly. Choose another plan.");
        $disk = null;
        if ($size->disk_gb <= 0) {
            $disk = $this->ordering->first($profile, Extra::storageClass(null, $regionId, 'boot_disk_gb')->candidates($hourly, $diskGb))
                ?? throw ValidationException::withMessages(['boot_disk_gb' => 'Disks are not offered hourly right now.']);
        }

        return ['member' => $member, 'disk' => $disk];
    }

    /**
     * @param  array{member: PriceReference, disk: PriceReference|null}  $prices
     * @return list<PriceReference> what `$members` machines cost together
     */
    public static function parts(array $prices, int $members, int $diskGb): array
    {
        return $prices['disk'] === null ? [$prices['member']->times($members)] : [$prices['member']->times($members), $prices['disk']->times($members * $diskGb)];
    }

    /** Pauses or resumes scaling (members stay as they are). */
    public function setEnabled(AutoscaleGroup $group, bool $enabled): AutoscaleGroup
    {
        $this->ready($group);
        $this->inBackground($group, $enabled ? 'resume' : 'pause', function (CloudProvider $cloud) use ($group, $enabled): void {
            $cloud->setAutoscaleGroupEnabled((string) $group->provider_group_id, $enabled);
            $group->forceFill(['status' => $enabled ? 'active' : 'paused'])->save();
        });

        return $group;
    }

    /**
     * New size, polling interval and policies. A larger maximum is checked against the limits and the balance.
     *
     * @param  list<array<string, mixed>>  $policies
     */
    public function update(AutoscaleGroup $group, int $min, int $max, int $interval, array $policies): AutoscaleGroup
    {
        $this->ready($group);
        self::checkBounds($min, $max);
        $checked = $this->policies($group->network, $policies);
        if ($max > $group->max_members) {
            $more = $max - $group->max_members;
            $size = $group->size;
            DB::transaction(function () use ($group, $more, $size): void {
                Organization::query()->whereKey($group->organization_id)->lockForUpdate()->first();
                $this->quotas->check($group->organization_id, $group->project_id, $group->region_id,
                    ['compute.machines' => $more, 'compute.vcpus' => $more * $size->cpu, 'compute.memory_gb' => $more * ComputeQuotas::memoryGb($size->memory_mb)], 'max_members');
            });
            $member = PriceReference::fromArray($group->price_reference);
            if ($member !== null) {
                $profile = BillingProfile::query()->where('organization_id', $group->organization_id)->firstOrFail();
                $this->ordering->check($profile, self::parts(['member' => $member, 'disk' => PriceReference::fromArray($group->disk_price_reference)], $max, (int) $group->boot_disk_gb), null);
            }
        }
        $was = $group->status;
        $group->forceFill(['min_members' => $min, 'max_members' => $max, 'interval_seconds' => $interval, 'policies' => $checked])->save();
        $this->inBackground($group, 'update', function (CloudProvider $cloud) use ($group, $was): void {
            $cloud->updateAutoscaleGroup((string) $group->provider_group_id, $group->min_members, $group->max_members, $group->interval_seconds, self::cloudPolicies($group));
            $group->forceFill(['status' => $was])->save();
            $this->syncMembers($group, $cloud);
        });

        return $group;
    }

    /** Deletes the group: its machines are destroyed, then its load balancer removed. */
    public function delete(AutoscaleGroup $group): AutoscaleGroup
    {
        if (in_array($group->status, ['deleted', 'deleting'], true)) {
            return $group;
        }
        if ($group->provider_group_id === null) {   // never made in the cloud
            $this->finishDelete($group);

            return $group;
        }
        if ($group->status === 'updating') {
            throw new ConflictHttpException('The group is being changed. Try again in a minute.');
        }
        $this->inBackground($group, 'delete', function (CloudProvider $cloud) use ($group): void {
            $cloud->deleteAutoscaleGroup((string) $group->provider_group_id);
            $this->finishDelete($group);
        }, 'deleting');

        return $group;
    }

    /** Moves a group along: makes it once its load balancer is active, then keeps its members in step with the cloud. */
    public function sync(AutoscaleGroup $group): AutoscaleGroup
    {
        if ($group->status === 'creating') {
            $lb = $group->loadBalancer === null ? null : $this->loadBalancers->settle($group->loadBalancer);
            if ($lb === null || in_array($lb->status, ['failed', 'deleted'], true)) {
                $this->fail($group, $lb->failure_message ?? 'Its load balancer could not be made.');

                return $group;
            }
            // Claimed in one statement, so two syncs never make it twice; a make that died midway fails after 15 minutes.
            $claimed = $lb->status === 'active' && AutoscaleGroup::query()->whereKey($group->id)->whereNull('provider_group_id')->whereNull('pending_operation')
                ->update(['pending_operation' => 'create', 'updated_at' => now()]) === 1;
            if ($claimed) {
                $this->make($group->refresh(), (string) $lb->provider_lb_id);
            } elseif ($group->pending_operation === 'create' && $group->updated_at->lt(now()->subMinutes(15))) {
                $this->fail($group, 'The cloud did not finish making the group. Delete it and try again.');
            }

            return $group;
        }
        if (in_array($group->status, ['active', 'paused'], true) && $group->provider_group_id !== null) {
            $remote = $this->syncMembers($group, $this->cloud($group));
            if ($remote === false) {
                $this->finishDelete($group);   // gone in the cloud
            }
        }

        return $group;
    }

    /** @return int groups looked at */
    public function syncAll(): int
    {
        $groups = AutoscaleGroup::query()->whereIn('status', ['creating', 'active', 'paused'])->limit(500)->get();
        foreach ($groups as $group) {
            try {
                $this->sync($group);
            } catch (Throwable $e) {
                if (! $e instanceof ProviderError) {
                    report($e);
                }
            }
        }

        return $groups->count();
    }

    public function cloud(AutoscaleGroup $group): CloudProvider
    {
        return $this->connections->forOwner($group->region_id, self::SERVICE, $group->organization_id, $group->provider_account, $group->provider_project);
    }

    /** @return list<AutoscalePolicy> the group's policies for the cloud */
    public static function cloudPolicies(AutoscaleGroup $group): array
    {
        return array_map(static fn (array $p): AutoscalePolicy => new AutoscalePolicy($p['action'], $p['name'], $p['duration_seconds'], $p['quiet_seconds'],
            array_map(static fn (array $c): AutoscaleCondition => new AutoscaleCondition($c['counter_id'], $c['operator'], $c['threshold']), $p['conditions'])), $group->policies ?? []);
    }

    private function make(AutoscaleGroup $group, string $lbRuleId): void
    {
        try {
            $region = Region::query()->findOrFail($group->region_id);
            $cloud = $this->connections->forOrganization($region->id, self::SERVICE, $group->organization_id, $group->project_id);
            $id = $cloud->createAutoscaleGroup(new CreateAutoscaleGroup($group->name, (string) $region->provider_zone_id,
                (string) $group->size->offeringIn($region->id)?->offering_id, (string) $group->image->offeringIn($region->id)?->offering_id,
                $group->network->provider_network_id, $lbRuleId, $group->min_members, $group->max_members, self::cloudPolicies($group),
                array_values(SshKey::query()->whereIn('id', $group->ssh_key_ids ?? [])->pluck('public_key')->map(strval(...))->all()),
                array_values(AffinityGroup::query()->whereIn('id', $group->affinity_group_ids ?? [])->whereNotNull('provider_group_id')->pluck('provider_group_id')->map(strval(...))->all()),
                $group->user_data, $group->boot_disk_gb, $group->expunge_grace_seconds, $group->interval_seconds));
            $group->forceFill(['provider_group_id' => $id, 'status' => 'active', 'pending_operation' => null, 'ready_at' => now(),
                'provider_account' => $this->connections->accountOf($region->id, self::SERVICE, $group->organization_id),
                'provider_project' => $group->project_id === null ? null : $this->connections->projectOf($region->id, self::SERVICE, $group->project_id)])->save();
            $this->syncMembers($group, $cloud);
            $this->tell($group, "Autoscale group {$group->name} is ready", "It keeps {$group->min_members} to {$group->max_members} machines behind {$group->publicIp->address}.", 'success');
        } catch (Throwable $error) {
            if (! $error instanceof ProviderError) {
                report($error);
            }
            $this->fail($group, $error->getMessage());
        }
    }

    /** @return bool false when the cloud no longer has the group */
    private function syncMembers(AutoscaleGroup $group, CloudProvider $cloud): bool
    {
        $remote = $cloud->autoscaleGroup((string) $group->provider_group_id);
        if ($remote === null) {
            return false;
        }
        $live = collect($remote->members)->reject(fn ($m) => in_array(strtolower($m->state), ['destroyed', 'expunging', 'error'], true))->keyBy('id');
        $known = AutoscaleMember::query()->where('autoscale_group_id', $group->id)->whereNull('removed_at')->get()->keyBy('provider_vm_id');
        foreach ($live as $id => $m) {
            $row = $known->get($id);
            $row === null
                ? AutoscaleMember::query()->create(['autoscale_group_id' => $group->id, 'provider_vm_id' => $id, 'name' => $m->name, 'state' => $m->state, 'private_ip' => $m->privateIp, 'joined_at' => now()])
                : $row->forceFill(['state' => $m->state, 'private_ip' => $m->privateIp ?? $row->private_ip])->save();
        }
        AutoscaleMember::query()->whereIn('id', $known->reject(fn ($row, $id) => $live->has($id))->pluck('id'))->update(['removed_at' => now()]);
        $state = $remote->state === 'disabled' ? 'paused' : 'active';
        if ($group->status !== $state && in_array($group->status, ['active', 'paused'], true)) {
            $group->forceFill(['status' => $state])->save();
        }

        return true;
    }

    private function finishDelete(AutoscaleGroup $group): void
    {
        AutoscaleMember::query()->where('autoscale_group_id', $group->id)->whereNull('removed_at')->update(['removed_at' => now()]);
        $group->forceFill(['status' => 'deleted', 'pending_operation' => null, 'deleted_at' => now()])->save();
        $lb = $group->loadBalancer;
        if ($group->owns_load_balancer && $lb !== null && in_array($lb->status, ['adding', 'active'], true)) {
            try {
                $this->loadBalancers->delete($lb);
            } catch (Throwable $e) {
                report($e);   // left on the IP: the customer can remove it there
            }
        }
    }

    private function fail(AutoscaleGroup $group, string $message): void
    {
        $group->forceFill(['status' => 'failed', 'pending_operation' => null, 'failure_message' => mb_substr($message, 0, 500)])->save();
        $lb = $group->loadBalancer;
        if ($group->owns_load_balancer && $lb !== null && in_array($lb->status, ['adding', 'active'], true)) {
            try {
                $this->loadBalancers->delete($lb);
            } catch (Throwable) {
            }
        }
        $this->tell($group, "Couldn't create autoscale group {$group->name}", $group->failure_message ?? '', 'danger');
    }

    private function ready(AutoscaleGroup $group): void
    {
        if (! in_array($group->status, ['active', 'paused'], true) || $group->provider_group_id === null) {
            throw new ConflictHttpException('The group can be changed once it is ready and not busy.');
        }
    }

    /** Runs a cloud operation after the response; the group shows as busy until it ends, and the error is kept. */
    private function inBackground(AutoscaleGroup $group, string $operation, Closure $work, string $status = 'updating'): void
    {
        $was = $group->status;
        $group->forceFill(['status' => $status, 'pending_operation' => $operation, 'failure_message' => null])->save();
        Background::run(function () use ($group, $operation, $work, $was): void {
            try {
                $work($this->cloud($group));
                $group->forceFill(['pending_operation' => null])->save();
            } catch (Throwable $error) {
                if (! $error instanceof ProviderError) {
                    report($error);
                }
                $group->forceFill(['status' => $was, 'pending_operation' => null, 'failure_message' => mb_substr("Couldn't {$operation}: ".$error->getMessage(), 0, 500)])->save();
            }
        });
    }

    /** @param  'success'|'danger'  $level */
    private function tell(AutoscaleGroup $group, string $title, string $body, string $level): void
    {
        $user = $group->created_by === null ? null : User::query()->find($group->created_by);
        if ($user !== null) {
            app(Notifier::class)->toUser($user, new PortalMessage(Category::Resources, $title, $body, "/autoscale-groups/{$group->id}", $level, $group->organization_id));
        }
    }
}
