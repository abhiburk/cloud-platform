<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Billing\Application\PriceReference;

/**
 * A machine size (a provider compute offering) and the CloudBill price it is sold at.
 *
 * @property string $id
 * @property string|null $provider_offering_id former global offering (kept for history); the offering per region is a ProductOffering
 * @property string|null $tier_id the plan's category › tier
 * @property int|null $included_traffic_gb outbound traffic included per month (null: none)
 * @property string $code
 * @property string $name
 * @property int $cpu
 * @property int $memory_mb
 * @property int $disk_gb
 * @property bool $is_enabled
 * @property int $sort
 * @property string|null $cloudbill_offering
 * @property string|null $cloudbill_charge_type
 * @property string|null $cloudbill_meter
 * @property string|null $cloudbill_billing_cycle
 * @property string|null $price_unit
 * @property string|null $term_offering
 * @property CarbonImmutable|null $missing_at
 */
class Size extends Model
{
    use HasUuids;

    protected $table = 'catalog_sizes';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'cpu' => 'integer', 'memory_mb' => 'integer', 'disk_gb' => 'integer', 'missing_at' => 'immutable_datetime'];
    }

    /** @param  Builder<self>  $query */
    public function scopeOffered(Builder $query): void
    {
        $query->where('is_enabled', true)->whereNull('missing_at');
    }

    /** The price this size is sold at for a billing cycle: its hourly usage price, or its fixed-term offering per period. */
    public function reference(BillingCycle $cycle): ?PriceReference
    {
        if ($cycle === BillingCycle::Hourly) {
            return $this->priceReference();
        }

        return $this->term_offering === null ? null : new PriceReference($this->term_offering, 'recurring', null, $cycle->cloudBillCycle(), $cycle->unit());
    }

    public function priceReference(): ?PriceReference
    {
        return $this->cloudbill_offering === null || $this->cloudbill_charge_type === null || $this->price_unit === null ? null
            : new PriceReference($this->cloudbill_offering, $this->cloudbill_charge_type, $this->cloudbill_meter, $this->cloudbill_billing_cycle, $this->price_unit);
    }

    /** @return BelongsTo<PlanTier, $this> */
    public function tier(): BelongsTo
    {
        return $this->belongsTo(PlanTier::class);
    }

    /** The compute offering this plan uses in a region, or null when the plan is not available there. */
    public function offeringIn(string $regionId): ?ProductOffering
    {
        return ProductOffering::for(ProductOffering::PLAN, $this->id, $regionId);
    }
}
