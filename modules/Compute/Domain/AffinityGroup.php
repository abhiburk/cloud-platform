<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An affinity group: a project's machines in a region kept on different hosts (anti-affinity) or on one (affinity).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property string $region_id
 * @property string $name
 * @property string $type
 * @property string|null $description
 * @property 'creating'|'ready'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_group_id
 * @property string|null $provider_account
 * @property string|null $provider_project
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class AffinityGroup extends Model
{
    use HasUuids;

    /** CloudStack's types, as customers read them. */
    public const array TYPES = [
        'host anti-affinity' => 'Keep apart: never on the same host',
        'non-strict host anti-affinity' => 'Keep apart when possible',
        'host affinity' => 'Keep together: always on the same host',
        'non-strict host affinity' => 'Keep together when possible',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsToMany<Machine, $this> */
    public function machines(): BelongsToMany
    {
        return $this->belongsToMany(Machine::class, 'machine_affinity_groups');
    }
}
