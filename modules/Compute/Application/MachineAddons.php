<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Organization;
use Throwable;

/**
 * Add-ons on machines (docs/ADDONS.md): products the cloud doesn't provide, sold per machine at a CloudBill price.
 * Each is its own CloudBill resource (`service.addon`), registered once it is delivered and the machine is billed,
 * terminated when it is removed or the machine is destroyed. It follows the machine's billing (hourly, or the monthly
 * term; a year paid monthly takes the monthly term) and its quantity (per vCPU, per GB of boot disk).
 * CloudBill calls are retried by platform:machines:sync; their event ids make retries safe.
 */
final readonly class MachineAddons
{
    public const string TYPE = 'service.addon';

    public function __construct(private BillableResources $billing, private Ordering $ordering, private Notifier $notifier) {}

    /** @return Collection<int, Extra> */
    public static function offered(): Collection
    {
        return Extra::query()->where('kind', Extra::ADDON)->where('is_enabled', true)->orderBy('sort')->orderBy('name')->get();
    }

    /**
     * The prices of the add-ons chosen for a machine of this size, image family and billing.
     *
     * @param  list<string>  $codes
     * @return list<array{0: Extra, 1: PriceReference}>
     */
    public function price(BillingProfile $profile, array $codes, string $osFamily, int $vcpus, int $diskGb, BillingCycle $cycle, bool $paidMonthly, string $field = 'addons'): array
    {
        $priced = [];
        foreach (array_values(array_unique($codes)) as $code) {
            $extra = Extra::query()->where('kind', Extra::ADDON)->where('is_enabled', true)->where('code', $code)->first()
                ?? throw ValidationException::withMessages([$field => 'One of the add-ons chosen is not offered.']);
            if ($extra->os_family !== null && $extra->os_family !== $osFamily) {
                throw ValidationException::withMessages([$field => "{$extra->name} is only for ".ucfirst($extra->os_family).' machines.']);
            }
            $units = match ($extra->quantity_basis) {
                'vcpu' => $vcpus,
                'gb' => $diskGb,
                default => 1,
            };
            $reference = $this->ordering->first($profile, $extra->candidates($paidMonthly ? BillingCycle::monthly() : $cycle, $units))
                ?? throw ValidationException::withMessages([$field => "{$extra->name} can't be billed for your account right now."]);
            $priced[] = [$extra, $reference];
        }

        return $priced;
    }

    /**
     * Records the add-ons ordered with a new machine (inside its order's transaction).
     *
     * @param  list<array{0: Extra, 1: PriceReference}>  $priced
     */
    public function attach(Machine $machine, array $priced, ?User $user): void
    {
        foreach ($priced as [$extra, $reference]) {
            $this->record($machine, $extra, $reference, $user);
        }
    }

    /** Adds an add-on to an existing machine; it is billed from when it works (staff may set it up first). */
    public function add(Machine $machine, string $code, User $user): MachineAddon
    {
        if (in_array($machine->status, [MachineStatus::Destroyed, MachineStatus::Failed], true) || $machine->pending_operation === 'destroy') {
            throw ValidationException::withMessages(['code' => 'This machine is being deleted.']);
        }
        $machine->loadMissing(['size', 'image']);
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        [[$extra, $reference]] = $this->price($profile, [$code], $machine->image->os_family, $machine->cpu, $machine->boot_disk_gb ?? $machine->size->disk_gb,
            BillingCycle::from($machine->billing_cycle), $machine->paid_monthly, 'code');
        $this->ordering->check($profile, [$reference], $reference->chargeType === 'recurring' ? $reference->unit : null);
        $addon = DB::transaction(function () use ($machine, $extra, $reference, $user): MachineAddon {
            Machine::query()->whereKey($machine->id)->lockForUpdate()->first();
            if (MachineAddon::query()->where('machine_id', $machine->id)->where('extra_id', $extra->id)->whereIn('status', ['pending', 'active'])->exists()) {
                throw ValidationException::withMessages(['code' => "{$machine->name} already has {$extra->name}."]);
            }

            return $this->record($machine, $extra, $reference, $user);
        });
        $this->sync($addon);
        MachineEvent::record($machine->id, 'addon_add', $addon->status === 'pending' ? 'requested' : 'succeeded', $extra->name, $user->id);

        return $addon;
    }

    /** Ends an add-on: its billing stops now (one not delivered yet is cancelled, never billed). */
    public function remove(MachineAddon $addon): MachineAddon
    {
        if (! in_array($addon->status, ['pending', 'active'], true)) {
            return $addon;
        }
        $addon->forceFill($addon->status === 'pending' ? ['status' => 'cancelled', 'removed_at' => now()] : ['status' => 'removed', 'removed_at' => now()])->save();
        $this->sync($addon);
        MachineEvent::record($addon->machine_id, 'addon_remove', 'succeeded', $addon->loadMissing('extra')->extra->name ?? null);

        return $addon;
    }

    /** Staff set it up: it is billed from now, and the customer hears about it. */
    public function deliver(MachineAddon $addon, string $staffName, ?string $note): MachineAddon
    {
        if ($addon->status !== 'pending') {
            throw ValidationException::withMessages(['note' => 'This add-on is not waiting to be set up.']);
        }
        $addon->forceFill(['status' => 'active', 'delivered_at' => now(), 'delivered_by' => $staffName, 'note' => $note])->save();
        $this->sync($addon);
        $this->tell($addon, "{$addon->name} is set up on {$addon->machine->name}", $note ?? "{$addon->name} on {$addon->machine->name} is ready.", 'success');

        return $addon;
    }

    /** @param  'success'|'warning'  $level */
    private function tell(MachineAddon $addon, string $title, string $body, string $level): void
    {
        $machine = $addon->loadMissing('machine')->machine;
        $message = new PortalMessage(Category::Resources, $title, $body, "/virtual-machines/{$machine->id}", $level, $machine->organization_id, template: 'machine.addon');
        $requester = $addon->requested_by === null ? null : User::query()->whereKey($addon->requested_by)->first();
        $requester !== null ? $this->notifier->toUser($requester, $message) : $this->notifier->toMembers(Organization::query()->findOrFail($machine->organization_id), $message);
    }

    /** Staff can't set it up: cancelled (never billed), and the customer hears why. */
    public function decline(MachineAddon $addon, string $staffName, string $reason): MachineAddon
    {
        if ($addon->status !== 'pending') {
            throw ValidationException::withMessages(['note' => 'This add-on is not waiting to be set up.']);
        }
        $addon->loadMissing('machine')->forceFill(['status' => 'cancelled', 'removed_at' => now(), 'delivered_by' => $staffName, 'note' => $reason])->save();
        $this->tell($addon, "{$addon->name} couldn't be set up on {$addon->machine->name}", $reason, 'warning');

        return $addon;
    }

    /** After a machine's billing changed (another cycle, a resize): its add-ons follow (CloudBill told by sync()). */
    public function follow(Machine $machine): void
    {
        $machine->loadMissing(['size', 'image']);
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        foreach (MachineAddon::query()->with('extra')->where('machine_id', $machine->id)->whereIn('status', ['pending', 'active'])->get() as $addon) {
            try {
                [[, $reference]] = $this->price($profile, [$addon->extra->code], $machine->image->os_family, $machine->cpu, $machine->boot_disk_gb ?? $machine->size->disk_gb,
                    BillingCycle::from($machine->billing_cycle), $machine->paid_monthly);
            } catch (ValidationException $exception) {
                report($exception);   // no longer offered or priced: it keeps its billing

                continue;
            }
            if ($reference->toArray() == $addon->price_reference) {
                continue;
            }
            $addon->billed_at === null
                ? $addon->forceFill(['price_reference' => $reference->toArray()])->save()
                : $addon->forceFill(['pending_change' => ['event_id' => "billing:addon:{$addon->id}:{$machine->billing_version}", 'at' => now()->toIso8601ZuluString(),
                    'price_reference' => $reference->toArray()]])->save();
            $this->sync($addon);
        }
    }

    /** Every add-on of a machine that still has something to tell CloudBill. */
    public function syncMachine(Machine $machine): void
    {
        foreach (MachineAddon::query()->where('machine_id', $machine->id)->where(static fn (Builder $q): Builder => self::open($q))->get() as $addon) {
            $this->sync($addon);
        }
    }

    /**
     * The add-ons with something left to do: register, terminate, change, or close because the machine is gone.
     *
     * @param  Builder<MachineAddon>  $query
     * @return Builder<MachineAddon>
     */
    public static function open(Builder $query): Builder
    {
        $gone = static fn (Builder $m): Builder => $m->whereIn('status', [MachineStatus::Destroyed, MachineStatus::Failed]);

        return $query->where(static fn (Builder $q): Builder => $q->where('status', 'active')->whereNull('billed_at'))
            ->orWhere(static fn (Builder $q): Builder => $q->whereNotNull('billed_at')->whereNull('billing_ended_at')
                ->where(static fn (Builder $q): Builder => $q->where('status', 'removed')->orWhereHas('machine', $gone)))
            ->orWhereNotNull('pending_change')
            ->orWhere(static fn (Builder $q): Builder => $q->whereIn('status', ['pending', 'active'])->whereHas('machine', $gone));
    }

    /** Tells CloudBill what changed; safe to call at any time (failures are retried by the sync). */
    public function sync(MachineAddon $addon): void
    {
        $machine = $addon->loadMissing(['machine', 'extra'])->machine;
        try {
            if ($addon->billed_at === null && $addon->status === 'active' && $machine->billed_at !== null && $machine->running_since !== null) {
                $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
                $reference = PriceReference::fromArray($addon->price_reference) ?? throw new \LogicException('An add-on without a price.');
                $start = $addon->delivered_at !== null && $addon->delivered_at->greaterThan($machine->running_since) ? $addon->delivered_at : $machine->running_since;
                $this->billing->register($profile, self::TYPE, $addon->id, $reference->offering, "{$machine->name} {$addon->name}", $start,
                    ['machine_id' => $machine->id, 'machine' => $machine->name, 'project_id' => $machine->project_id, 'addon' => $addon->extra->code], $reference->billingCycle, $reference->quantity);
                $addon->forceFill(['billed_at' => now()])->save();
            }
            // The machine is gone: so is the add-on (registered above first if it ran, so its time is billed; never billed if it didn't).
            if (in_array($machine->status, [MachineStatus::Destroyed, MachineStatus::Failed], true) && in_array($addon->status, ['pending', 'active'], true)) {
                $addon->forceFill(['status' => $addon->status === 'active' && $addon->billed_at !== null ? 'removed' : 'cancelled',
                    'removed_at' => $machine->destroyed_at ?? now()])->save();
            }
            if ($addon->pending_change !== null && $addon->billed_at !== null && $addon->billing_ended_at === null) {
                $change = $addon->pending_change;
                $old = $addon->price_reference;
                $new = $change['price_reference'];
                $this->billing->change(self::TYPE, $addon->id, $change['event_id'], new \DateTimeImmutable($change['at']),
                    $new['offering'] !== $old['offering'] ? $new['offering'] : null, PriceReference::cycleOf($new), ($new['quantity'] ?? '1') !== ($old['quantity'] ?? '1') ? ($new['quantity'] ?? '1') : null);
                $addon->forceFill(['price_reference' => $new, 'pending_change' => null])->save();
            } elseif ($addon->pending_change !== null) {
                $addon->forceFill(['pending_change' => null])->save();
            }
            if ($addon->billed_at !== null && $addon->billing_ended_at === null && in_array($addon->status, ['removed', 'cancelled'], true)) {
                $this->billing->terminate(self::TYPE, $addon->id, $addon->removed_at ?? now());
                $addon->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:machines:sync tries again
        }
    }

    /** @return array<string, mixed> */
    public static function json(MachineAddon $addon): array
    {
        return ['id' => $addon->id, 'code' => $addon->extra->code, 'name' => $addon->name, 'status' => $addon->status, 'per' => $addon->extra->quantity_basis,
            'price' => $addon->price_reference, 'note' => $addon->note, 'delivered_at' => $addon->delivered_at?->toIso8601ZuluString(),
            'created_at' => $addon->created_at->toIso8601ZuluString()];
    }

    private function record(Machine $machine, Extra $extra, PriceReference $reference, ?User $user): MachineAddon
    {
        $automatic = $extra->delivery === 'automatic';

        return MachineAddon::query()->create(['organization_id' => $machine->organization_id, 'machine_id' => $machine->id, 'extra_id' => $extra->id, 'name' => $extra->name,
            'status' => $automatic ? 'active' : 'pending', 'price_reference' => $reference->toArray(), 'requested_by' => $user?->id, 'delivered_at' => $automatic ? now() : null]);
    }
}
