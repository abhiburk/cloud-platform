<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One billable unit of a cloud service (e.g. public IPs per address per hour): free, or billed at the CloudBill price of a
 * priced item in Options and licences (`extra_id`), so a price lives in one place.
 *
 * @property string $id
 * @property string $service_key
 * @property string $unit
 * @property string|null $extra_id null: free
 * @property-read Extra|null $extra
 */
final class CloudServiceCharge extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return BelongsTo<Extra, $this> */
    public function extra(): BelongsTo
    {
        return $this->belongsTo(Extra::class);
    }

    public function isFree(): bool
    {
        return $this->extra_id === null;
    }
}
