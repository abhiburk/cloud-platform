<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of compute plans customers pick first (General purpose, CPU-optimised…; docs/ADMIN_PLAN.md S3a).
 *
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property int $sort
 */
final class PlanCategory extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return HasMany<PlanTier, $this> */
    public function tiers(): HasMany
    {
        return $this->hasMany(PlanTier::class, 'category_id')->orderBy('sort');
    }
}
