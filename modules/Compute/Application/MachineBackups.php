<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Compute\Domain\Backup;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Storage\Application\Volumes;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Machine backups (docs/ADMIN_PLAN.md S3d/S4.5). A machine follows a backup plan: its backup offering in the region
 * (a job), then the plan's schedule. Backups (scheduled, or "Back up now") are found by listing the machine's backups
 * and billed per GB at the plan's price (CloudBill storage.backup) until deleted. Turning backups off deletes them.
 */
final class MachineBackups
{
    /** Scheduled backups are looked for this often per machine (one cloud call each). */
    public const int SYNC_MINUTES = 10;

    public function __construct(private Connections $connections, private Ordering $ordering, private BillableResources $billing, private Prices $prices) {}

    /** @return list<array{id: string, name: string, description: string|null, price: array<string, string>|null}> the backup plans offered in the region */
    public function plans(string $regionId, ?BillingProfile $profile = null): array
    {
        $mapped = ProductOffering::query()->where('product_type', ProductOffering::BACKUP_PLAN)->where('region_id', $regionId)->pluck('product_id')->all();

        return array_values(Extra::query()->where('kind', Extra::BACKUP_PLAN)->where('is_enabled', true)->whereIn('id', $mapped)->orderBy('sort')->get()
            ->map(fn (Extra $e): array => ['id' => $e->id, 'name' => $e->name, 'description' => $e->description,
                'price' => ($ref = $e->priceReference()) === null ? null : ['offering' => $ref->offering, 'unit' => (string) $ref->unit],
                // What one GB of backup costs this customer (per hour, and about a month), for the turn-on summary.
                'per_gb' => $this->perGb($e, $profile)])->all());
    }

    /** @return array{unit: string, amount: array{amount: string, currency: string}, monthly: array{amount: string, currency: string}|null}|null */
    private function perGb(Extra $plan, ?BillingProfile $profile): ?array
    {
        $reference = $profile === null ? null : $this->ordering->first($profile, $plan->candidates(BillingCycle::hourly(), 1));
        if ($reference === null) {
            return null;
        }
        try {
            return $this->prices->quote($profile, ['p' => $reference])['p'] ?? null;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    public function enable(Machine $machine, string $planId): Machine
    {
        $machine = $this->settle($machine);
        $this->ready($machine);
        if ($machine->backup_status !== null) {
            throw ValidationException::withMessages(['backup_plan_id' => 'Backups are already on. Turn them off to change the plan.']);
        }
        $plan = Extra::query()->where('kind', Extra::BACKUP_PLAN)->where('is_enabled', true)->find($planId);
        $mapped = $plan === null ? null : ProductOffering::for(ProductOffering::BACKUP_PLAN, $plan->id, $machine->region_id);
        if ($plan === null || $mapped === null) {
            throw ValidationException::withMessages(['backup_plan_id' => 'Choose one of the backup plans offered in this region.']);
        }
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        $price = $this->ordering->first($profile, $plan->candidates(BillingCycle::hourly(), 1))
            ?? throw ValidationException::withMessages(['backup_plan_id' => "{$plan->name} has no price right now."]);
        $this->ordering->check($profile, [$price], null);
        try {
            $job = $this->cloud($machine)->assignBackupOffering((string) $machine->provider_vm_id, $mapped->offering_id);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['backup_plan_id' => $error->getMessage()]);
        }
        $machine->forceFill(['backup_plan_id' => $plan->id, 'backup_status' => 'enabling', 'backup_job_id' => $job->id, 'backup_price_reference' => $price->toArray(), 'backup_failure' => null])->save();
        MachineEvent::record($machine->id, 'backups_on', 'requested', $plan->name);

        return $machine;
    }

    public function disable(Machine $machine): Machine
    {
        $machine = $this->settle($machine);
        $this->ready($machine);
        if ($machine->backup_status !== 'on') {
            throw new ConflictHttpException('Backups are not on.');
        }
        try {
            $job = $this->cloud($machine)->removeBackupOffering((string) $machine->provider_vm_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['backup_status' => 'disabling', 'backup_job_id' => $job->id, 'backup_failure' => null])->save();
        MachineEvent::record($machine->id, 'backups_off', 'requested');

        return $machine;
    }

    public function backUpNow(Machine $machine): Machine
    {
        $machine = $this->settle($machine);
        $this->ready($machine);
        if ($machine->backup_status !== 'on') {
            throw new ConflictHttpException('Turn backups on first.');
        }
        try {
            $job = $this->cloud($machine)->createBackup((string) $machine->provider_vm_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['backup_status' => 'backing_up', 'backup_job_id' => $job->id, 'backup_failure' => null])->save();
        MachineEvent::record($machine->id, 'backup', 'requested');

        return $machine;
    }

    public function restore(Backup $backup): Backup
    {
        $machine = $this->settle($backup->machine);
        if ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null) {
            throw new ConflictHttpException('Stop the machine before restoring a backup.');
        }
        $backup->refresh();
        if ($backup->status !== 'ready') {
            throw new ConflictHttpException("This backup is {$backup->status}.");
        }
        try {
            $job = $this->cloud($machine)->restoreBackup($backup->provider_backup_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $backup->forceFill(['status' => 'restoring', 'provider_job_id' => $job->id, 'failure_message' => null])->save();
        MachineEvent::record($machine->id, 'backup_restore', 'requested', $backup->created_at->toDayDateTimeString());

        return $backup;
    }

    /**
     * The disks a backup holds (from the cloud): each can come back as a new volume.
     *
     * @return list<array{id: string, type: string, size_gb: int}>
     */
    public function disks(Backup $backup): array
    {
        $found = collect($this->cloud($backup->machine)->backups((string) $backup->machine->provider_vm_id))->firstWhere('id', $backup->provider_backup_id);

        return $found === null ? [] : $found->volumes;
    }

    /**
     * Restores one disk of the backup as a new volume attached to a machine (running or stopped) of the same region and
     * cloud account: CloudStack's "Restore volume and attach". The new volume is recorded and billed like any volume.
     */
    public function restoreVolume(Backup $backup, string $diskId, Machine $target): Backup
    {
        $machine = $this->settle($backup->machine);
        $backup->refresh();
        if ($backup->status !== 'ready') {
            throw new ConflictHttpException("This backup is {$backup->status}.");
        }
        if (! in_array($target->status, [MachineStatus::Running, MachineStatus::Stopped], true) || $target->pending_operation !== null || $target->provider_vm_id === null) {
            throw ValidationException::withMessages(['virtual_machine_id' => "{$target->name} is busy or not running or stopped."]);
        }
        if ($target->region_id !== $machine->region_id || $target->provider_account !== $machine->provider_account || $target->provider_project !== $machine->provider_project) {
            throw ValidationException::withMessages(['virtual_machine_id' => 'Choose a machine in the same region and cloud project as the backed-up machine.']);
        }
        if (! collect($this->disks($backup))->contains('id', $diskId)) {
            throw ValidationException::withMessages(['volume_id' => 'The backup has no such disk.']);
        }
        try {
            $job = $this->cloud($machine)->restoreBackupVolume($backup->provider_backup_id, $diskId, (string) $target->provider_vm_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $backup->forceFill(['status' => 'restoring', 'provider_job_id' => $job->id, 'restore_to_machine_id' => $target->id, 'failure_message' => null])->save();
        MachineEvent::record($target->id, 'backup_volume', 'requested', "From {$machine->name}'s backup of ".$backup->taken_at->toDayDateTimeString());

        return $backup;
    }

    public function delete(Backup $backup): Backup
    {
        $this->settle($backup->machine);
        $backup->refresh();
        if ($backup->status !== 'ready') {
            throw new ConflictHttpException("This backup is {$backup->status}.");
        }
        try {
            $job = $this->cloud($backup->machine)->deleteBackup($backup->provider_backup_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $backup->forceFill(['status' => 'deleting', 'provider_job_id' => $job->id, 'failure_message' => null])->save();
        MachineEvent::record($backup->machine_id, 'backup_delete', 'requested', $backup->created_at->toDayDateTimeString());

        return $backup;
    }

    /** Moves the machine's backup job along; finds new backups (now, or every SYNC_MINUTES); bills them. */
    public function settle(Machine $machine, bool $look = false): Machine
    {
        if ($machine->backup_job_id !== null && ($job = $this->cloud($machine)->job($machine->backup_job_id))->isFinished()) {
            $ok = $job->status === 'succeeded';
            $failure = $ok ? null : mb_substr((string) $job->error, 0, 500);
            $was = $machine->backup_status;
            $changes = match ($was) {
                'enabling' => $ok ? ['backup_status' => 'on'] : ['backup_status' => null, 'backup_plan_id' => null, 'backup_price_reference' => null],
                'disabling' => $ok ? ['backup_status' => null, 'backup_plan_id' => null, 'backup_price_reference' => null] : ['backup_status' => 'on'],
                default => ['backup_status' => 'on'],
            };
            $machine->forceFill([...$changes, 'backup_job_id' => null, 'backup_failure' => $failure])->save();
            MachineEvent::record($machine->id, match ($was) {
                'enabling' => 'backups_on', 'disabling' => 'backups_off', default => 'backup'
            }, $ok ? 'succeeded' : 'failed', $failure, '');
            if (! $ok && ! in_array($was, ['enabling', 'disabling'], true)) {   // "Back up now" failed
                $this->tell($machine, 'backup.failed', "Backup of {$machine->name} failed", (string) $failure, 'danger', ['error' => (string) $failure]);
            }
            if ($ok && $was === 'enabling') {
                $this->schedule($machine);
            }
            $look = true;
        }
        foreach (Backup::query()->where('machine_id', $machine->id)->whereIn('status', ['restoring', 'deleting'])->whereNotNull('provider_job_id')->get() as $backup) {
            $job = $this->cloud($machine)->job((string) $backup->provider_job_id);
            if ($job->isFinished()) {
                $ok = $job->status === 'succeeded';
                $target = $backup->restore_to_machine_id === null ? null : Machine::query()->find($backup->restore_to_machine_id);
                MachineEvent::record($target->id ?? $machine->id, $backup->status === 'deleting' ? 'backup_delete' : ($target !== null ? 'backup_volume' : 'backup_restore'), $ok ? 'succeeded' : 'failed', $ok ? null : $job->error, '');
                if ($ok && $target !== null) {
                    app(Volumes::class)->adopt($target);   // the restored disk: a volume of its own, billed from now
                }
                $backup->forceFill(['provider_job_id' => null, 'restore_to_machine_id' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500),
                    ...($backup->status === 'deleting' && $ok ? ['status' => 'deleted', 'removed_at' => now()] : ['status' => 'ready'])])->save();
            }
        }
        $due = $machine->backups_synced_at === null || $machine->backups_synced_at->lt(now()->subMinutes(self::SYNC_MINUTES));
        if (($look || ($machine->backup_status !== null && $due)) && $machine->provider_vm_id !== null) {
            $this->look($machine);
        }
        $this->syncBilling($machine);

        return $machine;
    }

    /** @return int machines looked at */
    public function settleAll(): int
    {
        $machines = Machine::query()->where(fn ($q) => $q->whereNotNull('backup_status')
            ->orWhereIn('id', Backup::query()->select('machine_id')->where(fn ($b) => $b->whereIn('status', ['restoring', 'deleting'])
                ->orWhere(fn ($x) => $x->whereNull('billed_at'))->orWhere(fn ($x) => $x->where('status', 'deleted')->whereNull('billing_ended_at')))))->limit(500)->get();
        foreach ($machines as $machine) {
            try {
                $this->settle($machine);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $machines->count();
    }

    /** The plan's schedule (its name: hourly, weekly, monthly, else daily). */
    private function schedule(Machine $machine): void
    {
        // shortcut: the interval comes from the plan's name; a schedule field on backup plans when tenants need others.
        $name = Str::lower((string) Extra::query()->whereKey($machine->backup_plan_id)->value('name').' '.Extra::query()->whereKey($machine->backup_plan_id)->value('code'));
        $interval = match (true) {
            str_contains($name, 'hour') => 'HOURLY', str_contains($name, 'week') => 'WEEKLY', str_contains($name, 'month') => 'MONTHLY', default => 'DAILY'
        };
        try {
            $this->cloud($machine)->createBackupSchedule((string) $machine->provider_vm_id, $interval);
        } catch (ProviderError $error) {
            $machine->forceFill(['backup_failure' => mb_substr('Schedule: '.$error->getMessage(), 0, 500)])->save();
        }
    }

    /** Records the cloud's backups of the machine: new ones (taken on schedule or now), and ones gone. */
    private function look(Machine $machine): void
    {
        $remote = collect($this->cloud($machine)->backups((string) $machine->provider_vm_id))->keyBy('id');
        $taken = [];
        DB::transaction(function () use ($machine, $remote, &$taken): void {
            $known = Backup::query()->where('machine_id', $machine->id)->lockForUpdate()->get()->keyBy('provider_backup_id');
            foreach ($remote as $id => $b) {
                if (! $known->has($id) && $b->status === 'BackedUp' && $machine->backup_price_reference !== null) {
                    $taken[] = Backup::query()->create(['organization_id' => $machine->organization_id, 'machine_id' => $machine->id, 'provider_backup_id' => $id, 'size_gb' => max(1, $b->sizeGb),
                        'status' => 'ready', 'price_reference' => $machine->backup_price_reference, 'taken_at' => $b->takenAt]);
                }
            }
            foreach ($known as $id => $backup) {
                if (! $remote->has($id) && in_array($backup->status, ['ready', 'deleting'], true)) {
                    $backup->forceFill(['status' => 'deleted', 'removed_at' => $backup->removed_at ?? now(), 'provider_job_id' => null])->save();
                }
            }
            $machine->forceFill(['backups_synced_at' => now()])->save();
        });
        // A backup finished: tell whoever made the machine (not for hourly plans: an email an hour helps nobody).
        if ($taken !== [] && ! str_contains($this->planName($machine), 'hour')) {
            $last = end($taken);
            $this->tell($machine, 'backup.completed', "Backup of {$machine->name} completed", 'A new backup was taken.', 'success', ['time' => $last->taken_at->format('j M Y, H:i').' UTC']);
        }
    }

    private function planName(Machine $machine): string
    {
        return Str::lower((string) Extra::query()->whereKey($machine->backup_plan_id)->value('name'));
    }

    /**
     * @param  'info'|'success'|'warning'|'danger'  $level
     * @param  array<string, string>  $vars
     */
    private function tell(Machine $machine, string $template, string $title, string $body, string $level, array $vars): void
    {
        $user = $machine->created_by === null ? null : User::query()->find($machine->created_by);
        if ($user !== null) {
            app(Notifier::class)->toUser($user, new PortalMessage(Category::Resources, $title, $body, "/virtual-machines/{$machine->id}", $level, $machine->organization_id,
                template: $template, vars: ['machine' => $machine->name, 'plan' => ucfirst($this->planName($machine)) ?: 'Scheduled', ...$vars]));
        }
    }

    /** Each backup is billed per GB from when it was taken until it is deleted. */
    private function syncBilling(Machine $machine): void
    {
        foreach (Backup::query()->where('machine_id', $machine->id)->where(fn ($q) => $q->whereNull('billed_at')->orWhere(fn ($x) => $x->where('status', 'deleted')->whereNull('billing_ended_at')))->get() as $backup) {
            try {
                if ($backup->billed_at === null) {
                    $profile = BillingProfile::query()->where('organization_id', $backup->organization_id)->firstOrFail();
                    $ref = $backup->price_reference;
                    $this->billing->register($profile, 'storage.backup', $backup->id, $ref['offering'], "{$machine->name} backup ".$backup->taken_at->format('Y-m-d H:i'), $backup->taken_at,
                        ['machine_id' => $machine->id, 'machine' => $machine->name, 'size_gb' => (string) $backup->size_gb], $ref['billing_cycle'], (string) $backup->size_gb);
                    $backup->forceFill(['billed_at' => now()])->save();
                }
                if ($backup->status === 'deleted' && $backup->billing_ended_at === null) {
                    $this->billing->terminate('storage.backup', $backup->id, $backup->removed_at ?? now());
                    $backup->forceFill(['billing_ended_at' => now()])->save();
                }
            } catch (Throwable $exception) {
                report($exception);   // platform:machines:sync tries again
            }
        }
    }

    private function ready(Machine $machine): void
    {
        if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true) || $machine->pending_operation !== null || $machine->backup_job_id !== null) {
            throw new ConflictHttpException('The machine is busy. Try again in a moment.');
        }
    }

    private function cloud(Machine $machine): CloudProvider
    {
        return $this->connections->forRegion($machine->region_id, 'backups');
    }
}
