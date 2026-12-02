<?php

declare(strict_types=1);

namespace Modules\Quotas\Domain;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A set of limits organizations are given (Starter, Standard, Business…), edited by staff.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property bool $is_default new organizations start on it
 * @property string|null $upgrades_to_id where an organization on it moves once its billing is ready
 * @property int $sort
 * @property-read Collection<int, QuotaTierLimit> $limits
 * @property-read QuotaTier|null $upgradesTo
 */
class QuotaTier extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** Only one tier is where new organizations start: marking one unmarks the others first. */
    protected static function booted(): void
    {
        static::saving(function (QuotaTier $tier): void {
            if ($tier->is_default && $tier->isDirty('is_default')) {
                self::query()->when($tier->exists, fn ($q) => $q->whereKeyNot($tier->id))->where('is_default', true)->update(['is_default' => false]);
            }
        });
    }

    /** @return HasMany<QuotaTierLimit, $this> */
    public function limits(): HasMany
    {
        return $this->hasMany(QuotaTierLimit::class);
    }

    /** @return BelongsTo<QuotaTier, $this> */
    public function upgradesTo(): BelongsTo
    {
        return $this->belongsTo(QuotaTier::class, 'upgrades_to_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'sort' => 'integer'];
    }
}
