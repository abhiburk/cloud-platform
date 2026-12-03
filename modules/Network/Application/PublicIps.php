<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\FirewallRule;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\PublicIp;
use Modules\Network\Events\PublicIpReady;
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

    public function __construct(private Connections $connections) {}

    /** Acquires an IP on the machine's network for it; failures are recorded on the IP, the machine keeps running. */
    public function forMachine(string $organizationId, Network $network, string $machineId, string $providerVmId, int $signInPort): PublicIp
    {
        $ip = PublicIp::query()->create(['organization_id' => $organizationId, 'network_id' => $network->id, 'machine_id' => $machineId, 'status' => 'acquiring',
            'pending_operation' => 'acquire', 'provider_vm_id' => $providerVmId, 'open_port' => $signInPort]);
        try {
            $job = $this->cloud($network)->acquirePublicIp((string) $network->provider_network_id);
            $ip->forceFill(['provider_ip_id' => $job->resourceId, 'provider_job_id' => $job->id])->save();
        } catch (ProviderError $error) {
            $ip->forceFill(['status' => 'failed', 'pending_operation' => null, 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
        }

        return $ip;
    }

    /** The machine's IP still in use (not released or failed). */
    public function ofMachine(string $machineId): ?PublicIp
    {
        return PublicIp::query()->where('machine_id', $machineId)->whereIn('status', ['acquiring', 'ready'])->latest()->first();
    }

    /** Gives back the IPs of a destroyed machine. */
    public function releaseForMachine(string $machineId): void
    {
        foreach (PublicIp::query()->where('machine_id', $machineId)->whereIn('status', ['acquiring', 'ready'])->get() as $ip) {
            $ip = $this->settle($ip);
            if ($ip->status !== 'ready' || $ip->provider_ip_id === null) {
                continue;   // still acquiring: settle releases it once acquired (machine gone)
            }
            $this->release($ip);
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
                    $locked->forceFill(match ($locked->pending_operation) {
                        'acquire' => $ok ? ['pending_operation' => null, 'provider_job_id' => null] : ['status' => 'failed', 'pending_operation' => null, 'failure_message' => mb_substr((string) $job->error, 0, 500)],
                        default => $ok ? ['status' => 'released', 'pending_operation' => null, 'provider_job_id' => null] : ['status' => 'ready', 'pending_operation' => null, 'failure_message' => mb_substr((string) $job->error, 0, 500)],
                    })->save();
                    if ($ok && $locked->status === 'released') {
                        FirewallRule::query()->where('public_ip_id', $locked->id)->where('status', '!=', 'deleted')->update(['status' => 'deleted', 'provider_job_id' => null]);
                    }

                    return $locked;
                });
            }
        }
        if ($ip->status === 'acquiring' && $ip->pending_operation === null) {
            $ip = $this->pointAtMachine($ip);
        }
        $this->settleRules($ip);

        return $ip;
    }

    /** @return int the IPs and rules looked at */
    public function settleAll(): int
    {
        $ips = PublicIp::query()->with('network')->where(fn ($q) => $q->whereNotNull('pending_operation')->orWhere('status', 'acquiring')
            ->orWhereHas('firewallRules', fn ($r) => $r->whereIn('status', ['adding', 'deleting'])))->limit(500)->get();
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

    private function release(PublicIp $ip): void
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
            $this->release($ip);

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

    private function settleRules(PublicIp $ip): void
    {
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
