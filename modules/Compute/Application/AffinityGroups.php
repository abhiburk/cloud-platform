<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\AffinityGroup;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Affinity groups (as CloudStack's Compute → Affinity groups): made in the cloud account or project of their project,
 * deleted once no machine is in them; a stopped machine's groups changed together (updateVMAffinityGroup), from its
 * project and region. Free. Jobs, settled when read and by platform:machines:sync.
 */
final readonly class AffinityGroups
{
    public const int MAX_PER_PROJECT = 50;

    public function __construct(private Connections $connections) {}

    public function create(Organization $organization, Region $region, string $projectId, string $name, string $type, ?string $description, User $user): AffinityGroup
    {
        return DB::transaction(function () use ($organization, $region, $projectId, $name, $type, $description, $user): AffinityGroup {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $live = AffinityGroup::query()->where('project_id', $projectId)->where('region_id', $region->id)->whereIn('status', ['creating', 'ready', 'deleting'])->get();
            if ($live->contains('name', $name)) {
                throw ValidationException::withMessages(['name' => 'This project already has an affinity group with this name in the region.']);
            }
            if ($live->count() >= self::MAX_PER_PROJECT) {
                throw ValidationException::withMessages(['name' => 'A project has at most '.self::MAX_PER_PROJECT.' affinity groups in a region.']);
            }
            try {
                $job = $this->connections->forOrganization($region->id, 'virtual_machines', $organization->id, $projectId)->createAffinityGroup($name, $type, $description);
            } catch (ProviderError $error) {
                throw ValidationException::withMessages(['name' => $error->getMessage()]);
            }

            return AffinityGroup::query()->create(['organization_id' => $organization->id, 'project_id' => $projectId, 'region_id' => $region->id, 'name' => $name, 'type' => $type,
                'description' => $description, 'status' => 'creating', 'provider_group_id' => $job->resourceId, 'provider_job_id' => $job->id,
                'provider_account' => $this->connections->accountOf($region->id, 'virtual_machines', $organization->id),
                'provider_project' => $this->connections->projectOf($region->id, 'virtual_machines', $projectId), 'created_by' => $user->id]);
        });
    }

    public function delete(AffinityGroup $group): AffinityGroup
    {
        $group = $this->settle($group);
        if ($group->status === 'failed') {
            $group->forceFill(['status' => 'deleted'])->save();

            return $group;
        }
        if ($group->status !== 'ready') {
            throw new ConflictHttpException("This affinity group is {$group->status}.");
        }
        if ($group->machines()->whereNotIn('status', ['destroyed', 'failed'])->exists()) {
            throw new ConflictHttpException('Machines are still in it: take them out first (Change affinity, while stopped).');
        }
        try {
            $job = $this->connections->forRegion($group->region_id)->deleteAffinityGroup((string) $group->provider_group_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $group->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $group;
    }

    /** @param  list<string>  $groupIds  all the groups it should be in (none: out of every group) */
    public function setForMachine(Machine $machine, array $groupIds, User $user): Machine
    {
        if ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null || $machine->provider_vm_id === null) {
            throw new ConflictHttpException('Stop the machine first: its affinity groups change while it is stopped.');
        }
        $groups = AffinityGroup::query()->whereIn('id', $groupIds)->where('organization_id', $machine->organization_id)->where('project_id', $machine->project_id)
            ->where('region_id', $machine->region_id)->where('status', 'ready')->get();
        if ($groups->count() !== count(array_unique($groupIds))) {
            throw ValidationException::withMessages(['affinity_group_ids' => 'Choose ready affinity groups of the machine\'s project and region.']);
        }
        if ($groups->contains(fn (AffinityGroup $g): bool => $g->provider_account !== $machine->provider_account || $g->provider_project !== $machine->provider_project)) {
            throw ValidationException::withMessages(['affinity_group_ids' => 'A group is in another cloud account or project than the machine.']);
        }
        try {
            $job = $this->connections->forRegion($machine->region_id)->setAffinityGroups($machine->provider_vm_id, array_values(array_map('strval', $groups->pluck('provider_group_id')->all())));
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['affinity_group_ids' => $error->getMessage()]);
        }
        $machine->forceFill(['pending_operation' => 'set_affinity', 'provider_job_id' => $job->id, 'pending_affinity' => $groups->pluck('id')->all(), 'failure_message' => null])->save();
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => 'set_affinity', 'outcome' => 'requested', 'user_id' => $user->id,
            'message' => $groups->isEmpty() ? 'No affinity groups' : 'Groups: '.$groups->pluck('name')->implode(', ')]);

        return $machine;
    }

    public function settle(AffinityGroup $group): AffinityGroup
    {
        if ($group->provider_job_id !== null && ($job = $this->connections->forRegion($group->region_id)->job($group->provider_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            $group->forceFill(['provider_job_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                'status' => $group->status === 'creating' ? ($ok ? 'ready' : 'failed') : ($ok ? 'deleted' : 'ready')])->save();
        }

        return $group;
    }

    public function settleAll(): int
    {
        $groups = AffinityGroup::query()->whereNotNull('provider_job_id')->limit(200)->get();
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
