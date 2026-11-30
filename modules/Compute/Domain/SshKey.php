<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A public SSH key the organization can put on new machines.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $public_key
 * @property string $fingerprint
 * @property string|null $created_by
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
}
