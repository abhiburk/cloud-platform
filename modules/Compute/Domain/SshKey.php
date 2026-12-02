<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Organizations\Domain\Project;

/**
 * A public SSH key the organization can put on new machines.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $public_key
 * @property string $fingerprint
 * @property string|null $created_by
 * @property string|null $project_id null: every project's
 * @property CarbonImmutable $created_at
 */
class SshKey extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
