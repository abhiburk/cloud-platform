<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Balance;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Domain\ComputeLimit;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Compute\Domain\SshKey;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\DeployVirtualMachine;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Machines from order to destruction. The provider does the work as asynchronous jobs; refresh() settles a finished
 * job (called when a machine is read, and every minute by platform:machines:sync, so no worker is required).
 *
 * Billing (docs/MACHINES.md): a machine is registered with CloudBill once it first runs, so a failed deploy costs
 * nothing; it stays billed while stopped and is terminated in CloudBill when it is destroyed. It is billed hourly or
 * for a fixed term (monthly / yearly, charged in advance); its public IPv4 and its image's licence are resources of
 * their own that follow the term. CloudBill calls are retried by the sync until they succeed; their event ids make
 * retries safe.
 */
final readonly class Machines
{
    public function __construct(private CloudProvider $provider, private BillableResources $billing, private Prices $prices, private Balance $balance) {}

    /**
     * @param  array{name: string, region_id: string, image_id: string, size_id: string, ssh_key_id: string|null, public_ipv4: bool, billing_cycle: string}  $input
     * @return array{0: Machine, 1: string|null} the machine, and the Windows Administrator password (shown once, never stored)
     */
    public function create(Organization $organization, User $user, array $input): array
    {
        $cycle = BillingCycle::tryFrom($input['billing_cycle']) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose hourly, monthly or yearly.']);
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered regions.']);
        $image = Image::query()->offered()->with('licence')->where('region_id', $region->id)->find($input['image_id'])
            ?? throw ValidationException::withMessages(['image_id' => 'This image is not offered in the chosen region.']);
        $size = Size::query()->offered()->find($input['size_id']) ?? throw ValidationException::withMessages(['size_id' => 'Choose one of the offered sizes.']);
        if ($image->min_disk_gb > $size->disk_gb) {
            throw ValidationException::withMessages(['size_id' => "{$image->name} needs at least {$image->min_disk_gb} GB of disk; choose a larger size."]);
        }
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        [$price, $ipPrice, $licencePrice] = $this->references($size, $image, $input['public_ipv4'], $cycle, $profile);
        $key = $input['ssh_key_id'] === null ? null : (SshKey::query()->where('organization_id', $organization->id)->find($input['ssh_key_id'])
            ?? throw ValidationException::withMessages(['ssh_key_id' => 'Choose one of your SSH keys.']));
        $windows = $image->os_family === 'windows';
        if ($key === null && ! $windows) {
            throw ValidationException::withMessages(['ssh_key_id' => 'Choose an SSH key: it is how you sign in to a Linux machine.']);
        }
        $this->affordable($profile, array_values(array_filter([$price, $ipPrice, $licencePrice])), $cycle);

        $machine = DB::transaction(function () use ($organization, $user, $input, $region, $image, $size, $price, $ipPrice, $licencePrice, $key, $cycle): Machine {
            // One order at a time per organization, so two at once cannot pass the limits together.
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $live = Machine::query()->where('organization_id', $organization->id)->whereNotIn('status', ['destroyed', 'failed'])->with('size')->get();
            $limits = ComputeLimit::for($organization->id);
            if ($live->count() + 1 > $limits['max_machines']) {
                throw ValidationException::withMessages(['size_id' => "Your organization can run up to {$limits['max_machines']} machines. Destroy one, or ask us to raise the limit."]);
            }
            $vcpus = $live->sum(fn (Machine $m): int => $m->size->cpu) + $size->cpu;
            if ($vcpus > $limits['max_vcpus']) {
                throw ValidationException::withMessages(['size_id' => "This would use {$vcpus} of your {$limits['max_vcpus']} vCPUs. Choose a smaller size, or ask us to raise the limit."]);
            }
            if ($live->contains(fn (Machine $m): bool => $m->name === $input['name'])) {
                throw ValidationException::withMessages(['name' => 'You already have a machine with this name.']);
            }
            $machine = Machine::query()->create([
                'organization_id' => $organization->id, 'name' => $input['name'], 'region_id' => $region->id, 'image_id' => $image->id, 'size_id' => $size->id,
                'ssh_key_id' => $key?->id, 'ssh_key_name' => $key?->name, 'public_ipv4' => $input['public_ipv4'], 'billing_cycle' => $cycle->value,
                'price_reference' => Machine::store($price), 'ip_price_reference' => $ipPrice === null ? null : Machine::store($ipPrice),
                'licence_price_reference' => $licencePrice === null ? null : Machine::store($licencePrice), 'licence_name' => $image->licence?->name,
                'status' => MachineStatus::Provisioning, 'pending_operation' => 'deploy', 'created_by' => $user->id,
            ]);
            $this->log($machine, 'create', 'requested', null, $user);

            return $machine;
        });

        $password = $windows ? Str::password(20, symbols: false) : null;
        try {
            $job = $this->provider->deployVirtualMachine(new DeployVirtualMachine($machine->name, $region->provider_zone_id, $image->provider_template_id,
                $size->provider_offering_id, $key?->public_key, $machine->public_ipv4, $password));
            $machine->forceFill(['provider_vm_id' => $job->virtualMachineId, 'provider_job_id' => $job->id])->save();
        } catch (ProviderError $error) {
            $machine->forceFill(['status' => MachineStatus::Failed, 'pending_operation' => null, 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
            $this->log($machine, 'create', 'failed', $error->getMessage());
            $password = null;
        }

        return [$machine, $password];
    }

    /**
     * CloudBill's total for one period of a choice (hourly: about a month, 730 h; fixed term: one month or year) and,
     * for a prepaid fixed term, whether the wallet covers it.
     *
     * @return array{total: array{amount: string, currency: string}|null, wallet_covers: bool|null}
     */
    public function estimate(Organization $organization, Size $size, ?Image $image, bool $publicIpv4, BillingCycle $cycle): array
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        if ($profile === null || ! $profile->isSetUp()) {
            return ['total' => null, 'wallet_covers' => null];
        }
        $references = array_values(array_filter($this->references($size, $image, $publicIpv4, $cycle, $profile)));
        $total = $this->total($profile, $references);

        return ['total' => $total, 'wallet_covers' => $cycle === BillingCycle::Hourly || $profile->payment_model !== 'prepaid' ? null : $this->covers($profile, $total)];
    }

    /** Moves a running or stopped machine to another billing cycle, in CloudBill too (prorated; unused time credited). */
    public function changeBillingCycle(Machine $machine, string $to, User $user): Machine
    {
        $cycle = BillingCycle::tryFrom($to) ?? throw ValidationException::withMessages(['billing_cycle' => 'Choose hourly, monthly or yearly.']);
        $machine = $this->refresh($machine);
        if ($machine->pending_billing_change !== null) {
            throw new ConflictHttpException('A change of billing is still being finished. Try again in a minute.');
        }
        if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true) || $machine->billed_at === null) {
            throw new ConflictHttpException('Billing can be changed once the machine is running or stopped.');
        }
        if ($machine->billing_cycle === $cycle->value) {
            return $machine;
        }
        $machine->loadMissing(['size', 'image.licence']);
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        [$price, $ipPrice, $licencePrice] = $this->references($machine->size, $machine->image, $machine->public_ipv4, $cycle, $profile);
        $this->affordable($profile, array_values(array_filter([$price, $ipPrice, $licencePrice])), $cycle);

        $machine->forceFill(['pending_billing_change' => ['billing_cycle' => $cycle->value, 'version' => $machine->billing_version + 1, 'at' => now()->toIso8601ZuluString(),
            'price_reference' => Machine::store($price), 'ip_price_reference' => $ipPrice === null ? null : Machine::store($ipPrice),
            'licence_price_reference' => $licencePrice === null ? null : Machine::store($licencePrice)]])->save();
        $this->log($machine, 'billing', 'requested', $cycle->label(), $user);
        if (! $this->finishBillingChange($machine)) {
            throw new ConflictHttpException('CloudBill could not be reached. The change is saved and finishes automatically within a few minutes.');
        }

        return $machine;
    }

    /** start | stop | reboot | destroy, from the states that allow it. */
    public function act(Machine $machine, string $action, User $user): Machine
    {
        $machine = $this->refresh($machine);
        $allowed = match ($action) {
            'start' => [MachineStatus::Stopped],
            'stop', 'reboot' => [MachineStatus::Running],
            'destroy' => [MachineStatus::Running, MachineStatus::Stopped],
            default => [],
        };
        if (! in_array($machine->status, $allowed, true) || $machine->provider_vm_id === null) {
            throw new ConflictHttpException("This machine is {$machine->status->value}; it cannot {$action} now.");
        }
        try {
            $job = match ($action) {
                'start' => $this->provider->startVirtualMachine($machine->provider_vm_id),
                'stop' => $this->provider->stopVirtualMachine($machine->provider_vm_id),
                'reboot' => $this->provider->rebootVirtualMachine($machine->provider_vm_id),
                default => $this->provider->destroyVirtualMachine($machine->provider_vm_id),
            };
        } catch (ProviderError $error) {
            $this->log($machine, $action, 'failed', $error->getMessage(), $user);
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['status' => match ($action) {
            'start' => MachineStatus::Starting, 'stop' => MachineStatus::Stopping, 'reboot' => MachineStatus::Rebooting, default => MachineStatus::Destroying,
        }, 'pending_operation' => $action, 'provider_job_id' => $job->id, 'failure_message' => null])->save();
        $this->log($machine, $action, 'requested', null, $user);

        return $machine;
    }

    /** Settles a finished provider job, then finishes any CloudBill call still open. Safe to call at any time. */
    public function refresh(Machine $machine): Machine
    {
        if ($machine->provider_job_id !== null && $machine->pending_operation !== null) {
            $job = $this->provider->job($machine->provider_job_id);
            if ($job->isFinished()) {
                $machine = DB::transaction(function () use ($machine, $job): Machine {
                    $locked = Machine::query()->whereKey($machine->id)->lockForUpdate()->firstOrFail();
                    if ($locked->provider_job_id === $job->id && $locked->pending_operation !== null) {
                        $this->apply($locked, $job);
                    }

                    return $locked;
                });
            }
        }
        $this->syncBilling($machine);
        if ($machine->pending_billing_change !== null && $machine->status !== MachineStatus::Destroyed) {
            $this->finishBillingChange($machine);
        }

        return $machine;
    }

    /**
     * The prices of a choice: the machine at the cycle, its public IPv4 and its image's licence following it (a per-vCPU
     * licence at the size's vCPUs). Each option takes its first price CloudBill can quote for this account
     * (Extra::candidates: same cycle as the machine, else the monthly term).
     *
     * @return array{0: PriceReference, 1: PriceReference|null, 2: PriceReference|null}
     */
    private function references(Size $size, ?Image $image, bool $publicIpv4, BillingCycle $cycle, BillingProfile $profile): array
    {
        $price = $size->reference($cycle) ?? throw ValidationException::withMessages(['billing_cycle' => "{$size->name} is not offered {$cycle->label()}. Choose another billing option."]);
        $ipPrice = null;
        if ($publicIpv4) {
            $ipPrice = $this->option(Extra::offered(Extra::PUBLIC_IPV4), $cycle, $size->cpu, $profile) ?? throw ValidationException::withMessages(['public_ipv4' => 'Public IPv4 addresses are not offered right now.']);
        }
        $licencePrice = null;
        if ($image?->licence_extra_id !== null) {
            $licence = $image->licence;
            $licencePrice = ($licence?->is_enabled ? $this->option($licence, $cycle, $size->cpu, $profile) : null) ?? throw ValidationException::withMessages(['image_id' => "{$image->name} needs a licence that is not offered right now."]);
        }

        return [$price, $ipPrice, $licencePrice];
    }

    private function option(?Extra $extra, BillingCycle $cycle, int $vcpus, BillingProfile $profile): ?PriceReference
    {
        foreach ($extra?->candidates($cycle, $vcpus) ?? [] as $candidate) {
            if ($this->prices->quote($profile, ['option' => $candidate]) !== []) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Refuses a choice CloudBill can't price, and a prepaid fixed term the wallet doesn't cover (it is charged upfront).
     *
     * @param  list<PriceReference>  $references
     */
    private function affordable(BillingProfile $profile, array $references, BillingCycle $cycle): void
    {
        $total = $this->total($profile, $references);
        if ($cycle !== BillingCycle::Hourly && $profile->payment_model === 'prepaid' && ! $this->covers($profile, $total)) {
            throw ValidationException::withMessages(['billing_cycle' => "A {$cycle->label()} machine is charged upfront: {$total['currency']} {$total['amount']} plus tax for the first {$cycle->unit()}. Add funds to your wallet, or choose hourly billing."]);
        }
    }

    /**
     * @param  list<PriceReference>  $references
     * @return array{amount: string, currency: string}
     */
    private function total(BillingProfile $profile, array $references): array
    {
        try {
            return $this->prices->periodTotal($profile, $references) ?? throw ValidationException::withMessages(['billing_cycle' => 'Prices are not available right now. Try again in a minute.']);
        } catch (CloudBillException $exception) {
            if ($exception->isValidation()) {
                throw ValidationException::withMessages(['billing_cycle' => 'This combination can\'t be billed for your account. Choose another size or billing option.']);
            }
            throw $exception;
        }
    }

    /**
     * Whether the wallet's available funds cover a pre-tax total (tax is added when charged).
     *
     * shortcut: compares against the pre-tax total, so a wallet covering only that may end slightly short once tax is charged;
     * CloudBill retries what it couldn't charge and collections follow. Upgrade with a tax-inclusive quote from CloudBill.
     *
     * @param  array{amount: string, currency: string}  $total
     */
    private function covers(BillingProfile $profile, array $total): bool
    {
        $available = $this->balance->of($profile)['wallet']['available']['amount'] ?? '0.00';

        return is_string($available) && is_numeric($available) && is_numeric($total['amount']) && bccomp($available, $total['amount'], 4) >= 0;
    }

    private function apply(Machine $machine, AsyncJob $job): void
    {
        $operation = (string) $machine->pending_operation;
        $ok = $job->status === 'succeeded';
        $vm = $machine->provider_vm_id === null ? null : $this->provider->virtualMachine($machine->provider_vm_id);
        $changes = ['pending_operation' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500)];
        $changes['status'] = match (true) {
            $operation === 'deploy' => $ok ? MachineStatus::Running : MachineStatus::Failed,
            $operation === 'destroy' => $ok ? MachineStatus::Destroyed : ($vm?->state === 'Stopped' ? MachineStatus::Stopped : MachineStatus::Running),
            $operation === 'stop' => $ok ? MachineStatus::Stopped : MachineStatus::Running,
            $operation === 'start' => $ok ? MachineStatus::Running : MachineStatus::Stopped,
            default => MachineStatus::Running,
        };
        if ($operation === 'deploy' && $ok) {
            $changes += ['running_since' => now(), 'public_ip' => $vm?->publicIp, 'private_ip' => $vm?->privateIp];
        }
        if ($operation === 'destroy' && $ok) {
            $changes += ['destroyed_at' => now(), 'public_ip' => null];
        }
        $machine->forceFill($changes)->save();
        $this->log($machine, $operation === 'deploy' ? 'create' : $operation, $ok ? 'succeeded' : 'failed', $ok ? null : $job->error);

        if ($operation === 'deploy' && ! $ok && $machine->provider_vm_id !== null) {
            // Free what the failed machine holds (its address); it was never billed.
            try {
                $this->provider->destroyVirtualMachine($machine->provider_vm_id);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /** @return list<array{0: string, 1: array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}}> */
    private static function resources(Machine $machine): array
    {
        return array_values(array_filter([
            ['compute.instance', $machine->price_reference],
            $machine->ip_price_reference === null ? null : ['network.ip_address', $machine->ip_price_reference],
            $machine->licence_price_reference === null ? null : ['license.os', $machine->licence_price_reference],
        ]));
    }

    /** Registers a machine that has run, and terminates a destroyed one, in CloudBill; retried until it works. */
    private function syncBilling(Machine $machine): void
    {
        $runningSince = $machine->running_since;
        $needsRegistration = $machine->billed_at === null;
        $needsTermination = $machine->status === MachineStatus::Destroyed && $machine->billed_at !== null && $machine->billing_ended_at === null;
        if (($runningSince === null || ! $needsRegistration) && ! $needsTermination) {
            return;
        }
        try {
            if ($needsRegistration && $runningSince !== null) {
                $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
                $machine->loadMissing(['region', 'size']);
                $names = ['compute.instance' => $machine->name, 'network.ip_address' => "{$machine->name} public IPv4", 'license.os' => "{$machine->name} ".($machine->licence_name ?? 'licence')];
                foreach (self::resources($machine) as [$type, $reference]) {
                    $this->billing->register($profile, $type, $machine->id, $reference['offering'], $names[$type], $runningSince,
                        $type === 'compute.instance' ? ['region' => $machine->region->code, 'size' => $machine->size->code] : [], $reference['billing_cycle'], $reference['quantity'] ?? '1');
                }
                $machine->forceFill(['billed_at' => now()])->save();
            }
            if ($machine->status === MachineStatus::Destroyed && $machine->billed_at !== null && $machine->billing_ended_at === null) {
                $at = $machine->destroyed_at ?? now();
                foreach (self::resources($machine) as [$type]) {
                    $this->billing->terminate($type, $machine->id, $at);
                }
                $machine->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:machines:sync tries again
        }
    }

    /**
     * Sends CloudBill the events of a saved billing change (same event ids and time on every attempt, so a retry
     * replays). Returns whether it is done. A refusal from CloudBill drops the change and keeps the old billing.
     */
    private function finishBillingChange(Machine $machine): bool
    {
        $change = $machine->pending_billing_change;
        if ($change === null) {
            return true;
        }
        $at = CarbonImmutable::parse($change['at']);
        $old = ['compute.instance' => $machine->price_reference, 'network.ip_address' => $machine->ip_price_reference, 'license.os' => $machine->licence_price_reference];
        $new = ['compute.instance' => $change['price_reference'], 'network.ip_address' => $change['ip_price_reference'], 'license.os' => $change['licence_price_reference']];
        try {
            foreach ($new as $type => $reference) {
                if ($reference === null || $old[$type] === null) {
                    continue;
                }
                $offering = $reference['offering'] !== $old[$type]['offering'] ? $reference['offering'] : null;
                $cycle = $reference['billing_cycle'] !== $old[$type]['billing_cycle'] ? $reference['billing_cycle'] : null;
                if ($offering !== null || $cycle !== null) {
                    // An offering move into a fixed term names the cycle too (the term's price has several).
                    $this->billing->change($type, $machine->id, "billing:{$type}:{$machine->id}:{$change['version']}", $at, $offering, $cycle ?? $reference['billing_cycle']);
                }
            }
        } catch (CloudBillException $exception) {
            if ($exception->isTransient()) {
                report($exception);

                return false;
            }
            $machine->forceFill(['pending_billing_change' => null])->save();
            $this->log($machine, 'billing', 'failed', 'CloudBill refused the change: '.$exception->getMessage());
            throw ValidationException::withMessages(['billing_cycle' => 'This billing option can\'t be used for this machine right now.']);
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
        $label = BillingCycle::from($change['billing_cycle'])->label();
        $machine->forceFill(['billing_cycle' => $change['billing_cycle'], 'billing_version' => $change['version'], 'pending_billing_change' => null,
            'price_reference' => $change['price_reference'], 'ip_price_reference' => $change['ip_price_reference'], 'licence_price_reference' => $change['licence_price_reference']])->save();
        $this->log($machine, 'billing', 'succeeded', $label);

        return true;
    }

    private function log(Machine $machine, string $action, string $outcome, ?string $message, ?User $user = null): void
    {
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => $action, 'outcome' => $outcome,
            'message' => $message === null ? null : mb_substr($message, 0, 500), 'user_id' => $user?->id]);
    }
}
