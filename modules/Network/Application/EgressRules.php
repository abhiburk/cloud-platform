<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\EgressRule;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * An isolated network's egress rules (CloudStack's egress firewall): what its machines may send out. The network type
 * sets the default (allow all or deny all); a rule is the exception to it. VPC tiers use their network ACL instead.
 * Jobs, settled when read and by platform:networks:sync.
 */
final readonly class EgressRules
{
    public const int MAX_RULES = 50;

    public function __construct(private Connections $connections) {}

    /** @return list<EgressRule> */
    public function of(Network $network): array
    {
        $this->settle($network);

        return array_values(EgressRule::query()->where('network_id', $network->id)->whereIn('status', ['adding', 'active', 'deleting', 'failed'])->orderBy('created_at')->get()->all());
    }

    /** @param  array{protocol: string, start_port: ?int, end_port: ?int, cidrs: list<string>, dest_cidrs: list<string>}  $input */
    public function add(Network $network, array $input, User $user): EgressRule
    {
        if ($network->kind !== 'isolated') {
            throw ValidationException::withMessages(['protocol' => $network->kind === 'vpc_tier' ? 'In a VPC, the tier\'s network ACL decides what goes out: add the rule there.' : 'Only isolated networks have egress rules.']);
        }
        if (! in_array($network->status, [NetworkStatus::Allocated, NetworkStatus::Implemented], true) || $network->isProvisioning()) {
            throw new ConflictHttpException('The network is not ready for rules yet.');
        }
        $ports = in_array($input['protocol'], ['icmp', 'all'], true) ? [null, null] : [$input['start_port'], $input['end_port'] ?? $input['start_port']];
        if ($ports[0] !== null && $ports[1] < $ports[0]) {
            throw ValidationException::withMessages(['end_port' => 'The end port comes after the start port.']);
        }
        $cidrs = $input['cidrs'] === [] ? [(string) $network->cidr] : $input['cidrs'];

        return DB::transaction(function () use ($network, $input, $ports, $cidrs, $user): EgressRule {
            Network::query()->whereKey($network->id)->lockForUpdate()->first();
            $live = EgressRule::query()->where('network_id', $network->id)->whereIn('status', ['adding', 'active'])->get();
            if ($live->count() >= self::MAX_RULES) {
                throw ValidationException::withMessages(['protocol' => 'A network has at most '.self::MAX_RULES.' egress rules.']);
            }
            if ($live->contains(fn (EgressRule $r): bool => $r->protocol === $input['protocol'] && [$r->start_port, $r->end_port] === $ports && $r->cidrs === $cidrs && $r->dest_cidrs === $input['dest_cidrs'])) {
                throw ValidationException::withMessages(['start_port' => 'This rule is already there.']);
            }
            try {
                $job = $this->connections->forRegion($network->region_id, 'isolated_networks')->createEgressRule($network->provider_network_id, $input['protocol'], $ports[0], $ports[1], $cidrs, $input['dest_cidrs']);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['protocol' => $error->getMessage()]);
            }

            return EgressRule::query()->create(['organization_id' => $network->organization_id, 'network_id' => $network->id, 'protocol' => $input['protocol'], 'start_port' => $ports[0],
                'end_port' => $ports[1], 'cidrs' => $cidrs, 'dest_cidrs' => $input['dest_cidrs'], 'status' => 'adding', 'provider_rule_id' => $job->resourceId ?: null,
                'provider_job_id' => $job->id, 'created_by' => $user->id]);
        });
    }

    public function delete(EgressRule $rule): EgressRule
    {
        $this->settle($rule->network);
        $rule->refresh();
        if ($rule->status === 'failed') {
            $rule->forceFill(['status' => 'deleted'])->save();

            return $rule;
        }
        if ($rule->status !== 'active' || $rule->provider_rule_id === null) {
            throw new ConflictHttpException("This rule is {$rule->status}; it can't be deleted now.");
        }
        try {
            $job = $this->connections->forRegion($rule->network->region_id, 'isolated_networks')->deleteEgressRule($rule->provider_rule_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $rule->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $rule;
    }

    public function settle(Network $network): void
    {
        foreach (EgressRule::query()->where('network_id', $network->id)->whereNotNull('provider_job_id')->get() as $rule) {
            $job = $this->connections->forRegion($network->region_id, 'isolated_networks')->job((string) $rule->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                $rule->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                    'status' => $rule->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'deleted' : 'active')])->save();
            }
        }
    }

    public function settleAll(): int
    {
        $networks = Network::query()->whereIn('id', EgressRule::query()->whereNotNull('provider_job_id')->select('network_id'))->limit(200)->get();
        foreach ($networks as $network) {
            try {
                $this->settle($network);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $networks->count();
    }
}
