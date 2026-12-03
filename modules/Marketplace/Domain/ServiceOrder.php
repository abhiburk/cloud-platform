<?php

declare(strict_types=1);

namespace Modules\Marketplace\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Domain\Extra;

/**
 * An order for a one-time service (docs/ADDONS.md §3).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $extra_id
 * @property string $name
 * @property int $quantity
 * @property string|null $details what the customer needs
 * @property 'requested'|'done'|'cancelled' $status
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string} $price_reference
 * @property string|null $note staff's note to the customer
 * @property string|null $requested_by
 * @property string|null $done_by
 * @property CarbonImmutable|null $done_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $charged_at
 * @property string|null $cloudbill_charge_id
 * @property CarbonImmutable $created_at
 * @property-read Extra $extra
 */
class ServiceOrder extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'price_reference' => 'array', 'done_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime',
            'charged_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Extra, $this> */
    public function extra(): BelongsTo
    {
        return $this->belongsTo(Extra::class);
    }
}
