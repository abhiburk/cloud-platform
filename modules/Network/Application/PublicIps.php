<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Compute\Domain\Machine;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\FirewallRule;
use Modules\Network\Domain\LoadBalancer;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\PortForwardingRule;
use Modules\Network\Domain\PublicIp;
use Modules\Network\Events\PublicIpReady;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Public IPs and firewall rules (docs/NETWORKING.md, N2). A machine's public IPv4: an IP acquired on its network (a
 * job), pointed at it by static NAT, with its sign-in port opened from anywhere (a firewall rule job); inbound traffic
 * is refused unless a rule allows it. Released when the machine is destroyed. Settled on read and by
 * platform:networks:sync. Billed with the machine (its IPv4 price).
 */
final class PublicIps
{
    public const int MAX_RULES = 50;

    public function __construct(private Connections $connections, private BillableResources $billing, private Ordering $ordering, private Quotas $quotas) {}

    /** Acquires an IP on the machine's network for it; failures are recorded on the IP, the machine keeps running. */
    public function forMachine(string $organizationId, Network $network, string $machineId, string $providerVmId, int $signInPort): PublicIp
    {
        $ip = PublicIp::query()->create(['organization_id' => $organizationId, 'network_id' => $network->id, 'machine_id' => $machineId, 'status' => 'acquiring',
            'pending_operation' => 'acquire', 'provider_vm_id' => $providerVmId, 'open_port' => $signInPort]);
        try {
            $job = $this->connections->forOwner($network->region_id, 'public_ips', $organizationId, $network->provider_account, $network->provider_project)->acquirePublicIp((string) $network->provider_network_id);
            $ip->forceFill(['provider_ip_id' => $job->resourceId, 'provider_job_id' => $job->id])->save();
        } catch (ProviderError $error) {
            $ip->forceFill(['status' => 'failed', 'pending_operation' => null, 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
        }

        return $ip;
    }

    /**
     * An extra IP on an isolated network (docs/NETWORKING.md, N3): billed per IP, hourly at the public IPv4 price, from
     * acquire to release; used for port forwarding (and load balancing) to the network's machines.
     */
    public function acquire(Organization $organization, User $user, Network $network): PublicIp
    {
        $tier = $network->kind === 'vpc_tier';
        if (! in_array($network->kind, ['isolated', 'vpc_tier'], true) || ! in_array($network->status, [NetworkStatus::Allocated, NetworkStatus::Implemented], true)) {
            throw ValidationException::withMessages(['network' => 'Public IPs are acquired on an isolated network or a VPC tier that is in use or ready.']);
        }
        $vpc = $tier ? $network->vpc()->first() : null;
        if ($tier && ($vpc === null || $vpc->status->value !== 'ready')) {
            throw ValidationException::withMessages(['network' => 'The tier\'s VPC is not ready.']);
        }
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $price = $this->ordering->first($profile, Extra::offered(Extra::PUBLIC_IPV4)?->candidates(BillingCycle::hourly(), 1) ?? [])
            ?? throw ValidationException::withMessages(['network' => 'Public IPv4 addresses are not offered right now.']);
        $this->ordering->check($profile, [$price], null);

        return DB::transaction(function () use ($organization, $user, $network, $price, $vpc): PublicIp {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time per organization
            $this->quotas->check($organization->id, $network->project_id, $network->region_id, ['network.public_ipv4' => 1], 'network');
            try {
                // A VPC's IP is acquired on the VPC and serves this tier (its rules name the tier).
                // The IP joins its network's (or VPC's) account.
                $owned = $this->connections->forOwner($network->region_id, 'public_ips', $organization->id, $vpc !== null ? $vpc->provider_account : $network->provider_account,
                    $vpc !== null ? $vpc->provider_project : $network->provider_project);
                $job = $vpc !== null ? $owned->acquireVpcPublicIp($vpc->provider_vpc_id) : $owned->acquirePublicIp((string) $network->provider_network_id);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['network' => $error->getMessage()]);
            }

            return PublicIp::query()->create(['organization_id' => $organization->id, 'network_id' => $network->id, 'status' => 'acquiring', 'pending_operation' => 'acquire',
                'provider_ip_id' => $job->resourceId, 'provider_job_id' => $job->id, 'price_reference' => $price->toArray(), 'created_by' => $user->id]);
        });
    }

    /** Gives an extra IP back: its rules go with it, its charges stop. */
    public function release(PublicIp $ip): PublicIp
    {
        $ip = $this->settle($ip);
        if (! $ip->isExtra()) {
            throw new ConflictHttpException($ip->source_nat ? 'This is the network\'s outbound address: it goes when the network is deleted.' : 'This is a machine\'s own IP: it is released when the machine is destroyed.');
        }
        if ($ip->status !== 'ready' || $ip->pending_operation !== null) {
            throw new ConflictHttpException("This IP is {$ip->status}; it can't be released now.");
        }
        try {
            $job = $this->cloud($ip->network)->releasePublicIp((string) $ip->provider_ip_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $ip->forceFill(['status' => 'releasing', 'pending_operation' => 'release', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $ip;
    }

    /**
     * Points an extra IP at one machine of its network (static NAT, as CloudStack): all its ports go to that machine,
     * so the IP then takes firewall rules only. Not while it has port forwarding or load balancers, nor for a machine
     * that already has a public IP.
     */
    public function enableStaticNat(PublicIp $ip, string $machineId): PublicIp
    {
        $ip = $this->settle($ip);
        if (! $ip->isExtra()) {
            throw ValidationException::withMessages(['virtual_machine_id' => $ip->source_nat ? 'The network\'s outbound address can\'t point at one machine (static NAT): forward ports instead.' : 'A machine\'s own IP already points at its machine.']);
        }
        if ($ip->status !== 'ready' || $ip->pending_operation !== null) {
            throw new ConflictHttpException('The public IP is not ready yet. Try again in a moment.');
        }
        if ($ip->machine_id !== null) {
            throw ValidationException::withMessages(['virtual_machine_id' => 'Static NAT is already on for this IP. Turn it off first.']);
        }
        if (PortForwardingRule::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'active'])->exists()
            || LoadBalancer::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'active'])->exists()) {
            throw ValidationException::withMessages(['virtual_machine_id' => 'Remove its port forwarding and load balancers first: with static NAT the machine gets every port.']);
        }
        $machine = Machine::query()->where('organization_id', $ip->organization_id)->where('network_id', $ip->network_id)->whereIn('status', ['running', 'stopped'])
            ->find($machineId) ?? throw ValidationException::withMessages(['virtual_machine_id' => 'Choose a machine on this IP\'s network.']);
        if ($this->ofMachine($machine->id) !== null) {
            throw ValidationException::withMessages(['virtual_machine_id' => "{$machine->name} already has a public IP."]);
        }
        try {
            $this->cloud($ip->network)->enableStaticNat((string) $ip->provider_ip_id, (string) $machine->provider_vm_id, (string) $ip->network->provider_network_id);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['virtual_machine_id' => $error->getMessage()]);
        }
        $ip->forceFill(['machine_id' => $machine->id, 'provider_vm_id' => $machine->provider_vm_id, 'failure_message' => null])->save();
        if ($ip->address !== null) {
            PublicIpReady::dispatch($machine->id, $ip->address);
        }

        return $ip;
    }

    /** Stops an extra IP's static NAT: the IP stays, ready for port forwarding and load balancing again. */
    public function disableStaticNat(PublicIp $ip): PublicIp
    {
        $ip = $this->settle($ip);
        if (! $ip->isExtra() || $ip->machine_id === null) {
            throw new ConflictHttpException('Static NAT is not on for this IP.');
        }
        if ($ip->status !== 'ready' || $ip->pending_operation !== null) {
            throw new ConflictHttpException('The public IP is busy. Try again in a moment.');
        }
        try {
            $job = $this->cloud($ip->network)->disableStaticNat((string) $ip->provider_ip_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $ip->forceFill(['pending_operation' => 'disable_nat', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $ip;
    }

    /** A VPC IP's tier, named in its rules' calls (CloudStack binds the IP to it); null for an isolated network's IP. */
    public function tierOf(PublicIp $ip): ?string
    {
        return $ip->network->kind === 'vpc_tier' ? (string) $ip->network->provider_network_id : null;
    }

    /** The machine shows no public IP once its static NAT IP is gone. */
    private function forgetMachineAddress(PublicIp $ip): void
    {
        if ($ip->machine_id !== null && $ip->address !== null) {
            Machine::query()->whereKey($ip->machine_id)->where('public_ip', $ip->address)->update(['public_ip' => null]);
        }
    }

    /**
     * Public ports of an extra IP → the same number of ports on a machine of its network.
     *
     * @param  array{protocol: 'tcp'|'udp', public_start: int, public_end: int|null, private_start: int, private_end?: int|null, virtual_machine_id: string}  $input
     */
    public function addForward(PublicIp $ip, array $input, ?string $userId): PortForwardingRule
    {
        $ip = $this->settle($ip);
        if (! $ip->takesRules()) {
            throw ValidationException::withMessages(['public_start' => 'A static NAT IP sends its machine all ports: add firewall rules instead.']);
        }
        if ($ip->status !== 'ready' || $ip->pending_operation !== null) {
            throw new ConflictHttpException('The public IP is not ready for rules yet. Try again in a moment.');
        }
        $machine = Machine::query()->where('organization_id', $ip->organization_id)->where('network_id', $ip->network_id)->whereIn('status', ['running', 'stopped'])
            ->find($input['virtual_machine_id']) ?? throw ValidationException::withMessages(['virtual_machine_id' => 'Choose a machine on this IP\'s network.']);
        $publicEnd = $input['public_end'] ?? $input['public_start'];
        $privateEnd = $input['private_start'] + ($publicEnd - $input['public_start']);
        if (($input['private_end'] ?? $privateEnd) !== $privateEnd) {
            throw ValidationException::withMessages(['private_end' => 'The private range must have as many ports as the public range ('.($publicEnd - $input['public_start'] + 1).').']);
        }
        if ($privateEnd > 65535) {
            throw ValidationException::withMessages(['private_start' => 'The private ports run past 65535.']);
        }

        return DB::transaction(function () use ($ip, $input, $userId, $machine, $publicEnd, $privateEnd): PortForwardingRule {
            PublicIp::query()->whereKey($ip->id)->lockForUpdate()->first();
            $live = PortForwardingRule::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'active'])->where('protocol', $input['protocol'])->get();
            if ($live->count() >= self::MAX_RULES) {
                throw ValidationException::withMessages(['public_start' => 'A public IP has at most '.self::MAX_RULES.' port forwarding rules.']);
            }
            $balanced = LoadBalancer::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'active'])->whereBetween('public_port', [$input['public_start'], $publicEnd])->value('public_port');
            if ($balanced !== null) {
                throw ValidationException::withMessages(['public_start' => "Public port {$balanced} is load balanced."]);
            }
            if (($clash = $live->first(fn (PortForwardingRule $r): bool => $r->public_start <= $publicEnd && $r->public_end >= $input['public_start'])) !== null) {
                throw ValidationException::withMessages(['public_start' => "Public port {$clash->public_start}".($clash->public_end !== $clash->public_start ? "–{$clash->public_end}" : '').' is already forwarded.']);
            }
            try {
                $job = $this->cloud($ip->network)->createPortForwardingRule((string) $ip->provider_ip_id, $input['protocol'], $input['public_start'], $publicEnd,
                    (string) $machine->provider_vm_id, $input['private_start'], $privateEnd, $this->tierOf($ip));
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['public_start' => $error->getMessage()]);
            }

            return PortForwardingRule::query()->create(['organization_id' => $ip->organization_id, 'public_ip_id' => $ip->id, 'machine_id' => $machine->id, 'protocol' => $input['protocol'],
                'public_start' => $input['public_start'], 'public_end' => $publicEnd, 'private_start' => $input['private_start'], 'private_end' => $privateEnd,
                'status' => 'adding', 'provider_rule_id' => $job->resourceId, 'provider_job_id' => $job->id, 'created_by' => $userId]);
        });
    }

    /** Points a rule at another machine of the IP's network or other private ports; its public ports stay (as CloudStack). */
    public function updateForward(PortForwardingRule $rule, string $machineId, int $privateStart): PortForwardingRule
    {
        $this->settleRules($rule->publicIp);
        $rule->refresh();
        if ($rule->status !== 'active' || $rule->provider_rule_id === null) {
            throw new ConflictHttpException("This rule is {$rule->status}; it can't be edited now.");
        }
        $machine = Machine::query()->where('organization_id', $rule->organization_id)->where('network_id', $rule->publicIp->network_id)->whereIn('status', ['running', 'stopped'])
            ->find($machineId) ?? throw ValidationException::withMessages(['virtual_machine_id' => 'Choose a machine on this IP\'s network.']);
        $privateEnd = $privateStart + ($rule->public_end - $rule->public_start);
        if ($privateEnd > 65535) {
            throw ValidationException::withMessages(['private_start' => 'The private ports run past 65535.']);
        }
        try {
            $this->cloud($rule->publicIp->network)->updatePortForwardingRule($rule->provider_rule_id, (string) $machine->provider_vm_id, $privateStart, $privateEnd);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['private_start' => $error->getMessage()]);
        }
        $rule->forceFill(['machine_id' => $machine->id, 'private_start' => $privateStart, 'private_end' => $privateEnd])->save();

        return $rule;
    }

    public function deleteForward(PortForwardingRule $rule): PortForwardingRule
    {
        $this->settleRules($rule->publicIp);
        $rule->refresh();
        if ($rule->status !== 'active' || $rule->provider_rule_id === null) {
            throw new ConflictHttpException("This rule is {$rule->status}; it can't be deleted now.");
        }
        try {
            $job = $this->cloud($rule->publicIp->network)->deletePortForwardingRule($rule->provider_rule_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $rule->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $rule;
    }

    /** The machine's IP still in use (not released or failed). */
    public function ofMachine(string $machineId): ?PublicIp
    {
        return PublicIp::query()->where('machine_id', $machineId)->whereIn('status', ['acquiring', 'ready'])->latest()->first();
    }

    /** Gives back the IPs of a destroyed machine. */
    /**
     * An isolated network's source NAT address as a public IP of its own (made on first look, free): it takes firewall
     * rules, port forwarding and load balancers like an extra IP, but is never released or pointed at one machine.
     */
    public function sourceNatOf(Network $network): ?PublicIp
    {
        if ($network->kind !== 'isolated' || $network->vpc_id !== null || $network->source_nat_ip === null || $network->status !== NetworkStatus::Implemented) {
            return null;
        }
        $found = PublicIp::query()->where('network_id', $network->id)->where('source_nat', true)->whereNotIn('status', ['released', 'failed'])->first();
        if ($found !== null) {
            return $found;
        }
        $providerId = $this->cloud($network)->sourceNatIpId((string) $network->provider_network_id);

        return $providerId === null ? null : PublicIp::query()->create(['organization_id' => $network->organization_id, 'network_id' => $network->id, 'address' => $network->source_nat_ip,
            'provider_ip_id' => $providerId, 'status' => 'ready', 'source_nat' => true, 'price_reference' => null]);
    }

    public function releaseForMachine(string $machineId): void
    {
        foreach (PublicIp::query()->where('machine_id', $machineId)->whereIn('status', ['acquiring', 'ready'])->get() as $ip) {
            if ($ip->isExtra()) {
                // An extra IP with static NAT outlives the machine (CloudStack drops the NAT with it); it stays billed until released.
                $ip->forceFill(['machine_id' => null, 'provider_vm_id' => null])->save();

                continue;
            }
            $ip = $this->settle($ip);
            if ($ip->status !== 'ready' || $ip->provider_ip_id === null) {
                continue;   // still acquiring: settle releases it once acquired (machine gone)
            }
            $this->releaseMachineIp($ip);
        }
    }

    /** Moves an IP and its rules along: acquired → static NAT → sign-in port open → ready; released. */
    public function settle(PublicIp $ip): PublicIp
    {
        if ($ip->pending_operation !== null && $ip->provider_job_id !== null) {
            $job = $this->cloud($ip->network)->job($ip->provider_job_id);
            if ($job->isFinished()) {
                $ip = DB::transaction(function () use ($ip, $job): PublicIp {
                    $locked = PublicIp::query()->whereKey($ip->id)->lockForUpdate()->firstOrFail();
                    if ($locked->provider_job_id !== $job->id || $locked->pending_operation === null) {
                        return $locked;
                    }
                    $ok = $job->status === 'succeeded';
                    if ($locked->pending_operation === 'disable_nat') {
                        if ($ok) {
                            $this->forgetMachineAddress($locked);
                        }
                        $locked->forceFill($ok ? ['machine_id' => null, 'provider_vm_id' => null, 'pending_operation' => null, 'provider_job_id' => null]
                            : ['pending_operation' => null, 'provider_job_id' => null, 'failure_message' => mb_substr((string) $job->error, 0, 500)])->save();

                        return $locked;
                    }
                    $locked->forceFill(match ($locked->pending_operation) {
                        'acquire' => $ok ? ['pending_operation' => null, 'provider_job_id' => null] : ['status' => 'failed', 'pending_operation' => null, 'failure_message' => mb_substr((string) $job->error, 0, 500)],
                        default => $ok ? ['status' => 'released', 'pending_operation' => null, 'provider_job_id' => null] : ['status' => 'ready', 'pending_operation' => null, 'failure_message' => mb_substr((string) $job->error, 0, 500)],
                    })->save();
                    if ($ok && $locked->status === 'released') {
                        if ($locked->isExtra()) {
                            $this->forgetMachineAddress($locked);
                        }
                        $locked->forceFill(['released_at' => now()])->save();
                        FirewallRule::query()->where('public_ip_id', $locked->id)->where('status', '!=', 'deleted')->update(['status' => 'deleted', 'provider_job_id' => null]);
                        PortForwardingRule::query()->where('public_ip_id', $locked->id)->where('status', '!=', 'deleted')->update(['status' => 'deleted', 'provider_job_id' => null]);
                        LoadBalancer::query()->where('public_ip_id', $locked->id)->where('status', '!=', 'deleted')->update(['status' => 'deleted', 'provider_job_id' => null]);
                    }

                    return $locked;
                });
            }
        }
        if ($ip->status === 'acquiring' && $ip->pending_operation === null) {
            $ip = $ip->isExtra() ? $this->ready($ip) : $this->pointAtMachine($ip);
        }
        $this->settleRules($ip);
        if ($ip->isExtra()) {
            $this->syncBilling($ip);
        }

        return $ip;
    }

    /** @return int the IPs and rules looked at */
    public function settleAll(): int
    {
        $ips = PublicIp::query()->with('network')->where(fn ($q) => $q->whereNotNull('pending_operation')->orWhere('status', 'acquiring')
            ->orWhereHas('firewallRules', fn ($r) => $r->whereIn('status', ['adding', 'deleting']))
            ->orWhereHas('portForwardingRules', fn ($r) => $r->whereIn('status', ['adding', 'deleting']))
            ->orWhere(fn ($b) => $b->whereNotNull('price_reference')->where(fn ($x) => $x->where(fn ($y) => $y->where('status', 'ready')->whereNull('billed_at'))
                ->orWhere(fn ($y) => $y->where('status', 'released')->whereNotNull('billed_at')->whereNull('billing_ended_at')))))->limit(500)->get();
        foreach ($ips as $ip) {
            try {
                $this->settle($ip);
            } catch (Throwable $exception) {
                report($exception);   // tried again on the next run
            }
        }

        return $ips->count();
    }

    /**
     * Lets inbound traffic through to the IP.
     *
     * @param  array{protocol: 'tcp'|'udp'|'icmp', start_port: int|null, end_port: int|null, cidrs: list<string>}  $input
     */
    public function addRule(PublicIp $ip, array $input, ?string $userId): FirewallRule
    {
        $ip = $this->settle($ip);
        if ($ip->network->kind === 'vpc_tier') {
            throw ValidationException::withMessages(['protocol' => 'In a VPC, the tier\'s network ACL decides what gets in: add the rule there.']);
        }
        if ($ip->status !== 'ready' || $ip->pending_operation !== null) {
            throw new ConflictHttpException('The public IP is not ready for rules yet. Try again in a moment.');
        }

        return DB::transaction(function () use ($ip, $input, $userId): FirewallRule {
            PublicIp::query()->whereKey($ip->id)->lockForUpdate()->first();
            $live = FirewallRule::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'active'])->get();
            if ($live->count() >= self::MAX_RULES) {
                throw ValidationException::withMessages(['protocol' => 'A public IP has at most '.self::MAX_RULES.' rules.']);
            }
            $ports = $input['protocol'] === 'icmp' ? [null, null] : [$input['start_port'], $input['end_port'] ?? $input['start_port']];
            if ($live->contains(fn (FirewallRule $r): bool => $r->protocol === $input['protocol'] && [$r->start_port, $r->end_port] === $ports && $r->cidrs === $input['cidrs'])) {
                throw ValidationException::withMessages(['start_port' => 'This rule is already there.']);
            }
            try {
                $job = $this->cloud($ip->network)->createFirewallRule((string) $ip->provider_ip_id, $input['protocol'], $ports[0], $ports[1], $input['cidrs']);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['protocol' => $error->getMessage()]);
            }

            return FirewallRule::query()->create(['organization_id' => $ip->organization_id, 'public_ip_id' => $ip->id, 'protocol' => $input['protocol'], 'start_port' => $ports[0],
                'end_port' => $ports[1], 'cidrs' => $input['cidrs'], 'status' => 'adding', 'provider_rule_id' => $job->resourceId, 'provider_job_id' => $job->id, 'created_by' => $userId]);
        });
    }

    public function deleteRule(FirewallRule $rule): FirewallRule
    {
        $this->settleRules($rule->publicIp);
        $rule->refresh();
        if ($rule->status !== 'active' || $rule->provider_rule_id === null) {
            throw new ConflictHttpException("This rule is {$rule->status}; it can't be deleted now.");
        }
        try {
            $job = $this->cloud($rule->publicIp->network)->deleteFirewallRule($rule->provider_rule_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $rule->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $rule;
    }

    private function releaseMachineIp(PublicIp $ip): void
    {
        try {
            $job = $this->cloud($ip->network)->releasePublicIp((string) $ip->provider_ip_id);
            $ip->forceFill(['status' => 'releasing', 'pending_operation' => 'release', 'provider_job_id' => $job->id])->save();
        } catch (ProviderError $error) {
            $ip->forceFill(['failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();   // platform:networks:sync tries again
            report($error);
        }
    }

    /** Acquired: point it at the machine, open the sign-in port; or release it when the machine is gone meanwhile. */
    private function pointAtMachine(PublicIp $ip): PublicIp
    {
        $cloud = $this->cloud($ip->network);
        $remote = $cloud->publicIp((string) $ip->provider_ip_id);
        $gone = $ip->machine_id === null || DB::table('machines')->where('id', $ip->machine_id)->whereIn('status', ['destroyed', 'failed'])->exists();
        if ($gone) {
            $ip->forceFill(['status' => 'ready', 'address' => $remote?->address])->save();
            $this->releaseMachineIp($ip);

            return $ip;
        }
        try {
            if ($remote?->staticNatVirtualMachineId === null) {
                $cloud->enableStaticNat((string) $ip->provider_ip_id, (string) $ip->provider_vm_id, (string) $ip->network->provider_network_id);
            }
            $ip->forceFill(['status' => 'ready', 'address' => $remote?->address, 'failure_message' => null])->save();
            if ($ip->open_port !== null) {
                $job = $cloud->createFirewallRule((string) $ip->provider_ip_id, 'tcp', $ip->open_port, $ip->open_port, ['0.0.0.0/0']);
                FirewallRule::query()->create(['organization_id' => $ip->organization_id, 'public_ip_id' => $ip->id, 'protocol' => 'tcp', 'start_port' => $ip->open_port,
                    'end_port' => $ip->open_port, 'cidrs' => ['0.0.0.0/0'], 'status' => 'adding', 'provider_rule_id' => $job->resourceId, 'provider_job_id' => $job->id]);
                $ip->forceFill(['open_port' => null])->save();
            }
        } catch (ProviderError $error) {
            $ip->forceFill(['failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();   // tried again on the next settle
            report($error);
        }
        if ($ip->status === 'ready' && $ip->address !== null && $ip->machine_id !== null) {
            PublicIpReady::dispatch($ip->machine_id, $ip->address);
        }

        return $ip;
    }

    /** An extra IP is acquired: it is ready, with its address. */
    private function ready(PublicIp $ip): PublicIp
    {
        $ip->forceFill(['status' => 'ready', 'address' => $this->cloud($ip->network)->publicIp((string) $ip->provider_ip_id)?->address])->save();
        $user = $ip->created_by === null ? null : User::query()->find($ip->created_by);
        if ($user !== null && $ip->address !== null) {
            app(Notifier::class)->toUser($user, new PortalMessage(Category::Resources, "New public IP {$ip->address}", 'It is yours and billed until you release it.', "/public-ips/{$ip->id}", 'success',
                $ip->organization_id, template: 'public_ip.assigned', vars: ['ip' => $ip->address, 'ip_target' => '']));
        }

        return $ip;
    }

    /** An extra IP is billed from when it is acquired until it is released (CloudBill network.ip_address). */
    private function syncBilling(PublicIp $ip): void
    {
        $reference = $ip->price_reference;
        if ($reference === null) {
            return;
        }
        try {
            if ($ip->billed_at === null && in_array($ip->status, ['ready', 'releasing', 'released'], true)) {
                $profile = BillingProfile::query()->where('organization_id', $ip->organization_id)->firstOrFail();
                $this->billing->register($profile, 'network.ip_address', $ip->id, $reference['offering'], "Public IP {$ip->address}", $ip->created_at,
                    ['address' => (string) $ip->address, 'network' => $ip->network->name, 'project_id' => $ip->network->project_id], $reference['billing_cycle'], $reference['quantity'] ?? '1');
                $ip->forceFill(['billed_at' => now()])->save();
            }
            if ($ip->status === 'released' && $ip->billed_at !== null && $ip->billing_ended_at === null) {
                $this->billing->terminate('network.ip_address', $ip->id, $ip->released_at ?? now());
                $ip->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:networks:sync tries again
        }
    }

    private function settleRules(PublicIp $ip): void
    {
        foreach (PortForwardingRule::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'deleting'])->whereNotNull('provider_job_id')->get() as $rule) {
            $job = $this->cloud($ip->network)->job((string) $rule->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                $rule->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                    'status' => $rule->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'deleted' : 'active')])->save();
            }
        }
        foreach (FirewallRule::query()->where('public_ip_id', $ip->id)->whereIn('status', ['adding', 'deleting'])->whereNotNull('provider_job_id')->get() as $rule) {
            $job = $this->cloud($ip->network)->job((string) $rule->provider_job_id);
            if (! $job->isFinished()) {
                continue;
            }
            $ok = $job->status === 'succeeded';
            $rule->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                'status' => $rule->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'deleted' : 'active')])->save();
        }
    }

    private function cloud(Network $network): CloudProvider
    {
        return $this->connections->forRegion($network->region_id, 'public_ips');
    }
}
