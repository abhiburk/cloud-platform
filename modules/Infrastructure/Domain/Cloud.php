<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A connection to one cloud (CloudStack, OpenStack, Proxmox; the simulator in development). Regions run on it.
 *
 * @property string $id
 * @property string $name
 * @property CloudType $type
 * @property string|null $endpoint
 * @property array<string, string>|null $credentials encrypted; never shown again
 * @property 'unchecked'|'connected'|'error'|'unsupported' $status
 * @property string|null $last_error
 * @property CarbonImmutable|null $last_checked_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class Cloud extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['type' => CloudType::class, 'credentials' => 'encrypted:array', 'last_checked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
