<?php

declare(strict_types=1);

namespace Modules\Quotas\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $quota_tier_id
 * @property string $resource
 * @property string|null $region_id null: all regions together
 * @property int $limit
 */
class QuotaTierLimit extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['limit' => 'integer'];
    }
}
