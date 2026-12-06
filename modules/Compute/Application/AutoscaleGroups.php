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
use Modules\Compute\Domain\AutoscaleGroup;
use Modules\Compute\Domain\AutoscaleMember;
use Modules\Compute\Domain\SshKey;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\AutoscaleRule;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\CreateAutoscaleGroup;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Application\LoadBalancers;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\PublicIp;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Autoscale groups (docs/MACHINE_AUTOSCALING.md). Made in two steps: its load balancer (an ordinary one, billed as
 * such, on an extra IP of the network), then, once that is active, the group in the cloud (platform:autoscale:sync).
 * CloudStack's operations take several jobs each, so they run after the response; the group shows as updating.
 */
final readonly class AutoscaleGroups
{
    public const string SERVICE = 'virtual_machines';

    public const int DEFAULT_DISK_GB = 30;

    public function __construct(private Connections $connections, private Quotas $quotas, private Ordering $ordering, private LoadBalancers $loadBalancers) {}

    /**
     * @param  array{name: string, project_id: string, network_id: string, public_ip_id: string, public_port: int, private_port: int, algorithm: 'roundrobin'|'leastconn'|'source',
     *     size_id: string, image_id: string, ssh_key_id?: string|null, boot_disk_gb?: int|null, min_members: int, max_members: int,
     *     scale_up: array{metric: 'cpu'|'memory', threshold: int, minutes: int}, scale_down: array{metric: 'cpu'|'memory', threshold: int, minutes: int}}  $input
     */
    public function create(Organization $organization, User $user, array $input): AutoscaleGroup
    {
        $network = Network::query()->where('organization_id', $organization->id)->where('status', NetworkStatus::Implemented)->whereIn('kind', ['isolated', 'vpc_tier'])
            ->find($input['network_id']) ?? throw ValidationException::withMessages(['network_id' => 'Choose one of your isolated networks or VPC tiers that is ready.']);
        $region = Region::query()->offered()->find($network->region_id) ?? throw ValidationException::withMessages(['network_id' => "This network's region is not offered."]);
        $ip = PublicIp::query()->where('organization_id', $organization->id)->where('network_id', $network->id)->where('status', 'ready')->find($input['public_ip_id']);
        if ($ip === null || ! $ip->takesRules()) {
            throw ValidationException::withMessages(['public_ip_id' => 'Choose an extra public IP of this network without static NAT.']);
        }
        $size = Size::query()->offered()->find($input['size_id']) ?? throw ValidationException::withMessages(['size_id' => 'Choose one of the offered plans.']);
        $offering = $size->offeringIn($region->id);
        if ($offering === null || $size->is_custom || $offering->isCustom()) {
            throw ValidationException::withMessages(['size_id' => "{$size->name} can't be used for autoscaling in {$region->name}. Choose a fixed plan."]);
        }
        $image = Image::query()->offered()->usableBy($organization->id)->find($input['image_id']);
        $template = $image?->offeringIn($region->id);
        if ($image === null || $template === null) {
            throw ValidationException::withMessages(['image_id' => "Choose one of the images available in {$region->name}."]);
        }
        if ($image->licence_extra_id !== null) {
            throw ValidationException::withMessages(['image_id' => 'Images with a licence (Windows) are not available for autoscaling.']);
        }
        $key = ($input['ssh_key_id'] ?? null) === null ? null : (SshKey::query()->where('organization_id', $organization->id)
            ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $input['project_id']))->find($input['ssh_key_id'])
            ?? throw ValidationException::withMessages(['ssh_key_id' => 'Choose one of the SSH keys of this project or the whole organization.']));
        [$min, $max] = [(int) $input['min_members'], (int) $input['max_members']];
        if ($min < 1 || $max > AutoscaleGroup::MAX_MEMBERS || $max < $min) {
            throw ValidationException::withMessages(['max_members' => 'Choose a minimum of at least 1 and a maximum of up to '.AutoscaleGroup::MAX_MEMBERS.', not below the minimum.']);
        }
        $diskGb = $size->disk_gb > 0 ? null : (int) ($input['boot_disk_gb'] ?? self::DEFAULT_DISK_GB);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $prices = $this->prices($profile, $size, $region->id, $diskGb ?? 0);
        $this->ordering->check($profile, self::parts($prices, $max, $diskGb ?? 0), null);   // it may grow to its maximum

        $group = DB::transaction(function () use ($organization, $user, $input, $network, $ip, $size, $image, $key, $diskGb, $min, $max, $prices): AutoscaleGroup {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time
            $this->quotas->check($organization->id, $input['project_id'], $network->region_id, ['compute.autoscale_groups' => 1], 'name');
            $this->quotas->check($organization->id, $input['project_id'], $network->region_id,
                ['compute.machines' => $max, 'compute.vcpus' => $max * $size->cpu, 'compute.memory_gb' => $max * ComputeQuotas::memoryGb($size->memory_mb)], 'max_members');
            if (AutoscaleGroup::query()->where('organization_id', $organization->id)->where('name', $input['name'])->whereNotIn('status', ['deleted', 'failed'])->exists()) {
                throw ValidationException::withMessages(['name' => 'You already have an autoscale group with this name.']);
            }

            return AutoscaleGroup::query()->create(['organization_id' => $organization->id, 'project_id' => $input['project_id'], 'region_id' => $network->region_id,
                'network_id' => $network->id, 'public_ip_id' => $ip->id, 'name' => $input['name'], 'status' => 'creating', 'size_id' => $size->id, 'image_id' => $image->id,
                'ssh_key_id' => $key?->id, 'ssh_key_name' => $key?->name, 'boot_disk_gb' => $diskGb, 'min_members' => $min, 'max_members' => $max,
                'scale_up_metric' => $input['scale_up']['metric'], 'scale_up_threshold' => $input['scale_up']['threshold'], 'scale_up_minutes' => $input['scale_up']['minutes'],
                'scale_down_metric' => $input['scale_down']['metric'], 'scale_down_threshold' => $input['scale_down']['threshold'], 'scale_down_minutes' => $input['scale_down']['minutes'],
                'price_reference' => $prices['member']->toArray(), 'disk_price_reference' => $prices['disk']?->toArray(), 'created_by' => $user->id]);
        });
        try {
            $lb = $this->loadBalancers->create($ip, ['name' => mb_substr($group->name, 0, 63), 'algorithm' => $input['algorithm'], 'protocol' => 'tcp',
                'public_port' => $input['public_port'], 'private_port' => $input['private_port'], 'virtual_machine_ids' => []], $user->id);
        } catch (Throwable $error) {
            $group->forceFill(['status' => 'failed', 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
            throw $error;
        }
        $group->forceFill(['load_balancer_id' => $lb->id])->save();

        return $group;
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
     * New bounds and rules. A larger maximum is checked against the limits and the balance.
     *
     * @param  array{metric: 'cpu'|'memory', threshold: int, minutes: int}  $up
     * @param  array{metric: 'cpu'|'memory', threshold: int, minutes: int}  $down
     */
    public function update(AutoscaleGroup $group, int $min, int $max, array $up, array $down): AutoscaleGroup
    {
        $this->ready($group);
        if ($min < 1 || $max > AutoscaleGroup::MAX_MEMBERS || $max < $min) {
            throw ValidationException::withMessages(['max_members' => 'Choose a minimum of at least 1 and a maximum of up to '.AutoscaleGroup::MAX_MEMBERS.', not below the minimum.']);
        }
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
        $group->forceFill(['min_members' => $min, 'max_members' => $max, 'scale_up_metric' => $up['metric'], 'scale_up_threshold' => $up['threshold'], 'scale_up_minutes' => $up['minutes'],
            'scale_down_metric' => $down['metric'], 'scale_down_threshold' => $down['threshold'], 'scale_down_minutes' => $down['minutes']])->save();
        $this->inBackground($group, 'update', function (CloudProvider $cloud) use ($group, $was): void {
            $cloud->updateAutoscaleGroup((string) $group->provider_group_id, $group->min_members, $group->max_members, self::rule($group, true), self::rule($group, false));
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

    public static function rule(AutoscaleGroup $group, bool $up): AutoscaleRule
    {
        return $up ? new AutoscaleRule($group->scale_up_metric, 'GT', $group->scale_up_threshold, $group->scale_up_minutes * 60)
            : new AutoscaleRule($group->scale_down_metric, 'LT', $group->scale_down_threshold, $group->scale_down_minutes * 60);
    }

    private function make(AutoscaleGroup $group, string $lbRuleId): void
    {
        try {
            $region = Region::query()->findOrFail($group->region_id);
            $cloud = $this->connections->forOrganization($region->id, self::SERVICE, $group->organization_id, $group->project_id);
            $id = $cloud->createAutoscaleGroup(new CreateAutoscaleGroup($group->name, (string) $region->provider_zone_id,
                (string) $group->size->offeringIn($region->id)?->offering_id, (string) $group->image->offeringIn($region->id)?->offering_id,
                $group->network->provider_network_id, $lbRuleId, $group->min_members, $group->max_members, self::rule($group, true), self::rule($group, false),
                $group->ssh_key_id === null ? null : SshKey::query()->find($group->ssh_key_id)?->public_key, $group->boot_disk_gb));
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
        if ($lb !== null && in_array($lb->status, ['adding', 'active'], true)) {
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
        if ($lb !== null && in_array($lb->status, ['adding', 'active'], true)) {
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
