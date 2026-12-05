<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Infrastructure\Domain\Connection;

/**
 * A Kubernetes version a connection's cloud runs (synced from it); staff choose which are offered.
 *
 * @property string $id
 * @property string $connection_id
 * @property string $provider_version_id
 * @property string $name
 * @property string $semantic_version
 * @property int $min_cpu
 * @property int $min_memory_mb
 * @property bool $supports_ha
 * @property bool $supports_autoscaling
 * @property string|null $provider_zone_id
 * @property bool $is_enabled
 * @property CarbonImmutable|null $missing_at
 */
final class KubernetesVersion extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['supports_ha' => 'boolean', 'supports_autoscaling' => 'boolean', 'is_enabled' => 'boolean', 'missing_at' => 'immutable_datetime', 'min_cpu' => 'integer', 'min_memory_mb' => 'integer'];
    }

    /** @return BelongsTo<Connection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(Connection::class);
    }

    /** @param Builder<self> $query */
    public function scopeOffered(Builder $query): void
    {
        $query->where('is_enabled', true)->whereNull('missing_at');
    }
}
