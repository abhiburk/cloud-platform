<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A tier inside a plan category (Regular, Premium AMD, Premium Intel…).
 *
 * @property string $id
 * @property string $category_id
 * @property-read PlanCategory $category
 * @property string $name
 * @property string|null $description
 * @property int $sort
 */
final class PlanTier extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return BelongsTo<PlanCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(PlanCategory::class);
    }

    public function label(): string
    {
        return $this->category->name.' › '.$this->name;
    }
}
