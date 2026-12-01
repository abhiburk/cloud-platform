<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An operating system image (a provider template) in one region.
 *
 * @property string $id
 * @property string $region_id
 * @property string $provider_template_id
 * @property string $name
 * @property string $os_family
 * @property int $min_disk_gb
 * @property bool $is_enabled
 * @property int $sort
 * @property string|null $licence_extra_id
 * @property CarbonImmutable|null $missing_at
 * @property-read Region $region
 */
class Image extends Model
{
    use HasUuids;

    protected $table = 'catalog_images';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'min_disk_gb' => 'integer', 'missing_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /** @return BelongsTo<Extra, $this> the licence this image needs (Windows), billed with the machine */
    public function licence(): BelongsTo
    {
        return $this->belongsTo(Extra::class, 'licence_extra_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeOffered(Builder $query): void
    {
        $query->where('is_enabled', true)->whereNull('missing_at')->whereHas('region', fn (Builder $r) => $r->where('is_enabled', true)->whereNull('missing_at'));
    }
}
