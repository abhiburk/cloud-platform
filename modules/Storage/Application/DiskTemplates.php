<?php

declare(strict_types=1);

namespace Modules\Storage\Application;

use App\Models\User;
use Modules\Catalog\Application\PrivateImages;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Modules\Organizations\Domain\Organization;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Domain\VolumeStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A template of the organization's own (docs/IMAGES.md) made from a boot disk: from a snapshot of one, or from a stopped
 * machine's boot disk itself (CloudStack's Create template on a snapshot or a volume). A data disk doesn't boot, so it
 * can't become a template.
 */
final readonly class DiskTemplates
{
    public function __construct(private PrivateImages $images) {}

    /** @param  array{name: string, description: ?string, os_type_id: string, password_enabled: bool, ssh_key_enabled: bool, default_username: ?string, operating_system_id?: ?string}  $input */
    public function fromSnapshot(Organization $organization, Snapshot $snapshot, User $user, array $input): Image
    {
        $volume = $snapshot->kind === 'volume' && $snapshot->volume_id !== null ? Volume::query()->find($snapshot->volume_id) : null;
        if ($snapshot->status !== 'ready' || $volume === null || $snapshot->provider_snapshot_id === null) {
            throw new ConflictHttpException('Only a ready snapshot of a disk can become a template.');
        }
        if ($volume->kind !== 'boot') {
            throw new ConflictHttpException('This is a snapshot of a data disk: only a boot disk\'s snapshot can become a template.');
        }

        return $this->images->fromDisk($organization, $user, $snapshot->project_id, Region::query()->findOrFail($volume->region_id), $volume->provider_account, $volume->provider_project,
            'snapshot', $snapshot->provider_snapshot_id, $input);
    }

    /** @param  array{name: string, description: ?string, os_type_id: string, password_enabled: bool, ssh_key_enabled: bool, default_username: ?string, operating_system_id?: ?string}  $input */
    public function fromBootDisk(Organization $organization, Volume $volume, User $user, array $input): Image
    {
        if ($volume->kind !== 'boot' || $volume->provider_volume_id === null || $volume->status !== VolumeStatus::Attached) {
            throw new ConflictHttpException('Only a machine\'s boot disk can become a template.');
        }
        $machine = $volume->machine_id === null ? null : Machine::query()->find($volume->machine_id);
        if ($machine === null || $machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null) {
            throw new ConflictHttpException('Stop the machine first: a template is made from a stopped machine\'s disk, so it is consistent.');
        }

        return $this->images->fromDisk($organization, $user, $volume->project_id, Region::query()->findOrFail($volume->region_id), $volume->provider_account, $volume->provider_project,
            'volume', $volume->provider_volume_id, $input);
    }

    /** @return array<string, list<string>> the form's rules (both sources) */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._()-]*$/'],
            'description' => ['nullable', 'string', 'max:255'],
            'os_type_id' => ['required', 'string', 'max:100'],
            'password_enabled' => ['sometimes', 'boolean'],
            'ssh_key_enabled' => ['sometimes', 'boolean'],
            'default_username' => ['nullable', 'string', 'max:32', 'regex:/^[a-z_][a-z0-9_-]*$/'],
            'operating_system_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  validated by {@see self::rules()}
     * @return array{name: string, description: ?string, os_type_id: string, password_enabled: bool, ssh_key_enabled: bool, default_username: ?string, operating_system_id: ?string}
     */
    public static function input(array $data): array
    {
        return ['name' => trim((string) $data['name']), 'description' => isset($data['description']) ? (string) $data['description'] : null, 'os_type_id' => (string) $data['os_type_id'],
            'password_enabled' => (bool) ($data['password_enabled'] ?? false), 'ssh_key_enabled' => (bool) ($data['ssh_key_enabled'] ?? true),
            'default_username' => isset($data['default_username']) ? (string) $data['default_username'] : null, 'operating_system_id' => isset($data['operating_system_id']) ? (string) $data['operating_system_id'] : null];
    }
}
