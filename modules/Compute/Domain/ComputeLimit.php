<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An organization's own limits, set by staff; without a row the defaults in config('platform.compute') apply.
 *
 * @property string $organization_id
 * @property int $max_machines
 * @property int $max_vcpus
 * @property int|null $max_volume_gb
 * @property int|null $max_networks
 */
class ComputeLimit extends Model
{
    protected $primaryKey = 'organization_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @return array{max_machines: int, max_vcpus: int, max_volume_gb: int, max_networks: int} */
    public static function for(string $organizationId): array
    {
        $own = self::query()->find($organizationId);

        return [
            'max_machines' => $own->max_machines ?? config()->integer('platform.compute.max_machines'),
            'max_vcpus' => $own->max_vcpus ?? config()->integer('platform.compute.max_vcpus'),
            'max_volume_gb' => $own->max_volume_gb ?? config()->integer('platform.compute.max_volume_gb'),
            'max_networks' => $own->max_networks ?? config()->integer('platform.compute.max_networks'),
        ];
    }

    /**
     * Refuses (on `$field`) when adding these to a project would pass one of the project's own limits (docs/OPEN_ITEMS.md
     * #7d). Callers hold the organization's lock, as for the organization's limits. Zero additions are not checked.
     */
    public static function checkProject(string $projectId, string $field, int $machines = 0, int $vcpus = 0, int $volumeGb = 0, int $networks = 0): void
    {
        $caps = DB::table('projects')->where('id', $projectId)->first(['name', 'max_machines', 'max_vcpus', 'max_volume_gb', 'max_networks']);
        if ($caps === null) {
            return;
        }
        $running = ($machines > 0 && $caps->max_machines !== null) || ($vcpus > 0 && $caps->max_vcpus !== null)
            ? DB::table('machines')->join('catalog_sizes', 'catalog_sizes.id', '=', 'machines.size_id')->where('machines.project_id', $projectId)
                ->whereNotIn('machines.status', ['destroyed', 'failed'])->selectRaw('count(*) as n, coalesce(sum(catalog_sizes.cpu), 0) as cpu')->first()
            : null;
        $over = match (true) {
            $machines > 0 && $caps->max_machines !== null && (int) $running?->n + $machines > $caps->max_machines => "{$caps->name} can run up to {$caps->max_machines} machines.",
            $vcpus > 0 && $caps->max_vcpus !== null && ($used = (int) $running?->cpu + $vcpus) > $caps->max_vcpus => "This would use {$used} of {$caps->name}'s {$caps->max_vcpus} vCPUs.",
            $volumeGb > 0 && $caps->max_volume_gb !== null && ($gb = (int) DB::table('volumes')->where('project_id', $projectId)->whereNotIn('status', ['deleted', 'failed'])->sum('size_gb') + $volumeGb) > $caps->max_volume_gb => "This would use {$gb} of {$caps->name}'s {$caps->max_volume_gb} GB of disk storage.",
            $networks > 0 && $caps->max_networks !== null && DB::table('networks')->where('project_id', $projectId)->where('status', '!=', 'deleted')->count() + $networks > $caps->max_networks => "{$caps->name} can have up to {$caps->max_networks} networks.",
            default => null,
        };
        if ($over !== null) {
            throw ValidationException::withMessages([$field => $over.' An owner or admin can raise the project\'s limits.']);
        }
    }
}
