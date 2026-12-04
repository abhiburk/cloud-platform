<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use Illuminate\Validation\ValidationException;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Contracts\ProviderError;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * ISOs in machines' CD drives (cloud service "ISO library"): the ISOs staff offer in the machine's region, one at a
 * time, attached and detached by jobs. Free.
 */
final class MachineIsos
{
    public function __construct(private Connections $connections) {}

    /**
     * The ISOs offered in the region (staff's), and for a machine its organization's own ready ISOs of its project there
     * (docs/IMAGES.md).
     *
     * @return list<array{id: string, name: string, os: string|null, bootable: bool, mine: bool}>
     */
    public function offered(string $regionId, ?Machine $for = null): array
    {
        if (! CloudService::query()->where('key', 'isos')->where('is_enabled', true)->exists()) {
            return [];
        }
        $ids = (array) ($this->connections->regionSetting($regionId, 'isos', 'offered_isos') ?? []);
        $connection = Region::query()->with('connection.provider')->find($regionId)?->connection;
        $items = $ids === [] || $connection === null ? [] : array_filter($this->connections->inventory($connection, InventoryKind::Isos), static fn ($i): bool => in_array($i->id, $ids, true));
        $offered = array_values(array_map(static fn ($i): array => ['id' => $i->id, 'name' => $i->name, 'os' => $i->details['OS'] ?? null, 'bootable' => ($i->details['Bootable'] ?? 'yes') === 'yes', 'mine' => false], $items));
        if ($for === null) {
            return $offered;
        }
        $own = Image::query()->where('organization_id', $for->organization_id)->where('project_id', $for->project_id)->where('kind', 'iso')->where('status', 'ready')->get();
        $mapped = ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->where('region_id', $regionId)->whereIn('product_id', $own->modelKeys())->pluck('offering_id', 'product_id');
        foreach ($own as $iso) {
            if (isset($mapped[$iso->id])) {
                $offered[] = ['id' => (string) $mapped[$iso->id], 'name' => $iso->name, 'os' => $iso->os_name, 'bootable' => true, 'mine' => true];
            }
        }

        return $offered;
    }

    public function attach(Machine $machine, string $isoId): Machine
    {
        $machine = $this->settle($machine);
        $iso = collect($this->offered($machine->region_id, $machine))->firstWhere('id', $isoId) ?? throw ValidationException::withMessages(['iso_id' => 'Choose one of the ISOs offered in this region.']);
        $this->ready($machine);
        if ($machine->iso_id !== null) {
            throw ValidationException::withMessages(['iso_id' => "{$machine->iso_name} is attached: detach it first."]);
        }
        try {
            $job = $this->connections->forRegion($machine->region_id)->attachIso($isoId, (string) $machine->provider_vm_id);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['iso_id' => $error->getMessage()]);
        }
        $machine->forceFill(['iso_id' => $isoId, 'iso_name' => $iso['name'], 'iso_status' => 'attaching', 'iso_job_id' => $job->id, 'iso_failure' => null])->save();
        MachineEvent::record($machine->id, 'iso_attach', 'requested', $iso['name']);

        return $machine;
    }

    public function detach(Machine $machine): Machine
    {
        $machine = $this->settle($machine);
        $this->ready($machine);
        if ($machine->iso_status !== 'attached') {
            throw new ConflictHttpException('No ISO is attached.');
        }
        try {
            $job = $this->connections->forRegion($machine->region_id)->detachIso((string) $machine->provider_vm_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $machine->forceFill(['iso_status' => 'detaching', 'iso_job_id' => $job->id, 'iso_failure' => null])->save();
        MachineEvent::record($machine->id, 'iso_detach', 'requested', $machine->iso_name);

        return $machine;
    }

    public function settle(Machine $machine): Machine
    {
        if ($machine->iso_job_id === null) {
            return $machine;
        }
        $job = $this->connections->forRegion($machine->region_id)->job($machine->iso_job_id);
        if (! $job->isFinished()) {
            return $machine;
        }
        $ok = $job->status === 'succeeded';
        $attaching = $machine->iso_status === 'attaching';
        MachineEvent::record($machine->id, $attaching ? 'iso_attach' : 'iso_detach', $ok ? 'succeeded' : 'failed', $ok ? $machine->iso_name : $job->error, '');
        $machine->forceFill(['iso_job_id' => null, 'iso_failure' => $ok ? null : mb_substr((string) $job->error, 0, 500),
            ...($attaching === $ok ? ['iso_status' => 'attached'] : ['iso_status' => null, 'iso_id' => null, 'iso_name' => null])])->save();

        return $machine;
    }

    private function ready(Machine $machine): void
    {
        if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true) || $machine->pending_operation !== null || $machine->iso_job_id !== null) {
            throw new ConflictHttpException('The machine is busy. Try again in a moment.');
        }
    }
}
