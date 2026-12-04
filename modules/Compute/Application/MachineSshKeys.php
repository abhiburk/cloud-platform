<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Compute\Domain\SshKey;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Puts another SSH key on a stopped machine (CloudStack's resetSSHKeyForVirtualMachine), for images that take their key
 * from the cloud. It applies when the machine next starts; the machine shows the new key once the cloud's job is done.
 */
final readonly class MachineSshKeys
{
    public function __construct(private Connections $connections) {}

    public function reset(Machine $machine, string $sshKeyId, User $user): Machine
    {
        $machine->loadMissing('image');
        if ($machine->image->sshKeyMethod() !== 'provider') {
            throw new ConflictHttpException($machine->image->sshKeyMethod() === 'user_data'
                ? 'This image takes its SSH key once, at first boot: it can\'t be changed by the cloud. Add keys on the machine itself.'
                : 'This image signs in with a password, not an SSH key.');
        }
        if ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null || $machine->provider_vm_id === null) {
            throw new ConflictHttpException('Stop the machine first: the new key applies when it next starts.');
        }
        $key = SshKey::query()->where('organization_id', $machine->organization_id)->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $machine->project_id))
            ->find($sshKeyId) ?? throw ValidationException::withMessages(['ssh_key_id' => 'Choose one of the SSH keys of this project or the whole organization.']);
        // The key pair goes in the machine's own account or project, as CloudStack requires.
        $cloud = $this->connections->forOwner($machine->region_id, 'virtual_machines', $machine->organization_id, $machine->provider_account, $machine->provider_project);
        try {
            $job = $cloud->resetSshKey($machine->provider_vm_id, $key->public_key);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['pending_operation' => 'reset_ssh_key', 'provider_job_id' => $job->id, 'pending_ssh_key_id' => $key->id, 'failure_message' => null])->save();
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => 'reset_ssh_key', 'outcome' => 'requested', 'message' => "Key {$key->name}", 'user_id' => $user->id]);

        return $machine;
    }
}
