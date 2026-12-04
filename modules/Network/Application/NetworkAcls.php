<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkAclRule;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\Vpc;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Network ACLs for VPC tiers (docs/NETWORKING.md, VPCs). A tier uses the VPC's default_allow list until its first
 * rule: then it gets its own list (a job), an "allow all outbound" rule is added with the customer's (jobs), and the
 * tier is switched to the list (a job). From then on only what the rules allow gets in or out, in number order.
 */
final class NetworkAcls
{
    public const int MAX_RULES = 50;

    /** The automatic outbound rule's number: after the customer's (which start at 10). */
    public const int OUTBOUND_NUMBER = 1000;

    public function __construct(private Connections $connections) {}

    /**
     * @param  array{number: int|null, protocol: 'tcp'|'udp'|'icmp'|'all', start_port: int|null, end_port: int|null, cidrs: list<string>, action: 'allow'|'deny', direction: 'ingress'|'egress'}  $input
     */
    public function addRule(Network $tier, array $input, ?string $userId): NetworkAclRule
    {
        if ($tier->vpc_id === null || ! in_array($tier->status, [NetworkStatus::Allocated, NetworkStatus::Implemented], true)) {
            throw ValidationException::withMessages(['protocol' => 'Network ACLs are for VPC tiers in use.']);
        }
        $tier = $this->settle($tier);

        return DB::transaction(function () use ($tier, $input, $userId): NetworkAclRule {
            $locked = Network::query()->whereKey($tier->id)->lockForUpdate()->firstOrFail();
            $live = NetworkAclRule::query()->where('network_id', $tier->id)->whereNotIn('status', ['deleted', 'failed'])->get();
            if ($live->count() >= self::MAX_RULES) {
                throw ValidationException::withMessages(['protocol' => 'A tier has at most '.self::MAX_RULES.' rules.']);
            }
            $number = $input['number'] ?? (int) ($live->where('number', '<', self::OUTBOUND_NUMBER)->max('number') ?? 0) + 10;
            if ($live->contains('number', $number)) {
                throw ValidationException::withMessages(['number' => "Rule {$number} is already there: choose another number."]);
            }
            $ports = in_array($input['protocol'], ['icmp', 'all'], true) ? [null, null] : [$input['start_port'], $input['end_port'] ?? $input['start_port']];
            $rule = NetworkAclRule::query()->create(['organization_id' => $tier->organization_id, 'network_id' => $tier->id, 'number' => $number, 'protocol' => $input['protocol'],
                'start_port' => $ports[0], 'end_port' => $ports[1], 'cidrs' => $input['cidrs'], 'action' => $input['action'], 'direction' => $input['direction'], 'status' => 'waiting', 'created_by' => $userId]);
            if ($locked->acl_state === null) {
                // Its first rule: its own list, with outbound kept open (machines keep reaching the internet).
                NetworkAclRule::query()->create(['organization_id' => $tier->organization_id, 'network_id' => $tier->id, 'number' => self::OUTBOUND_NUMBER, 'protocol' => 'all',
                    'cidrs' => ['0.0.0.0/0'], 'action' => 'allow', 'direction' => 'egress', 'status' => 'waiting']);
                try {
                    $job = $this->cloud($tier)->createNetworkAclList((string) Vpc::query()->whereKey($tier->vpc_id)->value('provider_vpc_id'), "{$tier->name}-acl");
                } catch (ProviderError $error) {
                    throw ValidationException::withMessages(['protocol' => $error->getMessage()]);
                }
                $locked->forceFill(['acl_state' => 'creating', 'provider_acl_list_id' => $job->resourceId, 'acl_job_id' => $job->id])->save();
            } elseif ($locked->acl_state !== 'creating') {
                $this->send($rule, $locked);
            }

            return $rule->refresh();
        });
    }

    public function deleteRule(NetworkAclRule $rule): NetworkAclRule
    {
        $this->settle($rule->network);
        $rule->refresh();
        if ($rule->status !== 'active' || $rule->provider_rule_id === null) {
            throw new ConflictHttpException("This rule is {$rule->status}; it can't be deleted now.");
        }
        try {
            $job = $this->cloud($rule->network)->deleteNetworkAclRule($rule->provider_rule_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $rule->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $rule;
    }

    /** Moves the tier's list and rules along. */
    public function settle(Network $tier): Network
    {
        if ($tier->acl_job_id !== null && ($job = $this->cloud($tier)->job($tier->acl_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            if ($tier->acl_state === 'creating') {
                if ($ok) {
                    $tier->forceFill(['acl_job_id' => null])->save();
                    foreach (NetworkAclRule::query()->where('network_id', $tier->id)->where('status', 'waiting')->orderBy('number')->get() as $rule) {
                        $this->send($rule, $tier);
                    }
                    $replace = $this->cloud($tier)->replaceNetworkAcl((string) $tier->provider_network_id, (string) $tier->provider_acl_list_id);
                    $tier->forceFill(['acl_state' => 'replacing', 'acl_job_id' => $replace->id])->save();
                } else {
                    // The list couldn't be made: back to default_allow, its waiting rules failed.
                    NetworkAclRule::query()->where('network_id', $tier->id)->where('status', 'waiting')->update(['status' => 'failed', 'failure_message' => mb_substr((string) $job->error, 0, 500)]);
                    $tier->forceFill(['acl_state' => null, 'provider_acl_list_id' => null, 'acl_job_id' => null])->save();
                }
            } else {
                $tier->forceFill(['acl_state' => 'custom', 'acl_job_id' => null])->save();   // a failed switch is retried below
                if (! $ok) {
                    $retry = $this->cloud($tier)->replaceNetworkAcl((string) $tier->provider_network_id, (string) $tier->provider_acl_list_id);
                    $tier->forceFill(['acl_state' => 'replacing', 'acl_job_id' => $retry->id])->save();
                }
            }
        }
        foreach (NetworkAclRule::query()->where('network_id', $tier->id)->whereIn('status', ['adding', 'deleting'])->whereNotNull('provider_job_id')->get() as $rule) {
            $job = $this->cloud($tier)->job((string) $rule->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                $rule->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                    'status' => $rule->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'deleted' : 'active')])->save();
            }
        }

        return $tier;
    }

    public function settleAll(): int
    {
        $tiers = Network::query()->whereNotNull('vpc_id')->where(fn ($q) => $q->whereNotNull('acl_job_id')
            ->orWhereIn('id', NetworkAclRule::query()->select('network_id')->whereIn('status', ['adding', 'deleting'])))->limit(500)->get();
        foreach ($tiers as $tier) {
            try {
                $this->settle($tier);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $tiers->count();
    }

    private function send(NetworkAclRule $rule, Network $tier): void
    {
        try {
            $job = $this->cloud($tier)->createNetworkAclRule((string) $tier->provider_acl_list_id, $rule->number, $rule->protocol, $rule->start_port, $rule->end_port, $rule->cidrs, $rule->action, $rule->direction);
            $rule->forceFill(['status' => 'adding', 'provider_rule_id' => $job->resourceId, 'provider_job_id' => $job->id])->save();
        } catch (ProviderError $error) {
            $rule->forceFill(['status' => 'failed', 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
        }
    }

    private function cloud(Network $tier): CloudProvider
    {
        return $this->connections->forRegion($tier->region_id, 'network_acls');
    }
}
