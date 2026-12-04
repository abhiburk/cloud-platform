<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\SecurityGroup;
use Modules\Network\Domain\SecurityGroupRule;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Security groups (as CloudStack's Network → Security groups, in zones with them): a project's groups per region, made in
 * its cloud account or project, with ingress and egress rules (protocol, ports, CIDR); machines on security-group
 * networks join groups when made, or while stopped. A machine in none is in the cloud's own "default" group. Free.
 * Rules are jobs, settled when read and by platform:networks:sync.
 */
final readonly class SecurityGroups
{
    public const int MAX_PER_PROJECT = 50;

    public const int MAX_RULES = 100;

    public function __construct(private Connections $connections) {}

    /** Whether machines on a network take security groups (its type has the SecurityGroup service). */
    public static function on(Network $network): bool
    {
        $services = NetworkOffering::query()->whereKey($network->offering_id)->value('services');
        $services = is_string($services) ? (array) json_decode($services, true) : (array) $services;

        return in_array('SecurityGroup', array_map('strval', $services), true);
    }

    public function create(Organization $organization, Region $region, string $projectId, string $name, ?string $description, User $user): SecurityGroup
    {
        if (strtolower($name) === 'default') {
            throw ValidationException::withMessages(['name' => '"default" is the cloud\'s own group: choose another name.']);
        }

        return DB::transaction(function () use ($organization, $region, $projectId, $name, $description, $user): SecurityGroup {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $live = SecurityGroup::query()->where('project_id', $projectId)->where('region_id', $region->id)->where('status', 'ready')->get();
            if ($live->contains(fn (SecurityGroup $g): bool => strtolower($g->name) === strtolower($name))) {
                throw ValidationException::withMessages(['name' => 'This project already has a security group with this name in the region.']);
            }
            if ($live->count() >= self::MAX_PER_PROJECT) {
                throw ValidationException::withMessages(['name' => 'A project has at most '.self::MAX_PER_PROJECT.' security groups in a region.']);
            }
            try {
                $id = $this->connections->forOrganization($region->id, 'virtual_machines', $organization->id, $projectId)->createSecurityGroup($name, $description);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['name' => $error->getMessage()]);
            }

            return SecurityGroup::query()->create(['organization_id' => $organization->id, 'project_id' => $projectId, 'region_id' => $region->id, 'name' => $name,
                'description' => $description, 'status' => 'ready', 'provider_group_id' => $id,
                'provider_account' => $this->connections->accountOf($region->id, 'virtual_machines', $organization->id),
                'provider_project' => $this->connections->projectOf($region->id, 'virtual_machines', $projectId), 'created_by' => $user->id]);
        });
    }

    public function rename(SecurityGroup $group, string $name): SecurityGroup
    {
        if (strtolower($name) === 'default') {
            throw ValidationException::withMessages(['name' => '"default" is the cloud\'s own group: choose another name.']);
        }
        if ($name === $group->name) {
            return $group;
        }

        return DB::transaction(function () use ($group, $name): SecurityGroup {
            Organization::query()->whereKey($group->organization_id)->lockForUpdate()->first();
            if (SecurityGroup::query()->where('project_id', $group->project_id)->where('region_id', $group->region_id)->where('status', 'ready')->whereKeyNot($group->id)
                ->whereRaw('lower(name) = ?', [strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['name' => 'This project already has a security group with this name in the region.']);
            }
            try {
                $this->connections->forRegion($group->region_id)->renameSecurityGroup($group->provider_group_id, $name);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['name' => $error->getMessage()]);
            }
            $group->forceFill(['name' => $name])->save();

            return $group;
        });
    }

    public function delete(SecurityGroup $group): void
    {
        if ($group->machines()->whereNotIn('status', [MachineStatus::Destroyed->value, MachineStatus::Failed->value])->exists()) {
            throw new ConflictHttpException('Machines are still in it: take them out first (stop a machine, then Change security groups).');
        }
        try {
            $this->connections->forRegion($group->region_id)->deleteSecurityGroup($group->provider_group_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $group->forceFill(['status' => 'deleted'])->save();
    }

    /** @param  array{direction: string, protocol: string, start_port: ?int, end_port: ?int, cidr: string}  $input */
    public function addRule(SecurityGroup $group, array $input): SecurityGroupRule
    {
        $ports = in_array($input['protocol'], ['icmp', 'all'], true) ? [null, null] : [$input['start_port'], $input['end_port'] ?? $input['start_port']];
        if ($ports[0] !== null && $ports[1] < $ports[0]) {
            throw ValidationException::withMessages(['end_port' => 'The end port comes after the start port.']);
        }

        return DB::transaction(function () use ($group, $input, $ports): SecurityGroupRule {
            SecurityGroup::query()->whereKey($group->id)->lockForUpdate()->first();
            $live = SecurityGroupRule::query()->where('security_group_id', $group->id)->whereIn('status', ['adding', 'active'])->get();
            if ($live->count() >= self::MAX_RULES) {
                throw ValidationException::withMessages(['protocol' => 'A security group has at most '.self::MAX_RULES.' rules.']);
            }
            if ($live->contains(fn (SecurityGroupRule $r): bool => $r->direction === $input['direction'] && $r->protocol === $input['protocol'] && [$r->start_port, $r->end_port] === $ports && $r->cidr === $input['cidr'])) {
                throw ValidationException::withMessages(['start_port' => 'This rule is already there.']);
            }
            try {
                $job = $this->connections->forRegion($group->region_id)->addSecurityGroupRule($group->provider_group_id, $input['direction'], $input['protocol'], $ports[0], $ports[1], $input['cidr']);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['protocol' => $error->getMessage()]);
            }

            return SecurityGroupRule::query()->create(['security_group_id' => $group->id, 'direction' => $input['direction'], 'protocol' => $input['protocol'], 'start_port' => $ports[0],
                'end_port' => $ports[1], 'cidr' => $input['cidr'], 'status' => 'adding', 'provider_job_id' => $job->id]);
        });
    }

    public function removeRule(SecurityGroupRule $rule): SecurityGroupRule
    {
        $this->settle($rule->securityGroup);
        $rule->refresh();
        if ($rule->status === 'failed') {
            $rule->forceFill(['status' => 'deleted'])->save();

            return $rule;
        }
        if ($rule->status !== 'active' || $rule->provider_rule_id === null) {
            throw new ConflictHttpException("This rule is {$rule->status}; it can't be deleted now.");
        }
        try {
            $job = $this->connections->forRegion($rule->securityGroup->region_id)->removeSecurityGroupRule($rule->direction, $rule->provider_rule_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $rule->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $rule;
    }

    /**
     * Sets a stopped machine's groups, all at once (none: the cloud's default group): its project's and region's, of
     * its cloud owner, on a security-group network.
     *
     * @param  list<string>  $groupIds
     */
    public function setForMachine(Machine $machine, array $groupIds, User $user): Machine
    {
        if ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null || $machine->provider_vm_id === null) {
            throw new ConflictHttpException('Stop the machine first: its security groups change while it is stopped.');
        }
        $network = Network::query()->find($machine->network_id);
        if ($network === null || ! self::on($network)) {
            throw new ConflictHttpException('Its network has no security groups: use its firewall or network ACL.');
        }
        $groups = $this->choose($machine->organization_id, $machine->project_id, $machine->region_id, $groupIds, $machine->provider_account, $machine->provider_project);
        try {
            $this->connections->forRegion($machine->region_id)->setVmSecurityGroups($machine->provider_vm_id, array_values(array_map('strval', $groups->pluck('provider_group_id')->all())));
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['security_group_ids' => $error->getMessage()]);
        }
        $machine->securityGroups()->sync($groups->pluck('id')->all());
        MachineEvent::record($machine->id, 'security_groups', 'succeeded', $groups->isEmpty() ? 'The default group' : $groups->pluck('name')->implode(', '), $user->id);

        return $machine;
    }

    /**
     * Ready groups of a project and region, of the given cloud owner (a machine's).
     *
     * @param  list<string>  $groupIds
     * @return Collection<int, SecurityGroup>
     */
    public function choose(string $organizationId, string $projectId, string $regionId, array $groupIds, ?string $account, ?string $project): Collection
    {
        $groups = SecurityGroup::query()->where('organization_id', $organizationId)->where('project_id', $projectId)->where('region_id', $regionId)->where('status', 'ready')
            ->whereIn('id', $groupIds)->get();
        if ($groups->count() !== count(array_unique($groupIds))) {
            throw ValidationException::withMessages(['security_group_ids' => 'Choose security groups of the machine\'s project and region.']);
        }
        if ($groups->contains(fn (SecurityGroup $g): bool => $g->provider_account !== $account || $g->provider_project !== $project)) {
            throw ValidationException::withMessages(['security_group_ids' => 'A group is in another cloud account or project than the machine.']);
        }

        return $groups;
    }

    public function settle(SecurityGroup $group): void
    {
        $cloud = $this->connections->forRegion($group->region_id);
        foreach (SecurityGroupRule::query()->where('security_group_id', $group->id)->whereNotNull('provider_job_id')->get() as $rule) {
            $job = $cloud->job((string) $rule->provider_job_id);
            if (! $job->isFinished()) {
                continue;
            }
            $ok = $job->status === 'succeeded';
            $id = $ok && $rule->status === 'adding' ? $cloud->securityGroupRuleId($group->provider_group_id, $rule->direction, $rule->protocol, $rule->start_port, $rule->end_port, $rule->cidr) : $rule->provider_rule_id;
            $rule->forceFill(['provider_job_id' => null, 'provider_rule_id' => $id, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                'status' => $rule->status === 'adding' ? ($ok ? 'active' : 'failed') : ($ok ? 'deleted' : 'active')])->save();
        }
    }

    public function settleAll(): int
    {
        $groups = SecurityGroup::query()->whereIn('id', SecurityGroupRule::query()->whereNotNull('provider_job_id')->select('security_group_id'))->limit(200)->get();
        foreach ($groups as $group) {
            try {
                $this->settle($group);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $groups->count();
    }
}
