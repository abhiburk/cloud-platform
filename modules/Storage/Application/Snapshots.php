<?php

declare(strict_types=1);

namespace Modules\Storage\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Extra;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Domain\VolumeStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Snapshots (docs/OPEN_ITEMS.md #8b), as in CloudStack. Of a volume: take one of a ready volume, revert the volume to it
 * (detached, or its machine stopped), delete it. Of a machine (VM snapshot, disk-only): all its disks at once, running
 * or stopped; revert while stopped; deleted with the machine. Billed per GB-hour with CloudBill (storage.snapshot) from when it is
 * ready until it is deleted; the price is the enabled "snapshot" extra's, set in CloudBill.
 */
final class Snapshots
{
    /** Kept per volume or machine at once, like CloudStack's snapshot limits. */
    public const int MAX_PER_VOLUME = 10;

    public function __construct(private Connections $connections, private BillableResources $billing, private Ordering $ordering, private Quotas $quotas) {}

    public function price(BillingProfile $profile, int $sizeGb): ?PriceReference
    {
        $reference = Extra::query()->where('kind', 'snapshot')->where('is_enabled', true)->first()?->priceReference()?->times(max(1, $sizeGb));

        return $reference === null ? null : $this->ordering->first($profile, [$reference]);
    }

    public function create(Organization $organization, Volume $volume, User $user, string $name): Snapshot
    {
        $volume = app(Volumes::class)->refresh($volume);
        if (! in_array($volume->status, [VolumeStatus::Available, VolumeStatus::Attached], true) || $volume->provider_volume_id === null) {
            throw new ConflictHttpException("This volume is {$volume->status->value}; take a snapshot once it is available or attached.");
        }
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $price = $this->price($profile, $volume->size_gb) ?? throw ValidationException::withMessages(['name' => 'Snapshots are not offered right now.']);
        $this->ordering->check($profile, [$price], null);

        return DB::transaction(function () use ($organization, $volume, $user, $name, $price): Snapshot {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time per organization
            self::checkRoom('volume_id', $volume->id, 'volume', $name);
            $this->quotas->check($organization->id, $volume->project_id, $volume->region_id, ['storage.snapshots' => 1, 'storage.snapshot_gb' => $volume->size_gb], 'name');
            try {
                $job = $this->connections->forRegion($volume->region_id)->createSnapshot((string) $volume->provider_volume_id, $name);
            } catch (ProviderError $error) {
                throw new ConflictHttpException($error->getMessage());
            }

            return Snapshot::query()->create(['organization_id' => $organization->id, 'project_id' => $volume->project_id, 'kind' => 'volume', 'volume_id' => $volume->id, 'name' => $name,
                'size_gb' => $volume->size_gb, 'status' => 'creating', 'pending_operation' => 'create', 'provider_snapshot_id' => $job->resourceId,
                'provider_job_id' => $job->id, 'price_reference' => $price->toArray(), 'created_by' => $user->id]);
        });
    }

    /** A machine snapshot: every disk of the machine at once (CloudStack VM snapshot, disk-only), running or stopped. */
    public function createForMachine(Organization $organization, Machine $machine, User $user, string $name, bool $withMemory = false): Snapshot
    {
        if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true) || $machine->pending_operation !== null || $machine->provider_vm_id === null) {
            throw new ConflictHttpException("This machine is {$machine->status->value}; take a snapshot once it is running or stopped.");
        }
        $sizeGb = (int) Volume::query()->where('machine_id', $machine->id)->whereNotIn('status', ['deleted', 'failed'])->sum('size_gb');
        $sizeGb = max($sizeGb, (int) $machine->boot_disk_gb);   // a size with its own disk has no boot volume row
        if ($withMemory) {
            // The cloud keeps the memory of a running machine only, and stores it with the disks: billed with them.
            if ($machine->status !== MachineStatus::Running) {
                throw ValidationException::withMessages(['snapshot_memory' => 'Memory is snapshotted only while the machine runs.']);
            }
            $sizeGb += (int) ceil($machine->loadMissing('size')->size->memory_mb / 1024);
        }
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $price = $this->price($profile, $sizeGb) ?? throw ValidationException::withMessages(['name' => 'Snapshots are not offered right now.']);
        $this->ordering->check($profile, [$price], null);

        return DB::transaction(function () use ($organization, $machine, $user, $name, $price, $sizeGb, $withMemory): Snapshot {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time per organization
            self::checkRoom('machine_id', $machine->id, 'machine', $name);
            $this->quotas->check($organization->id, $machine->project_id, $machine->region_id, ['storage.snapshots' => 1, 'storage.snapshot_gb' => $sizeGb], 'name');
            try {
                $job = $this->connections->forRegion($machine->region_id)->createVmSnapshot((string) $machine->provider_vm_id, $name, $withMemory);
            } catch (ProviderError $error) {
                throw new ConflictHttpException($error->getMessage());
            }

            MachineEvent::record($machine->id, 'snapshot', 'requested', $name.($withMemory ? ' (with memory)' : ''), $user->id);

            return Snapshot::query()->create(['organization_id' => $organization->id, 'project_id' => $machine->project_id, 'kind' => 'machine', 'machine_id' => $machine->id,
                'name' => $name, 'size_gb' => $sizeGb, 'with_memory' => $withMemory, 'status' => 'creating', 'pending_operation' => 'create', 'provider_snapshot_id' => $job->resourceId,
                'provider_job_id' => $job->id, 'price_reference' => $price->toArray(), 'created_by' => $user->id]);
        });
    }

    /**
     * Puts the volume (or every disk of the machine) back as it was when the snapshot was taken; everything written
     * since is lost. A volume must be detached or its machine stopped; a machine must be stopped (and stays stopped).
     */
    public function revert(Snapshot $snapshot): Snapshot
    {
        $snapshot = $this->refresh($snapshot);
        if ($snapshot->kind === 'machine') {
            $machine = $snapshot->machine;
            if ($snapshot->status !== 'ready' || $machine === null) {
                throw new ConflictHttpException('Only a ready snapshot can be reverted to.');
            }
            if ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null) {
                throw new ConflictHttpException("Stop {$machine->name} first: a machine is reverted while it is stopped.");
            }
            if (Snapshot::query()->where('machine_id', $machine->id)->where('status', 'reverting')->exists()) {
                throw new ConflictHttpException('This machine is already being reverted.');
            }

            MachineEvent::record($machine->id, 'snapshot_revert', 'requested', $snapshot->name);

            return $this->start($snapshot, 'revert', fn () => $this->cloudOf($snapshot)->revertToVmSnapshot((string) $snapshot->provider_snapshot_id), 'reverting');
        }
        $volume = app(Volumes::class)->refresh($snapshot->volume ?? throw new ConflictHttpException('Its volume is gone.'));
        $machine = $volume->machine_id === null ? null : Machine::query()->find($volume->machine_id);
        if ($snapshot->status !== 'ready' || ! in_array($volume->status, [VolumeStatus::Available, VolumeStatus::Attached], true)) {
            throw new ConflictHttpException('Only a ready snapshot of an existing volume can be reverted to.');
        }
        if ($machine !== null && ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null)) {
            throw new ConflictHttpException("Stop {$machine->name} first: a volume is reverted while nothing writes to it.");
        }
        if (Snapshot::query()->where('volume_id', $volume->id)->where('status', 'reverting')->exists()) {
            throw new ConflictHttpException('This volume is already being reverted.');
        }

        // shortcut: the volume and machine aren't marked busy during the revert (seconds in CloudStack); the provider refuses overlapping volume jobs.
        return $this->start($snapshot, 'revert', fn () => $this->cloudOf($snapshot)->revertSnapshot((string) $snapshot->provider_snapshot_id), 'reverting');
    }

    public function delete(Snapshot $snapshot): Snapshot
    {
        $snapshot = $this->refresh($snapshot);
        if (! in_array($snapshot->status, ['ready', 'failed'], true) || $snapshot->provider_snapshot_id === null) {
            throw new ConflictHttpException("This snapshot is {$snapshot->status}; it can't be deleted now.");
        }

        if ($snapshot->kind === 'machine' && $snapshot->machine_id !== null) {
            MachineEvent::record($snapshot->machine_id, 'snapshot_delete', 'requested', $snapshot->name);
        }

        return $this->start($snapshot, 'delete', fn () => $snapshot->kind === 'machine' ? $this->cloudOf($snapshot)->deleteVmSnapshot((string) $snapshot->provider_snapshot_id)
            : $this->cloudOf($snapshot)->deleteSnapshot((string) $snapshot->provider_snapshot_id), 'deleting');
    }

    /** A destroyed machine's snapshots went with it (CloudStack): ended here too, so their billing stops. */
    public function machineDestroyed(string $machineId): void
    {
        foreach (Snapshot::query()->where('machine_id', $machineId)->where('status', '!=', 'deleted')->get() as $snapshot) {
            $snapshot->forceFill(['status' => 'deleted', 'pending_operation' => null, 'removed_at' => now()])->save();
            $this->syncBilling($snapshot);
        }
    }

    private static function checkRoom(string $column, string $id, string $what, string $name): void
    {
        $kept = Snapshot::query()->where($column, $id)->whereNotIn('status', ['deleted', 'failed'])->get(['name']);
        if ($kept->count() >= self::MAX_PER_VOLUME) {
            throw ValidationException::withMessages(['name' => "A {$what} keeps up to ".self::MAX_PER_VOLUME.' snapshots. Delete an old one first.']);
        }
        if ($kept->contains('name', $name)) {
            throw ValidationException::withMessages(['name' => "This {$what} already has a snapshot with this name."]);
        }
    }

    /** Settles a finished provider job, then finishes any CloudBill call still open. Safe to call at any time. */
    public function refresh(Snapshot $snapshot): Snapshot
    {
        if ($snapshot->provider_job_id !== null && $snapshot->pending_operation !== null) {
            $job = $this->cloudOf($snapshot)->job($snapshot->provider_job_id);
            if ($job->isFinished()) {
                $snapshot = DB::transaction(function () use ($snapshot, $job): Snapshot {
                    $locked = Snapshot::query()->whereKey($snapshot->id)->lockForUpdate()->firstOrFail();
                    if ($locked->provider_job_id === $job->id && $locked->pending_operation !== null) {
                        $this->apply($locked, $job);
                    }

                    return $locked;
                });
            }
        }
        $this->syncBilling($snapshot);

        return $snapshot;
    }

    /** @param  callable(): AsyncJob  $call */
    private function start(Snapshot $snapshot, string $operation, callable $call, string $during): Snapshot
    {
        try {
            $job = $call();
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $snapshot->forceFill(['status' => $during, 'pending_operation' => $operation, 'provider_job_id' => $job->id, 'failure_message' => null])->save();

        return $snapshot;
    }

    private function apply(Snapshot $snapshot, AsyncJob $job): void
    {
        $ok = $job->status === 'succeeded';
        $operation = (string) $snapshot->pending_operation;
        if ($snapshot->kind === 'machine' && $snapshot->machine_id !== null) {
            MachineEvent::record($snapshot->machine_id, match ($operation) {
                'revert' => 'snapshot_revert', 'delete' => 'snapshot_delete', default => 'snapshot'
            }, $ok ? 'succeeded' : 'failed', $ok ? $snapshot->name : $job->error, '');
        }
        $snapshot->forceFill(['pending_operation' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500), ...match ($operation) {
            'create' => $ok ? ['status' => 'ready', 'ready_at' => now()] : ['status' => 'failed'],
            'delete' => $ok ? ['status' => 'deleted', 'removed_at' => now()] : ['status' => 'ready'],
            default => ['status' => 'ready'],   // revert: the snapshot itself is unchanged either way
        }])->save();
        // A snapshot with memory brings the machine back running, as it was.
        if ($operation === 'revert' && $ok && $snapshot->with_memory && $snapshot->machine_id !== null) {
            Machine::query()->whereKey($snapshot->machine_id)->where('status', MachineStatus::Stopped->value)->update(['status' => MachineStatus::Running->value, 'running_since' => now()]);
        }
    }

    /** Registers a ready snapshot with CloudBill and terminates a deleted one; retried by platform:volumes:sync until it works. */
    private function syncBilling(Snapshot $snapshot): void
    {
        $readyAt = $snapshot->ready_at;
        $register = $readyAt !== null && $snapshot->billed_at === null;
        $terminate = $snapshot->status === 'deleted' && $snapshot->billed_at !== null && $snapshot->billing_ended_at === null;
        if (! $register && ! $terminate) {
            return;
        }
        try {
            if ($register) {
                $profile = BillingProfile::query()->where('organization_id', $snapshot->organization_id)->firstOrFail();
                $reference = $snapshot->price_reference;
                $this->billing->register($profile, 'storage.snapshot', $snapshot->id, $reference['offering'], "{$snapshot->name} ({$snapshot->size_gb} GB {$snapshot->kind} snapshot)", $readyAt,
                    ['project_id' => $snapshot->project_id, 'kind' => $snapshot->kind, ...($snapshot->kind === 'machine' ? ['machine_id' => (string) $snapshot->machine_id] : ['volume_id' => (string) $snapshot->volume_id])], $reference['billing_cycle'], $reference['quantity'] ?? (string) $snapshot->size_gb);
                $snapshot->forceFill(['billed_at' => now()])->save();
            }
            if ($snapshot->status === 'deleted' && $snapshot->billed_at !== null && $snapshot->billing_ended_at === null) {
                $this->billing->terminate('storage.snapshot', $snapshot->id, $snapshot->removed_at ?? now());
                $snapshot->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:volumes:sync tries again
        }
    }

    /** The cloud of the snapshot's machine or volume (its region's). */
    private function cloudOf(Snapshot $snapshot): CloudProvider
    {
        $regionId = $snapshot->kind === 'machine' ? Machine::query()->whereKey($snapshot->machine_id)->value('region_id') : Volume::query()->whereKey($snapshot->volume_id)->value('region_id');

        return $this->connections->forRegion((string) $regionId);
    }
}
