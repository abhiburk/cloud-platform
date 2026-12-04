<?php

declare(strict_types=1);

namespace Modules\Storage\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Commitments;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\ResourceBilling;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\VolumePlan;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Application\Networks;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Domain\VolumeStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Data volumes from order to deletion (docs/VOLUMES_AND_IPS.md). Provider jobs settle when a volume is read and every
 * minute (platform:volumes:sync). Billing: registered with CloudBill (storage.volume, quantity = GB) once the disk
 * exists, so a failed create costs nothing; billed attached or not; terminated when deleted.
 */
final readonly class Volumes
{
    public const int MIN_GB = 10;

    public const int MAX_GB = 2000;

    public function __construct(private Connections $connections, private BillableResources $billing, private Ordering $ordering, private Commitments $commitments, private Quotas $quotas) {}

    /** A storage class's price for a size and cycle on this account (null: not offered). */
    public function price(BillingProfile $profile, int $sizeGb, BillingCycle $cycle, Extra $class): ?PriceReference
    {
        return $this->ordering->first($profile, $class->candidates($cycle, $sizeGb));
    }

    /** The class a volume was made in; older volumes without one: the region's first class. */
    public function classOf(Volume $volume): Extra
    {
        return ($volume->storage_class_id === null ? null : Extra::query()->find($volume->storage_class_id)) ?? Extra::storageClass(null, $volume->region_id, 'size_gb');
    }

    /**
     * A new volume: of a plan, a custom size, or a copy of a volume snapshot ($from: its size, class and cloud account).
     *
     * @param  array{name: string, region_id: string, size_gb: int, billing_cycle: string, paid_monthly?: bool, virtual_machine_id: string|null, project_id: string, storage_class_id?: string|null, volume_plan_id?: string|null}  $input
     */
    public function create(Organization $organization, User $user, array $input, bool $prechecked = false, ?Snapshot $from = null): Volume
    {
        $source = null;
        if ($from !== null) {
            $source = $from->kind === 'volume' && $from->status === 'ready' && $from->volume_id !== null ? Volume::query()->find($from->volume_id) : null;
            if ($source === null || $from->organization_id !== $organization->id || $from->provider_snapshot_id === null) {
                throw new ConflictHttpException('Only a ready snapshot of a volume can become a new volume.');
            }
            $input = [...$input, 'region_id' => $source->region_id, 'size_gb' => $from->size_gb, 'storage_class_id' => $this->classOf($source)->id, 'volume_plan_id' => null, 'project_id' => $from->project_id];
        }
        $cycle = BillingCycle::tryFrom($input['billing_cycle']) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose one of the billing options on offer.']);
        $paidMonthly = Commitments::paidMonthly($cycle, $input['paid_monthly'] ?? false);
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered regions.']);
        $machine = $input['virtual_machine_id'] === null ? null : $this->attachable($organization->id, $input['virtual_machine_id'], $region->id, $input['project_id']);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        // A plan: a fixed size of its class, made with the plan's fixed-size offering; otherwise a custom size of the class.
        $plan = ($input['volume_plan_id'] ?? null) === null ? null
            : VolumePlan::offered((string) $input['volume_plan_id'], $region->id) ?? throw ValidationException::withMessages(['volume_plan_id' => 'This plan is not offered in this region.']);
        $class = Extra::storageClass($plan->storage_class_id ?? $input['storage_class_id'] ?? null, $region->id, $plan === null ? 'storage_class_id' : 'volume_plan_id');
        if ($plan !== null) {
            $input['size_gb'] = $plan->size_gb;
        }
        $price = $this->price($profile, $input['size_gb'], $cycle, $class) ?? throw ValidationException::withMessages(['billing_cycle' => "{$class->name} is not offered {$cycle->label()} right now."]);
        if (! $prechecked) {   // ordered with a machine: the wallet and the limit were checked with that order
            $paidMonthly ? $this->ordering->checkPaidMonthly($profile, [$price]) : $this->ordering->check($profile, [$price], $cycle->isHourly() ? null : $cycle->unit());
        }

        $volume = DB::transaction(function () use ($organization, $user, $input, $region, $machine, $price, $cycle, $paidMonthly, $prechecked, $class, $plan): Volume {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time per organization
            $live = Volume::query()->where('organization_id', $organization->id)->whereNotIn('status', ['deleted', 'failed'])->get();
            if (! $prechecked) {   // ordered with a machine: counted with its order
                $this->quotas->check($organization->id, $input['project_id'], $region->id, ['storage.disk_gb' => $input['size_gb'], 'storage.volumes' => 1], 'size_gb');
            }
            if ($live->contains(fn (Volume $v): bool => $v->name === $input['name'] && $v->project_id === $input['project_id'])) {
                throw ValidationException::withMessages(['name' => 'This project already has a volume with this name.']);
            }

            return Volume::query()->create([
                'organization_id' => $organization->id, 'project_id' => $input['project_id'], 'name' => $input['name'], 'region_id' => $region->id, 'size_gb' => $input['size_gb'], 'storage_class_id' => $class->id, 'volume_plan_id' => $plan?->id,
                'billing_cycle' => $cycle->value, 'paid_monthly' => $paidMonthly, 'price_reference' => $price->toArray(), 'status' => VolumeStatus::Creating, 'pending_operation' => 'create',
                'attach_to_machine_id' => $machine?->id, 'created_by' => $user->id,
            ]);
        });

        // Made in the cloud after the response: the organization's first one there also makes its cloud account or project.
        Background::run(function () use ($volume, $machine, $region, $class, $plan, $source, $from): void {
            try {
                // Made for a machine: in the machine's account (CloudStack attaches only within one account); otherwise the organization's.
                $cloud = $source !== null ? $this->connections->forOwner($region->id, 'volumes', $volume->organization_id, $source->provider_account, $source->provider_project)
                    : ($machine !== null ? $this->connections->forOwner($region->id, 'volumes', $volume->organization_id, $machine->fresh()?->provider_account, $machine->fresh()?->provider_project)
                    : $this->connections->forOrganization($region->id, 'volumes', $volume->organization_id, $volume->project_id));
                $job = $source !== null ? $cloud->createVolume($volume->name, $region->provider_zone_id, $volume->size_gb, snapshotId: (string) $from->provider_snapshot_id)
                    : ($plan !== null ? $cloud->createVolume($volume->name, $region->provider_zone_id, $volume->size_gb, $plan->offeringIn($region->id)?->offering_id, fixedSize: true)
                    : $cloud->createVolume($volume->name, $region->provider_zone_id, $volume->size_gb, $class->offeringIn($region->id)?->offering_id));
                $volume->forceFill(['provider_volume_id' => $job->resourceId, 'provider_job_id' => $job->id,
                    'provider_account' => $source !== null ? $source->provider_account : ($machine !== null ? $machine->fresh()?->provider_account : $this->connections->accountOf($region->id, 'volumes', $volume->organization_id)),
                    'provider_project' => $source !== null ? $source->provider_project : ($machine !== null ? $machine->fresh()?->provider_project : $this->connections->projectOf($region->id, 'volumes', $volume->project_id))])->save();
            } catch (Throwable $error) {
                $volume->forceFill(['status' => VolumeStatus::Failed, 'pending_operation' => null, 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
            }
        });

        return $volume;
    }

    /**
     * Records data disks the cloud attached to a machine without the portal (a disk restored from a backup) as volumes of
     * the machine's project, in its region's first storage class, billed hourly from now like any volume.
     */
    public function adopt(Machine $machine): void
    {
        $cloud = $this->connections->forRegion($machine->region_id, 'volumes');
        $known = Volume::query()->whereNotNull('provider_volume_id')->pluck('provider_volume_id')->all();
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        foreach ($cloud->machineDataVolumes((string) $machine->provider_vm_id) as $disk) {
            if (in_array($disk->id, $known, true)) {
                continue;
            }
            $class = Extra::storageClass(null, $machine->region_id);
            $price = $this->price($profile, max(1, $disk->sizeGb), BillingCycle::hourly(), $class);
            if ($price === null) {
                report(new \RuntimeException("Restored volume {$disk->id} not recorded: volumes are not priced hourly."));

                continue;
            }
            $name = trim((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($disk->name)), '-') ?: 'restored';
            $volume = Volume::query()->create(['organization_id' => $machine->organization_id, 'project_id' => $machine->project_id, 'name' => mb_substr($name, 0, 63), 'kind' => 'data',
                'region_id' => $machine->region_id, 'size_gb' => max(1, $disk->sizeGb), 'storage_class_id' => $class->id, 'billing_cycle' => BillingCycle::HOURLY, 'paid_monthly' => false,
                'price_reference' => $price->toArray(), 'status' => VolumeStatus::Attached, 'machine_id' => $machine->id, 'device_id' => $disk->deviceId, 'provider_volume_id' => $disk->id,
                'provider_account' => $machine->provider_account, 'provider_project' => $machine->provider_project, 'ready_at' => now()]);
            $this->refresh($volume);   // registers it with CloudBill
        }
    }

    public function attach(Volume $volume, string $machineId): Volume
    {
        self::notBoot($volume);
        $volume = $this->refresh($volume);
        if ($volume->status !== VolumeStatus::Available) {
            throw new ConflictHttpException("This volume is {$volume->status->value}; it can be attached once it is available.");
        }
        $machine = $this->attachable($volume->organization_id, $machineId, $volume->region_id, $volume->project_id);
        if ($machine->provider_account !== $volume->provider_account) {
            throw ValidationException::withMessages(['virtual_machine_id' => "{$volume->name} and {$machine->name} belong to different cloud accounts (one was made before your organization had its own), so they can't be attached."]);
        }
        if ($machine->provider_project !== $volume->provider_project) {
            throw ValidationException::withMessages(['virtual_machine_id' => "{$volume->name} and {$machine->name} are in different cloud projects, so they can't be attached."]);
        }

        MachineEvent::record($machine->id, 'volume_attach', 'requested', $volume->name);

        return $this->start($volume, 'attach', fn () => $this->connections->forRegion($volume->region_id, 'volumes')->attachVolume((string) $volume->provider_volume_id, (string) $machine->provider_vm_id), VolumeStatus::Attaching, ['attach_to_machine_id' => $machine->id]);
    }

    public function detach(Volume $volume): Volume
    {
        self::notBoot($volume);
        $volume = $this->refresh($volume);
        if ($volume->status !== VolumeStatus::Attached) {
            throw new ConflictHttpException('This volume is not attached.');
        }

        if ($volume->machine_id !== null) {
            MachineEvent::record($volume->machine_id, 'volume_detach', 'requested', $volume->name);
        }

        return $this->start($volume, 'detach', fn () => $this->connections->forRegion($volume->region_id, 'volumes')->detachVolume((string) $volume->provider_volume_id), VolumeStatus::Detaching);
    }

    /**
     * Grows a volume, boot disk or data (CloudStack resizeVolume): never shrinks. CloudBill bills the new size from then;
     * a fixed term needs the wallet to cover the new size's period.
     */
    public function grow(Volume $volume, ?int $sizeGb, ?string $planId = null): Volume
    {
        $volume = $this->refresh($volume);
        // To a plan of its class (its fixed-size offering), or to a custom size: a plan's volume moves to the class's
        // custom-size offering (both CloudStack's changeOfferingForVolume); a custom one is just resized.
        $plan = null;
        if ($planId !== null) {
            $plan = VolumePlan::offered($planId, $volume->region_id) ?? throw ValidationException::withMessages(['volume_plan_id' => 'This plan is not offered in this region.']);
            if ($plan->storage_class_id !== $volume->storage_class_id || $volume->kind === 'boot') {
                throw ValidationException::withMessages(['volume_plan_id' => 'Choose a plan of the volume\'s own storage class.']);
            }
            $sizeGb = $plan->size_gb;
        }
        $sizeGb ??= throw ValidationException::withMessages(['size_gb' => 'Choose a size or a plan.']);
        if (! in_array($volume->status, [VolumeStatus::Available, VolumeStatus::Attached], true) || $volume->provider_volume_id === null) {
            throw new ConflictHttpException("This volume is {$volume->status->value}; it can grow once it is available or attached.");
        }
        if ($sizeGb <= $volume->size_gb || $sizeGb > self::MAX_GB) {
            throw ValidationException::withMessages(['size_gb' => "Choose a size above {$volume->size_gb} GB, up to ".self::MAX_GB.' GB. A disk can grow but never shrink.']);
        }
        $this->quotas->check($volume->organization_id, $volume->project_id, $volume->region_id, ['storage.disk_gb' => $sizeGb - $volume->size_gb], 'size_gb');
        $cycle = BillingCycle::from($volume->billing_cycle);
        $profile = BillingProfile::query()->where('organization_id', $volume->organization_id)->firstOrFail();
        $price = $this->price($profile, $sizeGb, $cycle, $this->classOf($volume)) ?? throw ValidationException::withMessages(['size_gb' => 'Disks are not offered right now.']);
        if (! $cycle->isHourly()) {
            $this->ordering->check($profile, [$price], $cycle->unit());
        }

        $cloud = $this->connections->forRegion($volume->region_id, 'volumes');
        if ($plan !== null) {
            $offering = $plan->offeringIn($volume->region_id)->offering_id ?? throw ValidationException::withMessages(['volume_plan_id' => 'This plan is not offered in this region.']);

            return $this->start($volume, 'resize', fn () => $cloud->changeVolumeOffering((string) $volume->provider_volume_id, $offering), VolumeStatus::Resizing, ['plan_change' => $plan->id]);
        }
        if ($volume->volume_plan_id !== null) {
            $custom = $this->classOf($volume)->offeringIn($volume->region_id)->offering_id ?? throw ValidationException::withMessages(['size_gb' => 'Custom sizes are not offered for this storage class here.']);

            return $this->start($volume, 'resize', fn () => $cloud->changeVolumeOffering((string) $volume->provider_volume_id, $custom, $sizeGb), VolumeStatus::Resizing, ['plan_change' => 'custom']);
        }

        return $this->start($volume, 'resize', fn () => $cloud->resizeVolume((string) $volume->provider_volume_id, $sizeGb), VolumeStatus::Resizing);
    }

    /**
     * Changes a volume's billing: now (prorated; unused prepaid time credited) or at the end of its term. A boot disk
     * follows its machine (`$withMachine`: the machine's change, already checked).
     */
    public function changeBilling(Volume $volume, string $to, bool $paidMonthly, string $timing = 'now', bool $withMachine = false, bool $scheduled = false): Volume
    {
        if (! $withMachine && $volume->kind === 'boot') {
            throw new ConflictHttpException('A boot disk is billed like its machine: change the machine\'s billing.');
        }
        $cycle = BillingCycle::tryFrom($to) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose one of the billing options on offer.']);
        if (! $volume->status->isLive()) {
            throw new ConflictHttpException("This volume is {$volume->status->value}; its billing can't change now.");
        }
        $billing = app(ResourceBilling::class);
        if ($timing === 'term_end') {
            $billing->schedule($volume, "volume:{$volume->id}", $cycle, $paidMonthly);

            return $volume;
        }
        $profile = BillingProfile::query()->where('organization_id', $volume->organization_id)->firstOrFail();
        $price = $this->price($profile, $volume->size_gb, $cycle, $this->classOf($volume)) ?? throw ValidationException::withMessages(['billing_cycle' => "Volumes are not offered {$cycle->label()} right now."]);
        $billing->change($volume, 'storage.volume', "volume:{$volume->id}", $price, $cycle, $paidMonthly, $withMachine || $scheduled);

        return $volume;
    }

    public function cancelBillingSwitch(Volume $volume): Volume
    {
        app(ResourceBilling::class)->cancel($volume);

        return $volume;
    }

    /** Makes the scheduled changes that are due; one that fails stays scheduled and is tried again. */
    public function runBillingSwitches(): int
    {
        $done = 0;
        foreach (Volume::query()->whereNotNull('billing_switch_to')->where('billing_switch_at', '<=', now())->limit(200)->get() as $volume) {
            try {
                $this->changeBilling($volume, (string) $volume->billing_switch_to, $volume->billing_switch_paid_monthly, 'now', withMachine: true, scheduled: true);
                $done++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $done;
    }

    public function delete(Volume $volume): Volume
    {
        self::notBoot($volume);
        $volume = $this->refresh($volume);
        if ($volume->status !== VolumeStatus::Available) {
            throw new ConflictHttpException($volume->status === VolumeStatus::Attached ? 'Detach the volume first.' : "This volume is {$volume->status->value}; it cannot be deleted now.");
        }

        return $this->start($volume, 'delete', fn () => $this->connections->forRegion($volume->region_id, 'volumes')->deleteVolume((string) $volume->provider_volume_id), VolumeStatus::Deleting);
    }

    /** Settles a finished provider job, then finishes any CloudBill call still open. Safe to call at any time. */
    /** The cloud no longer has it (platform:cloud:reconcile): deleted, so its billing ends. */
    public function markGone(Volume $volume): Volume
    {
        $volume->forceFill(['status' => VolumeStatus::Deleted, 'pending_operation' => null, 'provider_job_id' => null, 'removed_at' => now(), 'machine_id' => null, 'device_id' => null,
            'missing_since' => null, 'failure_message' => 'It no longer exists in the cloud.'])->save();

        return $this->refresh($volume);
    }

    public function refresh(Volume $volume): Volume
    {
        // Never made in the cloud (its process stopped first): it fails rather than wait for ever.
        if ($volume->pending_operation === 'create' && $volume->provider_job_id === null && $volume->provider_volume_id === null
            && $volume->created_at->lt(now()->subMinutes(Networks::PROVISION_MINUTES))) {
            $volume->forceFill(['status' => VolumeStatus::Failed, 'pending_operation' => null, 'failure_message' => 'It could not be made in the cloud. Try again.'])->save();
        }
        if ($volume->provider_job_id !== null && $volume->pending_operation !== null) {
            $job = $this->connections->forRegion($volume->region_id, 'volumes')->job($volume->provider_job_id);
            if ($job->isFinished()) {
                $volume = DB::transaction(function () use ($volume, $job): Volume {
                    $locked = Volume::query()->whereKey($volume->id)->lockForUpdate()->firstOrFail();
                    if ($locked->provider_job_id === $job->id && $locked->pending_operation !== null) {
                        $this->apply($locked, $job);
                    }

                    return $locked;
                });
            }
        }
        $this->syncBilling($volume);

        return $volume;
    }

    /**
     * Tells the person who created the volume how an operation ended: ready (or not) after creating, and any operation
     * that failed. Boot disks are told about with their machine. Volumes don't record who started later operations.
     */
    private function tellCreator(Volume $volume, string $operation, bool $ok): void
    {
        $user = $volume->kind === 'boot' || $volume->created_by === null ? null : User::query()->find($volume->created_by);
        $verb = ['create' => 'create', 'attach' => 'attach', 'detach' => 'detach', 'delete' => 'delete', 'resize' => 'grow'][$operation] ?? null;
        if ($user === null || $verb === null || ($ok && $operation !== 'create')) {
            return;
        }
        [$title, $body, $level] = $ok ? ["{$volume->name} is ready", "Your {$volume->size_gb} GB volume is ready".($volume->attach_to_machine_id !== null ? ' and being attached.' : ': attach it to a machine to use it.'), 'success']
            : ["Couldn't {$verb} {$volume->name}", $volume->failure_message ?? 'The cloud reported an error.', 'danger'];
        app(Notifier::class)->toUser($user, new PortalMessage(Category::Resources, $title, $body, '/volumes', $level, $volume->organization_id, template: 'volume.notice'));
    }

    private static function notBoot(Volume $volume): void
    {
        if ($volume->kind === 'boot') {
            throw new ConflictHttpException('This is a machine\'s boot disk: it stays attached and is removed with the machine.');
        }
    }

    /** A machine that can take a volume: the same project and region, running or stopped. */
    private function attachable(string $organizationId, string $machineId, string $regionId, string $projectId): Machine
    {
        $machine = Machine::query()->where('organization_id', $organizationId)->find($machineId);
        if ($machine === null || $machine->region_id !== $regionId || $machine->project_id !== $projectId || ! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true)) {
            throw ValidationException::withMessages(['virtual_machine_id' => 'Choose a running or stopped machine in the volume\'s project and region.']);
        }

        return $machine;
    }

    /**
     * @param  callable(): AsyncJob  $call
     * @param  array<string, mixed>  $extra
     */
    private function start(Volume $volume, string $operation, callable $call, VolumeStatus $during, array $extra = []): Volume
    {
        try {
            $job = $call();
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $volume->forceFill(['status' => $during, 'pending_operation' => $operation, 'provider_job_id' => $job->id, 'failure_message' => null, ...$extra])->save();

        return $volume;
    }

    private function apply(Volume $volume, AsyncJob $job): void
    {
        $operation = (string) $volume->pending_operation;
        $ok = $job->status === 'succeeded';
        $disk = $volume->provider_volume_id === null ? null : $this->connections->forRegion($volume->region_id, 'volumes')->volume($volume->provider_volume_id);
        $changes = ['pending_operation' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500)];
        $changes += match ($operation) {
            'create' => $ok ? ['status' => VolumeStatus::Available, 'ready_at' => now()] : ['status' => VolumeStatus::Failed, 'attach_to_machine_id' => null],
            'attach' => $ok ? ['status' => VolumeStatus::Attached, 'machine_id' => $volume->attach_to_machine_id, 'attach_to_machine_id' => null, 'device_id' => $disk?->deviceId]
                : ['status' => VolumeStatus::Available, 'attach_to_machine_id' => null],
            'detach' => $ok ? ['status' => VolumeStatus::Available, 'machine_id' => null, 'device_id' => null] : ['status' => VolumeStatus::Attached],
            'delete' => $ok ? ['status' => VolumeStatus::Deleted, 'removed_at' => now()] : ['status' => VolumeStatus::Available],
            'resize' => ['status' => $volume->machine_id === null ? VolumeStatus::Available : VolumeStatus::Attached, 'plan_change' => null,
                ...($ok && $volume->plan_change !== null ? ['volume_plan_id' => $volume->plan_change === 'custom' ? null : $volume->plan_change] : []),
                ...($ok && $disk !== null ? ['size_gb' => $disk->sizeGb, 'price_reference' => $this->grownPrice($volume, $disk->sizeGb)] : [])],
            default => [],
        };
        $volume->forceFill($changes)->save();
        $this->tellCreator($volume, $operation, $ok);
        // A grown boot disk is the machine's disk size too.
        if ($operation === 'resize' && $ok && $volume->kind === 'boot' && $volume->machine_id !== null) {
            Machine::query()->whereKey($volume->machine_id)->update(['boot_disk_gb' => $volume->size_gb]);
        }

        // Ordered "create and attach": attach as soon as the disk exists, if the machine still can take it.
        if ($operation === 'create' && $ok && $volume->attach_to_machine_id !== null) {
            try {
                $this->attach($volume, $volume->attach_to_machine_id);
            } catch (Throwable $exception) {
                $volume->forceFill(['attach_to_machine_id' => null, 'failure_message' => 'Created, but not attached: '.mb_substr($exception->getMessage(), 0, 400)])->save();
            }
        }
    }

    /**
     * The price for the grown size on the volume's cycle (the old reference, with the new quantity, when CloudBill
     * can't be asked now).
     *
     * @return array<string, mixed>
     */
    private function grownPrice(Volume $volume, int $sizeGb): array
    {
        try {
            $profile = BillingProfile::query()->where('organization_id', $volume->organization_id)->firstOrFail();
            $price = $this->price($profile, $sizeGb, BillingCycle::from($volume->billing_cycle), $this->classOf($volume));
            if ($price !== null) {
                return $price->toArray();
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return [...$volume->price_reference, 'quantity' => (string) $sizeGb];
    }

    /** Registers a volume that exists, tells CloudBill when it grew, and terminates a deleted one; retried by the sync until it works. */
    private function syncBilling(Volume $volume): void
    {
        $readyAt = $volume->ready_at;
        $needsRegistration = $volume->billed_at === null;
        $needsTermination = $volume->status === VolumeStatus::Deleted && $volume->billed_at !== null && $volume->billing_ended_at === null;
        $grew = $volume->billed_at !== null && $volume->status->isLive() && $volume->billed_size_gb !== null && $volume->billed_size_gb !== $volume->size_gb;
        if (($readyAt === null || ! $needsRegistration) && ! $needsTermination && ! $grew) {
            return;
        }
        try {
            if ($needsRegistration && $readyAt !== null) {
                $profile = BillingProfile::query()->where('organization_id', $volume->organization_id)->firstOrFail();
                $reference = $volume->price_reference;
                $this->billing->register($profile, 'storage.volume', $volume->id, $reference['offering'], "{$volume->name} ({$volume->size_gb} GB)", $readyAt,
                    ['project_id' => $volume->project_id, 'project' => (string) $volume->project->name], $reference['billing_cycle'], $reference['quantity'] ?? (string) $volume->size_gb,
                    $this->commitments->forReference($volume->paid_monthly, $reference));
                $volume->forceFill(['billed_at' => now(), 'billed_size_gb' => $volume->size_gb])->save();
            }
            if ($grew) {
                $this->billing->change('storage.volume', $volume->id, "resized:storage.volume:{$volume->id}:{$volume->size_gb}", now(), null, null, (string) $volume->size_gb);
                $volume->forceFill(['billed_size_gb' => $volume->size_gb])->save();
            }
            if ($volume->status === VolumeStatus::Deleted && $volume->billed_at !== null && $volume->billing_ended_at === null) {
                $this->billing->terminate('storage.volume', $volume->id, $volume->removed_at ?? now());
                $volume->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:volumes:sync tries again
        }
    }
}
