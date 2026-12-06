<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Infrastructure\Services\Definitions;
use Modules\Infrastructure\Services\ServiceDefinition;

/**
 * The tenant's choices for one cloud service (docs/ADMIN_PLAN.md §3a): offered or not, and the name and description
 * customers see; its billable units are CloudServiceCharge rows. What the service is lives in its definition (code).
 *
 * @property string $key
 * @property bool $is_enabled
 * @property string|null $name
 * @property string|null $description
 * @property int $sort
 * @property CarbonImmutable $updated_at
 */
final class CloudService extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['key'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'sort' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    public function definition(): ServiceDefinition
    {
        return Definitions::of($this->key);
    }

    /** The name customers see. */
    public function label(): string
    {
        return $this->name ?? $this->definition()->label;
    }

    /** @return HasMany<CloudServiceCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(CloudServiceCharge::class, 'service_key', 'key');
    }

    /** Offered, by the tenant, with every service it builds on offered too. */
    /** @return list<string> the keys of every service offered now (on, with what it needs on) */
    public static function offeredKeys(): array
    {
        return array_values(array_filter(self::query()->where('is_enabled', true)->pluck('key')->map(strval(...))->all(), self::offered(...)));
    }

    public static function offered(string $key): bool
    {
        $service = self::query()->find($key);

        return $service instanceof self && $service->is_enabled && array_reduce($service->definition()->requires, static fn (bool $ok, string $r): bool => $ok && self::offered($r), true);
    }
}
