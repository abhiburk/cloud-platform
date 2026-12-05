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
use Modules\Compute\Domain\Machine;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\LoadBalancer;
use Modules\Network\Domain\LoadBalancerMember;
use Modules\Network\Domain\PortForwardingRule;
use Modules\Network\Domain\PublicIp;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Load balancers on extra public IPs (docs/NETWORKING.md, N3): a public port shared by machines of the IP's network.
 * The balancer is a job; once active its machines are assigned (another job); machines join and leave later by jobs.
 * Settled when read and by platform:networks:sync. Free: the IP is billed.
 */
final class LoadBalancers
{
    public const int MAX_PER_IP = 10;

    public const string SERVICE = 'load_balancers';

    public function __construct(private Connections $connections, private PublicIps $ips, private Ordering $ordering, private BillableResources $billing) {}

    /** What a load balancer costs per hour (Cloud services → Load balancers); null: free. */
    public static function price(): ?PriceReference
    {
        $extraId = CloudServiceCharge::query()->where('service_key', self::SERVICE)->where('unit', 'lb_hour')->value('extra_id');
        $extra = $extraId === null ? null : Extra::query()->whereKey($extraId)->where('is_enabled', true)->first();

        return $extra?->priceReference();
    }

    public static function offered(): bool
    {
        return CloudService::query()->where('key', self::SERVICE)->where('is_enabled', true)->exists();
    }

    /**
     * @param  array{name: string, algorithm: 'roundrobin'|'leastconn'|'source', protocol: 'tcp'|'udp', public_port: int, private_port: int, virtual_machine_ids: list<string>}  $input
     */
    public function create(PublicIp $ip, array $input, ?string $userId): LoadBalancer
    {
        $ip = $this->ips->settle($ip);
        if (! $ip->takesRules()) {
            throw ValidationException::withMessages(['public_port' => 'Load balancers go on an extra IP without static NAT: a static NAT IP sends its machine all ports.']);
        }
        if ($ip->status !== 'ready' || $ip->pending_operation !== null) {
            throw new ConflictHttpException('The public IP is not ready for rules yet. Try again in a moment.');
        }
        if (! self::offered()) {
            throw new ConflictHttpException('Load balancers are not offered yet.');
        }
        $machines = $this->machines($ip, $input['virtual_machine_ids']);
        $price = self::price();
        if ($price !== null) {
            $profile = BillingProfile::query()->where('organization_id', $ip->organization_id)->firstOrFail();
            $price = $this->ordering->first($profile, [$price]) ?? throw ValidationException::withMessages(['public_port' => 'Load balancers are not offered right now.']);
            $this->ordering->check($profile, [$price], null);
        }

        return DB::transaction(function () use ($ip, $input, $userId, $machines, $price): LoadBalancer {
            PublicIp::query()->whereKey($ip->id)->lockForUpdate()->first();
            $live = LoadBalancer::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'active'])->get();
            if ($live->count() >= self::MAX_PER_IP) {
                throw ValidationException::withMessages(['public_port' => 'A public IP has at most '.self::MAX_PER_IP.' load balancers.']);
            }
            if ($live->contains(fn (LoadBalancer $l): bool => $l->name === $input['name'])) {
                throw ValidationException::withMessages(['name' => 'This IP already has a load balancer with this name.']);
            }
            $forwarded = PortForwardingRule::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'active'])->where('public_start', '<=', $input['public_port'])->where('public_end', '>=', $input['public_port'])->exists();
            if ($forwarded || $live->contains(fn (LoadBalancer $l): bool => $l->public_port === $input['public_port'])) {
                throw ValidationException::withMessages(['public_port' => "Public port {$input['public_port']} is already in use on this IP."]);
            }
            try {
                $job = $this->cloud($ip)->createLoadBalancer((string) $ip->provider_ip_id, $input['name'], $input['algorithm'], $input['protocol'], $input['public_port'], $input['private_port'], $this->ips->tierOf($ip));
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['public_port' => $error->getMessage()]);
            }
            $lb = LoadBalancer::query()->create(['organization_id' => $ip->organization_id, 'public_ip_id' => $ip->id, 'name' => $input['name'], 'algorithm' => $input['algorithm'],
                'protocol' => $input['protocol'], 'public_port' => $input['public_port'], 'private_port' => $input['private_port'], 'status' => 'adding',
                'provider_lb_id' => $job->resourceId, 'provider_job_id' => $job->id, 'created_by' => $userId, 'price_reference' => $price?->toArray()]);
            foreach ($machines as $machine) {
                LoadBalancerMember::query()->create(['load_balancer_id' => $lb->id, 'machine_id' => $machine->id, 'status' => 'waiting']);
            }

            return $lb;
        });
    }

    /** Renames the balancer and sets its algorithm (CloudStack's updateLoadBalancerRule); ports stay as made. */
    public function update(LoadBalancer $lb, string $name, string $algorithm): LoadBalancer
    {
        $lb = $this->settle($lb);
        $this->ready($lb);

        return DB::transaction(function () use ($lb, $name, $algorithm): LoadBalancer {
            PublicIp::query()->whereKey($lb->public_ip_id)->lockForUpdate()->first();
            if (LoadBalancer::query()->where('public_ip_id', $lb->public_ip_id)->whereIn('status', ['adding', 'active'])->whereKeyNot($lb->id)->where('name', $name)->exists()) {
                throw ValidationException::withMessages(['name' => 'This IP already has a load balancer with this name.']);
            }
            try {
                $this->cloud($lb->publicIp)->updateLoadBalancer((string) $lb->provider_lb_id, $name, $algorithm);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['name' => $error->getMessage()]);
            }
            $lb->forceFill(['name' => $name, 'algorithm' => $algorithm])->save();

            return $lb;
        });
    }

    public function delete(LoadBalancer $lb): LoadBalancer
    {
        $lb = $this->settle($lb);
        if ($lb->status !== 'active' || $lb->provider_job_id !== null || $lb->stickiness_job_id !== null) {
            throw new ConflictHttpException("This load balancer is {$lb->status}; it can't be deleted now.");
        }
        try {
            $job = $this->cloud($lb->publicIp)->deleteLoadBalancer((string) $lb->provider_lb_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $lb->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $lb;
    }

    public function addMachine(LoadBalancer $lb, string $machineId): LoadBalancerMember
    {
        $lb = $this->settle($lb);
        $this->ready($lb);
        $machine = $this->machines($lb->publicIp, [$machineId])[0];
        if ($lb->members()->where('machine_id', $machine->id)->whereNotIn('status', ['removed', 'failed'])->exists()) {
            throw ValidationException::withMessages(['virtual_machine_id' => "{$machine->name} is already behind this load balancer."]);
        }
        try {
            $job = $this->cloud($lb->publicIp)->assignToLoadBalancer((string) $lb->provider_lb_id, [(string) $machine->provider_vm_id]);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['virtual_machine_id' => $error->getMessage()]);
        }

        return LoadBalancerMember::query()->create(['load_balancer_id' => $lb->id, 'machine_id' => $machine->id, 'status' => 'adding', 'provider_job_id' => $job->id]);
    }

    public function removeMachine(LoadBalancer $lb, string $machineId): LoadBalancerMember
    {
        $lb = $this->settle($lb);
        $this->ready($lb);
        $member = $lb->members()->where('machine_id', $machineId)->where('status', 'active')->first() ?? throw new ConflictHttpException('That machine is not active behind this load balancer.');
        $vm = (string) Machine::query()->whereKey($machineId)->value('provider_vm_id');
        try {
            $job = $this->cloud($lb->publicIp)->removeFromLoadBalancer((string) $lb->provider_lb_id, [$vm]);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $member->forceFill(['status' => 'removing', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $member;
    }

    /**
     * Sets the balancer's sticky sessions, or turns them off (null). CloudStack keeps one policy per balancer: a change
     * removes the old one first (a job), then creates the new one when that is done (settle).
     *
     * @param  array{method: 'LbCookie'|'AppCookie'|'SourceBased', params: array<string, string>}|null  $policy
     */
    public function configureStickiness(LoadBalancer $lb, ?array $policy): LoadBalancer
    {
        $lb = $this->settle($lb);
        $this->ready($lb);
        if ($lb->stickiness_job_id !== null) {
            throw new ConflictHttpException('Its stickiness is being changed. Try again in a moment.');
        }
        if ($lb->provider_stickiness_id === null && $policy === null) {
            return $lb;
        }
        try {
            if ($lb->provider_stickiness_id !== null) {
                $job = $this->cloud($lb->publicIp)->deleteStickinessPolicy($lb->provider_stickiness_id);
                $lb->forceFill(['stickiness_status' => 'removing', 'stickiness_job_id' => $job->id, 'stickiness_wanted' => $policy, 'stickiness_failure' => null])->save();
            } else {
                $this->applyStickiness($lb, $policy);
            }
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['method' => $error->getMessage()]);
        }

        return $lb;
    }

    /** @param  array{method: string, params: array<string, string>}|null  $policy */
    private function applyStickiness(LoadBalancer $lb, ?array $policy): void
    {
        if ($policy === null) {
            $lb->forceFill(['stickiness' => null, 'stickiness_wanted' => null, 'provider_stickiness_id' => null, 'stickiness_status' => null, 'stickiness_job_id' => null])->save();

            return;
        }
        $job = $this->cloud($lb->publicIp)->createStickinessPolicy((string) $lb->provider_lb_id, $policy['method'], "{$lb->name}-sticky", $policy['params']);
        $lb->forceFill(['stickiness' => $policy, 'stickiness_wanted' => null, 'provider_stickiness_id' => $job->resourceId ?: null, 'stickiness_status' => 'applying',
            'stickiness_job_id' => $job->id, 'stickiness_failure' => null])->save();
    }

    private function settleStickiness(LoadBalancer $lb, CloudProvider $cloud): void
    {
        if ($lb->stickiness_job_id === null || ! ($job = $cloud->job($lb->stickiness_job_id))->isFinished()) {
            return;
        }
        $ok = $job->status === 'succeeded';
        $failure = $ok ? null : mb_substr((string) $job->error, 0, 500);
        if ($lb->stickiness_status === 'removing') {
            if (! $ok) {
                $lb->forceFill(['stickiness_status' => 'active', 'stickiness_job_id' => null, 'stickiness_wanted' => null, 'stickiness_failure' => $failure])->save();

                return;
            }
            $wanted = $lb->stickiness_wanted;
            $lb->forceFill(['stickiness' => null, 'provider_stickiness_id' => null, 'stickiness_status' => null, 'stickiness_job_id' => null])->save();
            try {
                $this->applyStickiness($lb, $wanted);
            } catch (ProviderError $error) {
                $lb->forceFill(['stickiness_wanted' => null, 'stickiness_failure' => mb_substr($error->getMessage(), 0, 500)])->save();
            }

            return;
        }
        $lb->forceFill($ok ? ['stickiness_status' => 'active', 'stickiness_job_id' => null, 'provider_stickiness_id' => $lb->provider_stickiness_id ?? $job->resourceId]
            : ['stickiness' => null, 'provider_stickiness_id' => null, 'stickiness_status' => null, 'stickiness_job_id' => null, 'stickiness_failure' => $failure])->save();
    }

    /** Moves the balancer and its machines along. */
    public function settle(LoadBalancer $lb): LoadBalancer
    {
        $cloud = $this->cloud($lb->publicIp);
        if ($lb->provider_job_id !== null && ($job = $cloud->job($lb->provider_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            $was = $lb->status;
            $lb->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                'status' => $was === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'deleted' : 'active'),
                ...($ok && $was === 'adding' ? ['active_at' => now()] : []), ...($ok && $was === 'deleting' ? ['removed_at' => now()] : [])])->save();
            $user = $was !== 'adding' || $lb->created_by === null ? null : User::query()->find($lb->created_by);
            if ($user !== null) {
                $address = (string) $lb->publicIp->address;
                app(Notifier::class)->toUser($user, $ok
                    ? new PortalMessage(Category::Resources, "Load balancer {$lb->name} is ready", "It spreads traffic on {$address} across its machines.", "/public-ips/{$lb->public_ip_id}", 'success',
                        $lb->organization_id, template: 'load_balancer.ready', vars: ['load_balancer' => $lb->name, 'ip' => $address])
                    : new PortalMessage(Category::Resources, "Couldn't create load balancer {$lb->name}", (string) $lb->failure_message, "/public-ips/{$lb->public_ip_id}", 'danger',
                        $lb->organization_id, template: 'load_balancer.failed', vars: ['load_balancer' => $lb->name, 'error' => (string) $lb->failure_message]));
            }
            if (in_array($lb->status, ['deleted', 'failed'], true)) {
                $lb->members()->whereNotIn('status', ['removed', 'failed'])->update(['status' => 'removed', 'provider_job_id' => null]);
            }
        }
        $this->settleStickiness($lb, $cloud);
        // Machines destroyed meanwhile leave it (CloudStack drops them).
        $lb->members()->whereNotIn('status', ['removed', 'failed'])->whereIn('machine_id', Machine::query()->select('id')->where('status', 'destroyed'))->update(['status' => 'removed', 'provider_job_id' => null]);
        foreach ($lb->members()->whereIn('status', ['adding', 'removing'])->whereNotNull('provider_job_id')->get() as $member) {
            $job = $cloud->job((string) $member->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                $member->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                    'status' => $member->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'removed' : 'active')])->save();
            }
        }
        $this->syncBilling($lb);
        // Active: assign the machines chosen with it, in one job.
        $waiting = $lb->status === 'active' ? $lb->members()->where('status', 'waiting')->get() : collect();
        if ($waiting->isNotEmpty()) {
            $vms = array_values(array_map(strval(...), Machine::query()->whereIn('id', $waiting->pluck('machine_id'))->pluck('provider_vm_id')->all()));
            try {
                $job = $cloud->assignToLoadBalancer((string) $lb->provider_lb_id, $vms);
                LoadBalancerMember::query()->whereIn('id', $waiting->pluck('id'))->update(['status' => 'adding', 'provider_job_id' => $job->id]);
            } catch (ProviderError $error) {
                LoadBalancerMember::query()->whereIn('id', $waiting->pluck('id'))->update(['status' => 'failed', 'failure_message' => mb_substr($error->getMessage(), 0, 500)]);
            }
        }

        return $lb;
    }

    public function settleAll(): int
    {
        $open = LoadBalancer::query()->with('publicIp.network')->where(fn ($q) => $q->whereNotNull('provider_job_id')->orWhereNotNull('stickiness_job_id')
            ->orWhere(fn ($b) => $b->whereNotNull('price_reference')->where(fn ($x) => $x->where(fn ($y) => $y->where('status', 'active')->whereNull('billed_at'))
                ->orWhere(fn ($y) => $y->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at'))))
            ->orWhereHas('members', fn ($m) => $m->whereIn('status', ['waiting', 'adding', 'removing'])))->limit(500)->get();
        foreach ($open as $lb) {
            try {
                $this->settle($lb);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $open->count();
    }

    /** Billed per hour from when it is active until it is deleted (when priced at creation). */
    private function syncBilling(LoadBalancer $lb): void
    {
        $reference = $lb->price_reference;
        if ($reference === null) {
            return;
        }
        try {
            $activeAt = $lb->active_at;
            if ($lb->billed_at === null && $activeAt !== null) {
                $lb->loadMissing('publicIp.network');
                $profile = BillingProfile::query()->where('organization_id', $lb->organization_id)->firstOrFail();
                $this->billing->register($profile, 'network.load_balancer', $lb->id, $reference['offering'], "Load balancer {$lb->name} ({$lb->publicIp->address}:{$lb->public_port})", $activeAt,
                    ['public_ip' => (string) $lb->publicIp->address, 'network' => $lb->publicIp->network->name, 'project_id' => $lb->publicIp->network->project_id], $reference['billing_cycle'], $reference['quantity'] ?? '1');
                $lb->forceFill(['billed_at' => now()])->save();
            }
            if ($lb->status === 'deleted' && $lb->billed_at !== null && $lb->billing_ended_at === null) {
                $this->billing->terminate('network.load_balancer', $lb->id, $lb->removed_at ?? now());
                $lb->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:networks:sync tries again
        }
    }

    private function ready(LoadBalancer $lb): void
    {
        if ($lb->status !== 'active' || $lb->provider_job_id !== null) {
            throw new ConflictHttpException('The load balancer is not ready yet. Try again in a moment.');
        }
    }

    /**
     * @param  list<string>  $ids
     * @return list<Machine>
     */
    private function machines(PublicIp $ip, array $ids): array
    {
        $found = Machine::query()->where('organization_id', $ip->organization_id)->where('network_id', $ip->network_id)->whereIn('status', ['running', 'stopped'])->whereIn('id', $ids)->get();
        if ($found->count() !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['virtual_machine_ids' => 'Choose machines on this IP\'s network.']);
        }

        return array_values($found->all());
    }

    private function cloud(PublicIp $ip): CloudProvider
    {
        return $this->connections->forRegion($ip->network->region_id, 'public_ips');
    }
}
