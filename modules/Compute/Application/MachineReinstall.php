<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Image;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Reinstalls a machine from another image (CloudStack's restoreVirtualMachine): its boot disk starts over, its data
 * volumes, address and size stay, and it keeps running or stopped. When the image's licence differs (Windows ↔ Linux,
 * another licence), its billing follows once the job is done (Machines::finishReinstall). A machine on a monthly or
 * yearly term changes its licence only after moving to hourly billing.
 */
final readonly class MachineReinstall
{
    public function __construct(private Connections $connections, private Machines $machines, private Ordering $ordering) {}

    public function reinstall(Machine $machine, string $imageId, User $user): Machine
    {
        $machine->loadMissing(['image', 'size']);
        if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true) || $machine->pending_operation !== null || $machine->provider_vm_id === null) {
            throw new ConflictHttpException('The machine is busy. Try again when it has finished.');
        }
        $image = Image::query()->usableBy($machine->organization_id)->where('kind', 'template')->with('licence')->find($imageId) ?? throw ValidationException::withMessages(['image_id' => 'Choose one of the offered images.']);
        if ($image->isPrivate() && $image->project_id !== $machine->project_id) {
            throw ValidationException::withMessages(['image_id' => 'Your template belongs to another project than the machine.']);
        }
        $template = $image->offeringIn($machine->region_id) ?? throw ValidationException::withMessages(['image_id' => "{$image->name} is not offered in this machine's region."]);
        $disk = (int) ($machine->boot_disk_gb ?? $machine->size->disk_gb);
        if ($image->min_disk_gb > $disk) {
            throw ValidationException::withMessages(['image_id' => "{$image->name} needs at least {$image->min_disk_gb} GB of boot disk; this machine has {$disk} GB."]);
        }
        $new = $this->machines->licenceFor($machine, $image);
        $old = $machine->licence_price_reference;
        $licenceChanges = ($old === null) !== ($new === null) || ($old !== null && $new !== null && $old['offering'] !== $new->offering);
        if ($licenceChanges && ($machine->billing_cycle !== BillingCycle::HOURLY || $machine->paid_monthly)) {
            throw ValidationException::withMessages(['image_id' => 'This changes the licence billed with the machine: move it to hourly billing first (Change billing), then reinstall.']);
        }
        if ($new !== null) {
            $this->ordering->check(BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail(), [$new], null);
        }
        try {
            $job = $this->connections->forRegion($machine->region_id)->reinstallVirtualMachine($machine->provider_vm_id, $template->offering_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['pending_operation' => 'reinstall', 'provider_job_id' => $job->id, 'reinstall_image_id' => $image->id, 'failure_message' => null])->save();
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => 'reinstall', 'outcome' => 'requested', 'message' => "From {$machine->image->name} to {$image->name}", 'user_id' => $user->id]);

        return $machine;
    }
}
