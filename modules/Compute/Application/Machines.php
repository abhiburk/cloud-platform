<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Domain\BillingProfile;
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
 * nothing; it stays billed while stopped (disk and address stay reserved) and is terminated in CloudBill when it is
 * destroyed. Its public IPv4 is a second resource with its own monthly price. CloudBill calls are retried by the sync
 * until they succeed; their event ids make retries safe.
 */
final readonly class Machines
{
    public function __construct(private CloudProvider $provider, private BillableResources $billing) {}

    /**
     * @param  array{name: string, region_id: string, image_id: string, size_id: string, ssh_key_id: string|null, public_ipv4: bool}  $input
     */
    public function create(Organization $organization, User $user, array $input): Machine
    {
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered regions.']);
        $image = Image::query()->offered()->where('region_id', $region->id)->find($input['image_id'])
            ?? throw ValidationException::withMessages(['image_id' => 'This image is not offered in the chosen region.']);
        $size = Size::query()->offered()->find($input['size_id']) ?? throw ValidationException::withMessages(['size_id' => 'Choose one of the offered sizes.']);
        $price = $size->priceReference() ?? throw ValidationException::withMessages(['size_id' => 'This size has no price yet.']);
        if ($image->min_disk_gb > $size->disk_gb) {
            throw ValidationException::withMessages(['size_id' => "{$image->name} needs at least {$image->min_disk_gb} GB of disk; choose a larger size."]);
        }
        $ipPrice = null;
        if ($input['public_ipv4']) {
            $ipPrice = Extra::offered(Extra::PUBLIC_IPV4)?->priceReference() ?? throw ValidationException::withMessages(['public_ipv4' => 'Public IPv4 addresses are not offered right now.']);
        }
        $key = $input['ssh_key_id'] === null ? null : (SshKey::query()->where('organization_id', $organization->id)->find($input['ssh_key_id'])
            ?? throw ValidationException::withMessages(['ssh_key_id' => 'Choose one of your SSH keys.']));
        if ($key === null && $image->os_family !== 'windows') {
            throw ValidationException::withMessages(['ssh_key_id' => 'Choose an SSH key: it is how you sign in to a Linux machine.']);
        }

        $machine = DB::transaction(function () use ($organization, $user, $input, $region, $image, $size, $price, $ipPrice, $key): Machine {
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
                'ssh_key_id' => $key?->id, 'ssh_key_name' => $key?->name, 'public_ipv4' => $input['public_ipv4'],
                'price_reference' => Machine::store($price), 'ip_price_reference' => $ipPrice === null ? null : Machine::store($ipPrice),
                'status' => MachineStatus::Provisioning, 'pending_operation' => 'deploy', 'created_by' => $user->id,
            ]);
            $this->log($machine, 'create', 'requested', null, $user);

            return $machine;
        });

        try {
            $job = $this->provider->deployVirtualMachine(new DeployVirtualMachine($machine->name, $region->provider_zone_id, $image->provider_template_id,
                $size->provider_offering_id, $key?->public_key, $machine->public_ipv4));
            $machine->forceFill(['provider_vm_id' => $job->virtualMachineId, 'provider_job_id' => $job->id])->save();
        } catch (ProviderError $error) {
            $machine->forceFill(['status' => MachineStatus::Failed, 'pending_operation' => null, 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
            $this->log($machine, 'create', 'failed', $error->getMessage());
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

        return $machine;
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
                $this->billing->register($profile, 'compute.instance', $machine->id, $machine->price_reference['offering'], $machine->name, $runningSince,
                    ['region' => $machine->region->code, 'size' => $machine->size->code]);
                if ($machine->ip_price_reference !== null) {
                    $this->billing->register($profile, 'network.ip_address', $machine->id, $machine->ip_price_reference['offering'], "{$machine->name} public IPv4", $runningSince);
                }
                $machine->forceFill(['billed_at' => now()])->save();
            }
            if ($machine->status === MachineStatus::Destroyed && $machine->billed_at !== null && $machine->billing_ended_at === null) {
                $at = $machine->destroyed_at ?? now();
                $this->billing->terminate('compute.instance', $machine->id, $at);
                if ($machine->ip_price_reference !== null) {
                    $this->billing->terminate('network.ip_address', $machine->id, $at);
                }
                $machine->forceFill(['billing_ended_at' => now()])->save();
            }
        } catch (Throwable $exception) {
            report($exception);   // platform:machines:sync tries again
        }
    }

    private function log(Machine $machine, string $action, string $outcome, ?string $message, ?User $user = null): void
    {
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => $action, 'outcome' => $outcome,
            'message' => $message === null ? null : mb_substr($message, 0, 500), 'user_id' => $user?->id]);
    }
}
