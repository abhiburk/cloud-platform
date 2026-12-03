<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Domain\Extra;

/**
 * An add-on on a machine (docs/ADDONS.md).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $machine_id
 * @property string $extra_id
 * @property string $name
 * @property 'pending'|'active'|'removed'|'cancelled' $status
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string} $price_reference
 * @property array{event_id: string, at: string, price_reference: array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}}|null $pending_change
 * @property string|null $note
 * @property string|null $requested_by
 * @property string|null $delivered_by the staff member who set it up
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 * @property-read Machine $machine
 * @property-read Extra $extra
 */
class MachineAddon extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['price_reference' => 'array', 'pending_change' => 'array', 'delivered_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime',
            'billed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<Extra, $this> */
    public function extra(): BelongsTo
    {
        return $this->belongsTo(Extra::class);
    }
}
