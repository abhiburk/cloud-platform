<?php

declare(strict_types=1);

namespace Modules\Quotas\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Staff's own limit for one organization, in place of its tier's for that resource (and region).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $resource
 * @property string|null $region_id
 * @property int $limit
 * @property string|null $note
 */
class QuotaOverride extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['limit' => 'integer'];
    }
}
