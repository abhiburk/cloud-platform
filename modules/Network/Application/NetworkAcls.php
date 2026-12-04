<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkAclList;
use Modules\Network\Domain\NetworkAclRule;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpcStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Network ACLs (docs/NETWORKING.md, VPCs), as CloudStack: a VPC has named ACL lists of rules (applied in number
 * order; what no rule allows is denied); each tier uses one list or a built-in default (allow all, deny all).
 * A new list starts with an "allow all outbound" rule so machines keep reaching the internet (it can be deleted).
 * Lists, rules and switching a tier to a list are jobs, settled when read and by platform:networks:sync. Free.
 * A tier's first rule from its own page still gives it a list of its own ("{tier}-acl").
 */
final class NetworkAcls
{
    public const int MAX_RULES = 50;

    public const int MAX_LISTS = 20;

    /** The automatic outbound rule's number: after the customer's (which start at 10). */
    public const int OUTBOUND_NUMBER = 1000;

    public function __construct(private Connections $connections) {}

    public function createList(Vpc $vpc, string $name, ?string $description, ?string $userId): NetworkAclList
    {
        if ($vpc->status !== VpcStatus::Ready) {
            throw ValidationException::withMessages(['name' => 'The VPC is not ready yet.']);
        }

        return DB::transaction(function () use ($vpc, $name, $description, $userId): NetworkAclList {
            Vpc::query()->whereKey($vpc->id)->lockForUpdate()->first();
            $live = NetworkAclList::query()->where('vpc_id', $vpc->id)->whereNotIn('status', ['deleted', 'failed'])->get();
            if (in_array($name, ['default_allow', 'default_deny'], true) || $live->contains('name', $name)) {
                throw ValidationException::withMessages(['name' => 'The VPC already has an ACL list with this name.']);
            }
            if ($live->count() >= self::MAX_LISTS) {
                throw ValidationException::withMessages(['name' => 'A VPC has at most '.self::MAX_LISTS.' ACL lists.']);
            }
            try {
                $job = $this->cloud($vpc->region_id)->createNetworkAclList($vpc->provider_vpc_id, $name);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['name' => $error->getMessage()]);
            }
            $list = NetworkAclList::query()->create(['organization_id' => $vpc->organization_id, 'vpc_id' => $vpc->id, 'name' => $name, 'description' => $description,
                'status' => 'creating', 'provider_acl_list_id' => $job->resourceId, 'provider_job_id' => $job->id, 'created_by' => $userId]);
            NetworkAclRule::query()->create(['organization_id' => $vpc->organization_id, 'acl_list_id' => $list->id, 'number' => self::OUTBOUND_NUMBER, 'protocol' => 'all',
                'cidrs' => ['0.0.0.0/0'], 'action' => 'allow', 'direction' => 'egress', 'status' => 'waiting']);

            return $list;
        });
    }

    /** Renames a list and sets its description (CloudStack's updateNetworkACLList). */
    public function updateList(NetworkAclList $list, string $name, ?string $description): NetworkAclList
    {
        if ($list->status !== 'ready') {
            throw new ConflictHttpException("This ACL list is {$list->status}; it can't be edited now.");
        }

        return DB::transaction(function () use ($list, $name, $description): NetworkAclList {
            Vpc::query()->whereKey($list->vpc_id)->lockForUpdate()->first();
            if (in_array($name, ['default_allow', 'default_deny'], true) || NetworkAclList::query()->where('vpc_id', $list->vpc_id)->whereNotIn('status', ['deleted', 'failed'])
                ->whereKeyNot($list->id)->where('name', $name)->exists()) {
                throw ValidationException::withMessages(['name' => 'The VPC already has an ACL list with this name.']);
            }
            try {
                $this->cloud((string) Vpc::query()->whereKey($list->vpc_id)->value('region_id'))->updateNetworkAclList((string) $list->provider_acl_list_id, $name, $description);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['name' => $error->getMessage()]);
            }
            $list->forceFill(['name' => $name, 'description' => $description])->save();

            return $list;
        });
    }

    public function deleteList(NetworkAclList $list): NetworkAclList
    {
        $list = $this->settleList($list);
        if ($list->status !== 'ready') {
            throw new ConflictHttpException("This list is {$list->status}; it can't be deleted now.");
        }
        $used = Network::query()->where('acl_list_id', $list->id)->where('status', '!=', NetworkStatus::Deleted)->pluck('name')->all();
        if ($used !== []) {
            throw new ConflictHttpException('Tiers use this list: '.implode(', ', $used).'. Switch them to another list first.');
        }
        try {
            $job = $this->cloud($list->vpc->region_id)->deleteNetworkAclList((string) $list->provider_acl_list_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $list->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $list;
    }

    /**
     * @param  array{number: int|null, protocol: 'tcp'|'udp'|'icmp'|'all', start_port: int|null, end_port: int|null, cidrs: list<string>, action: 'allow'|'deny', direction: 'ingress'|'egress', icmp_type?: int|null, icmp_code?: int|null, reason?: string|null}  $input
     */
    public function addRule(NetworkAclList $list, array $input, ?string $userId): NetworkAclRule
    {
        $list = $this->settleList($list);
        if (! in_array($list->status, ['creating', 'ready'], true)) {
            throw ValidationException::withMessages(['protocol' => "This list is {$list->status}."]);
        }

        return DB::transaction(function () use ($list, $input, $userId): NetworkAclRule {
            NetworkAclList::query()->whereKey($list->id)->lockForUpdate()->first();
            $live = NetworkAclRule::query()->where('acl_list_id', $list->id)->whereNotIn('status', ['deleted', 'failed'])->get();
            if ($live->count() >= self::MAX_RULES) {
                throw ValidationException::withMessages(['protocol' => 'A list has at most '.self::MAX_RULES.' rules.']);
            }
            $number = $input['number'] ?? (int) ($live->where('number', '<', self::OUTBOUND_NUMBER)->max('number') ?? 0) + 10;
            if ($live->contains('number', $number)) {
                throw ValidationException::withMessages(['number' => "Rule {$number} is already there: choose another number."]);
            }
            $ports = in_array($input['protocol'], ['icmp', 'all'], true) ? [null, null] : [$input['start_port'], $input['end_port'] ?? $input['start_port']];
            $rule = NetworkAclRule::query()->create(['organization_id' => $list->organization_id, 'acl_list_id' => $list->id, 'number' => $number, 'protocol' => $input['protocol'],
                'start_port' => $ports[0], 'end_port' => $ports[1], 'cidrs' => $input['cidrs'], 'action' => $input['action'], 'direction' => $input['direction'], 'status' => 'waiting', 'created_by' => $userId,
                'icmp_type' => $input['protocol'] === 'icmp' ? ($input['icmp_type'] ?? null) : null, 'icmp_code' => $input['protocol'] === 'icmp' ? ($input['icmp_code'] ?? null) : null, 'reason' => $input['reason'] ?? null]);
            if ($list->status === 'ready') {
                $this->send($rule, $list);
            }

            return $rule->refresh();
        });
    }

    /**
     * A rule from a tier's own page: into the list the tier uses; a tier on a default gets a list of its own first.
     *
     * @param  array{number: int|null, protocol: 'tcp'|'udp'|'icmp'|'all', start_port: int|null, end_port: int|null, cidrs: list<string>, action: 'allow'|'deny', direction: 'ingress'|'egress', icmp_type?: int|null, icmp_code?: int|null, reason?: string|null}  $input
     */
    public function addTierRule(Network $tier, array $input, ?string $userId): NetworkAclRule
    {
        $this->usable($tier);
        $tier = $this->settle($tier);
        $list = $tier->acl_list_id === null ? null : NetworkAclList::query()->find($tier->acl_list_id);
        if ($list === null) {
            $vpc = Vpc::query()->findOrFail($tier->vpc_id);
            $name = "{$tier->name}-acl";
            $list = NetworkAclList::query()->where('vpc_id', $vpc->id)->where('name', $name)->whereIn('status', ['creating', 'ready'])->first() ?? $this->createList($vpc, $name, "Rules of tier {$tier->name}", $userId);
            $this->assign($tier, $list);
        }

        return $this->addRule($list, $input, $userId);
    }

    /**
     * Changes a rule in place (CloudStack's updateNetworkACLItem); a rule not yet sent (its list still being made) changes here only.
     *
     * @param  array{number: int|null, protocol: 'tcp'|'udp'|'icmp'|'all', start_port: int|null, end_port: int|null, cidrs: list<string>, action: 'allow'|'deny', direction: 'ingress'|'egress', icmp_type?: int|null, icmp_code?: int|null, reason?: string|null}  $input
     */
    public function updateRule(NetworkAclRule $rule, array $input): NetworkAclRule
    {
        $rule->loadMissing('list.vpc');
        $this->settleList($rule->list);
        $rule->refresh();
        if (! in_array($rule->status, ['active', 'waiting'], true) || ($rule->status === 'active' && $rule->provider_rule_id === null)) {
            throw new ConflictHttpException("This rule is {$rule->status}; it can't be edited now.");
        }
        $number = $input['number'] ?? $rule->number;
        if (NetworkAclRule::query()->where('acl_list_id', $rule->acl_list_id)->whereNotIn('status', ['deleted', 'failed'])->whereKeyNot($rule->id)->where('number', $number)->exists()) {
            throw ValidationException::withMessages(['number' => "Rule {$number} is already there: choose another number."]);
        }
        $icmp = $input['protocol'] === 'icmp';
        $ports = in_array($input['protocol'], ['icmp', 'all'], true) ? [null, null] : [$input['start_port'], $input['end_port'] ?? $input['start_port']];
        $values = ['number' => $number, 'protocol' => $input['protocol'], 'start_port' => $ports[0], 'end_port' => $ports[1], 'cidrs' => $input['cidrs'], 'action' => $input['action'],
            'direction' => $input['direction'], 'icmp_type' => $icmp ? ($input['icmp_type'] ?? null) : null, 'icmp_code' => $icmp ? ($input['icmp_code'] ?? null) : null, 'reason' => $input['reason'] ?? null];
        if ($rule->status === 'active') {
            try {
                $this->cloud($rule->list->vpc->region_id)->updateNetworkAclRule((string) $rule->provider_rule_id, $number, $values['protocol'], $ports[0], $ports[1], $values['cidrs'],
                    $values['action'], $values['direction'], $values['icmp_type'], $values['icmp_code'], $values['reason']);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['protocol' => $error->getMessage()]);
            }
        }
        $rule->forceFill($values)->save();

        return $rule;
    }

    public function deleteRule(NetworkAclRule $rule): NetworkAclRule
    {
        $rule->loadMissing('list.vpc');
        $this->settleList($rule->list);
        $rule->refresh();
        if ($rule->status !== 'active' || $rule->provider_rule_id === null) {
            throw new ConflictHttpException("This rule is {$rule->status}; it can't be deleted now.");
        }
        try {
            $job = $this->cloud($rule->list->vpc->region_id)->deleteNetworkAclRule($rule->provider_rule_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $rule->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $rule;
    }

    /**
     * Switches a tier to one of its VPC's lists, or to a built-in default ('allow' / 'deny'). A list still being created
     * is switched to once ready.
     */
    public function assign(Network $tier, NetworkAclList|string $to): Network
    {
        $this->usable($tier);
        $tier = $this->settle($tier);
        if ($tier->acl_state === 'replacing') {
            throw new ConflictHttpException('The tier is switching lists. Try again in a moment.');
        }
        if ($to instanceof NetworkAclList) {
            if ($to->vpc_id !== $tier->vpc_id || ! in_array($to->status, ['creating', 'ready'], true)) {
                throw ValidationException::withMessages(['acl_list_id' => 'Choose one of the VPC\'s lists.']);
            }
            $tier->forceFill(['acl_list_id' => $to->id, 'acl_default' => null])->save();
            if ($to->status === 'creating') {
                $tier->forceFill(['acl_state' => 'waiting'])->save();

                return $tier;
            }
            $this->replace($tier, (string) $to->provider_acl_list_id);

            return $tier;
        }
        $tier->forceFill(['acl_list_id' => null, 'acl_default' => $to === 'deny' ? 'deny' : null])->save();
        $this->replace($tier, $this->cloud($tier->region_id)->defaultNetworkAclList($to === 'deny' ? 'default_deny' : 'default_allow'));

        return $tier;
    }

    private function replace(Network $tier, string $providerListId): void
    {
        try {
            $job = $this->cloud($tier->region_id)->replaceNetworkAcl((string) $tier->provider_network_id, $providerListId);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['acl_list_id' => $error->getMessage()]);
        }
        $tier->forceFill(['acl_state' => 'replacing', 'acl_job_id' => $job->id, 'provider_acl_list_id' => $providerListId])->save();
    }

    /** Moves the tier's switch, and its list, along. */
    public function settle(Network $tier): Network
    {
        if ($tier->acl_list_id !== null && ($list = NetworkAclList::query()->with('vpc')->find($tier->acl_list_id)) !== null) {
            $this->settleList($list);
            $tier->refresh();
        }
        if ($tier->acl_job_id !== null && ($job = $this->cloud($tier->region_id)->job($tier->acl_job_id))->isFinished()) {
            $tier->forceFill(['acl_state' => null, 'acl_job_id' => null])->save();
            if ($job->status !== 'succeeded') {
                // Not switched: a list is tried again; a default is left for the person to pick again.
                $list = $tier->acl_list_id === null ? null : NetworkAclList::query()->find($tier->acl_list_id);
                if ($list?->status === 'ready') {
                    $this->replace($tier, (string) $list->provider_acl_list_id);
                }
            }
        }

        return $tier;
    }

    /** Moves a list (created, deleted) and its rules along; once ready its waiting rules are sent and its tiers switched. */
    public function settleList(NetworkAclList $list): NetworkAclList
    {
        $list->loadMissing('vpc');
        $cloud = $this->cloud($list->vpc->region_id);
        if ($list->provider_job_id !== null && ($job = $cloud->job($list->provider_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            if ($list->status === 'creating') {
                $list->forceFill($ok ? ['status' => 'ready', 'provider_job_id' => null] : ['status' => 'failed', 'provider_job_id' => null, 'failure_message' => mb_substr((string) $job->error, 0, 500)])->save();
                if ($ok) {
                    foreach (NetworkAclRule::query()->where('acl_list_id', $list->id)->where('status', 'waiting')->orderBy('number')->get() as $rule) {
                        $this->send($rule, $list);
                    }
                    foreach (Network::query()->where('acl_list_id', $list->id)->where('acl_state', 'waiting')->get() as $tier) {
                        $this->replace($tier, (string) $list->provider_acl_list_id);
                    }
                } else {
                    NetworkAclRule::query()->where('acl_list_id', $list->id)->where('status', 'waiting')->update(['status' => 'failed', 'failure_message' => $list->failure_message]);
                    Network::query()->where('acl_list_id', $list->id)->update(['acl_list_id' => null, 'acl_state' => null]);
                }
            } else {
                $list->forceFill($ok ? ['status' => 'deleted', 'provider_job_id' => null] : ['status' => 'ready', 'provider_job_id' => null, 'failure_message' => mb_substr((string) $job->error, 0, 500)])->save();
                if ($ok) {
                    NetworkAclRule::query()->where('acl_list_id', $list->id)->where('status', '!=', 'deleted')->update(['status' => 'deleted', 'provider_job_id' => null]);
                }
            }
        }
        foreach (NetworkAclRule::query()->where('acl_list_id', $list->id)->whereIn('status', ['adding', 'deleting'])->whereNotNull('provider_job_id')->get() as $rule) {
            $job = $cloud->job((string) $rule->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                $rule->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                    'status' => $rule->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'deleted' : 'active')])->save();
            }
        }

        return $list;
    }

    public function settleAll(): int
    {
        $lists = NetworkAclList::query()->with('vpc')->where(fn ($q) => $q->whereNotNull('provider_job_id')
            ->orWhereIn('id', NetworkAclRule::query()->select('acl_list_id')->whereIn('status', ['adding', 'deleting'])))->limit(500)->get();
        $tiers = Network::query()->whereNotNull('vpc_id')->whereNotNull('acl_job_id')->limit(500)->get();
        foreach ([...$lists->all(), ...$tiers->all()] as $item) {
            try {
                $item instanceof NetworkAclList ? $this->settleList($item) : $this->settle($item);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $lists->count() + $tiers->count();
    }

    private function usable(Network $tier): void
    {
        if ($tier->vpc_id === null || ! in_array($tier->status, [NetworkStatus::Allocated, NetworkStatus::Implemented], true)) {
            throw ValidationException::withMessages(['protocol' => 'Network ACLs are for VPC tiers in use.']);
        }
    }

    private function send(NetworkAclRule $rule, NetworkAclList $list): void
    {
        try {
            $job = $this->cloud($list->vpc->region_id)->createNetworkAclRule((string) $list->provider_acl_list_id, $rule->number, $rule->protocol, $rule->start_port, $rule->end_port, $rule->cidrs, $rule->action, $rule->direction,
                $rule->icmp_type, $rule->icmp_code, $rule->reason);
            $rule->forceFill(['status' => 'adding', 'provider_rule_id' => $job->resourceId, 'provider_job_id' => $job->id])->save();
        } catch (ProviderError $error) {
            $rule->forceFill(['status' => 'failed', 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
        }
    }

    private function cloud(string $regionId): CloudProvider
    {
        return $this->connections->forRegion($regionId, 'network_acls');
    }
}
