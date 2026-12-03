<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Infrastructure\Domain\Cloud;

/**
 * A provider zone offered to customers.
 *
 * @property string $id
 * @property string $cloud_id the cloud this region runs on
 * @property string $provider_zone_id its place in that cloud (zone, region or cluster)
 * @property string $code
 * @property string $name
 * @property string|null $location
 * @property string|null $country_code ISO 3166-1 alpha-2, upper case (the region's flag)
 * @property bool $is_enabled
 * @property int $sort
 * @property CarbonImmutable|null $missing_at
 */
class Region extends Model
{
    use HasUuids;

    protected $table = 'catalog_regions';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'missing_at' => 'immutable_datetime'];
    }

    /** @return HasMany<Image, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(Image::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeOffered(Builder $query): void
    {
        $query->where('is_enabled', true)->whereNull('missing_at');
    }

    /** @return BelongsTo<Cloud, $this> */
    public function cloud(): BelongsTo
    {
        return $this->belongsTo(Cloud::class);
    }
}
