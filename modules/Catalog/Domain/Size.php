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
 * @property string|null $cloudbill_meter
 * @property CarbonImmutable|null $missing_at
 * @property bool $is_custom customers choose vCPU and memory within the limits below (docs/CUSTOM_COMPUTE.md)
 * @property int|null $min_cpu
 * @property int|null $max_cpu
 * @property int|null $min_memory_gb
 * @property int|null $max_memory_gb
 * @property int|null $min_memory_per_cpu_gb
 * @property int|null $max_memory_per_cpu_gb
 */
class Size extends Model
{
    use HasUuids;
    use SoldInCloudBill;

    protected $table = 'catalog_sizes';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'is_custom' => 'boolean', 'min_cpu' => 'integer', 'max_cpu' => 'integer', 'min_memory_gb' => 'integer', 'max_memory_gb' => 'integer',
            'min_memory_per_cpu_gb' => 'integer', 'max_memory_per_cpu_gb' => 'integer', 'cpu' => 'integer', 'memory_mb' => 'integer', 'disk_gb' => 'integer', 'missing_at' => 'immutable_datetime'];
    }

    /** @param  Builder<self>  $query */
    public function scopeOffered(Builder $query): void
    {
        $query->where('is_enabled', true)->whereNull('missing_at');
    }

    /** The price this size is sold at for a billing cycle: its hourly usage price, or its fixed-term price per period. */
    public function reference(BillingCycle $cycle): ?PriceReference
    {
        return $cycle->isHourly() ? $this->priceReference() : $this->termReference($cycle);
    }

    /** A fixed plan: per machine. A custom plan: its vCPU part (the machine, quantity = its vCPUs). */
    public function published(): ?array
    {
        return $this->is_custom
            ? ['code' => "cloud.compute.plan.{$this->code}.vcpu", 'service' => 'cloud.compute', 'unit' => 'vCPU', 'meter' => 'compute.instance.hours', 'name' => "{$this->name}, per vCPU"]
            : ['code' => "cloud.compute.plan.{$this->code}", 'service' => 'cloud.compute', 'unit' => 'machine', 'meter' => 'compute.instance.hours'];
    }

    /** @return list<array{code: string, service: string, unit: string, meter: ?string, name?: string}> */
    public function publishedParts(): array
    {
        $own = ['code' => "cloud.compute.plan.{$this->code}", 'service' => 'cloud.compute', 'unit' => 'machine', 'meter' => 'compute.instance.hours'];

        return $this->is_custom ? [['code' => "cloud.compute.plan.{$this->code}.vcpu", 'service' => 'cloud.compute', 'unit' => 'vCPU', 'meter' => 'compute.instance.hours', 'name' => "{$this->name}, per vCPU"],
            self::memoryPart($this)] : [$own];
    }

    /** A custom plan's memory part: billed as the machine's memory (compute.memory), quantity = GB. */
    public function memoryReference(BillingCycle $cycle): ?PriceReference
    {
        if (! $this->is_custom) {
            return null;
        }
        $code = self::memoryPart($this)['code'];

        return $cycle->isHourly() ? new PriceReference($code, 'usage', 'compute.memory.hours', null, 'hour')
            : new PriceReference($code, 'recurring', null, $cycle->cloudBillCycle(), $cycle->unit());
    }

    /** Why a customer's choice doesn't fit this custom plan (null: it fits). */
    public function customProblem(int $cpu, int $memoryGb): ?string
    {
        return match (true) {
            $cpu < (int) $this->min_cpu || $cpu > (int) $this->max_cpu => "Choose {$this->min_cpu} to {$this->max_cpu} vCPU.",
            $memoryGb < (int) $this->min_memory_gb || $memoryGb > (int) $this->max_memory_gb => "Choose {$this->min_memory_gb} to {$this->max_memory_gb} GB of memory.",
            $memoryGb < $cpu * (int) $this->min_memory_per_cpu_gb || $memoryGb > $cpu * (int) $this->max_memory_per_cpu_gb => "Choose {$this->min_memory_per_cpu_gb} to {$this->max_memory_per_cpu_gb} GB of memory per vCPU.",
            default => null,
        };
    }

    /** @return array{code: string, service: string, unit: string, meter: string, name: string} */
    private static function memoryPart(self $plan): array
    {
        return ['code' => "cloud.compute.plan.{$plan->code}.memory", 'service' => 'cloud.compute', 'unit' => 'GB memory', 'meter' => 'compute.memory.hours', 'name' => "{$plan->name}, per GB of memory"];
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
