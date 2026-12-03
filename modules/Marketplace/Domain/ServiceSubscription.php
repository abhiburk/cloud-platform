<?php

declare(strict_types=1);

namespace Modules\Marketplace\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Domain\Extra;

/**
 * An organization's account service (docs/ADDONS.md §2).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $extra_id
 * @property string $name
 * @property string|null $service_group
 * @property 'pending'|'active'|'ended'|'cancelled' $status
 * @property 'monthly'|'annual' $billing_cycle
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string} $price_reference
 * @property string|null $note
 * @property string|null $requested_by
 * @property string|null $delivered_by the staff member who set it up
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 * @property-read Extra $extra
 */
class ServiceSubscription extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['price_reference' => 'array', 'delivered_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime',
            'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Extra, $this> */
    public function extra(): BelongsTo
    {
        return $this->belongsTo(Extra::class);
    }
}
