<?php

declare(strict_types=1);

namespace Modules\Quotas\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A project's own cap, set by the organization's admins within the organization's limits.
 *
 * @property string $id
 * @property string $project_id
 * @property string $resource
 * @property int $limit
 */
class ProjectQuota extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['limit' => 'integer'];
    }
}
