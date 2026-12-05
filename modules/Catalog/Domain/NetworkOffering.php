<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Modules\Billing\Application\PriceReference;

/**
 * A network offering (CloudStack): the services a network's virtual router provides, and the CloudBill price a network
 * of it is sold at (hourly usage price and/or a fixed-term offering, like sizes).
 *
 * @property string $id
 * @property 'isolated'|'l2'|'shared'|'vpc' $kind isolated (own router), L2 (no router), shared (staff's network in the cloud, free to join) or VPC
 * @property string|null $provider_offering_id former global offering (kept for history); the offering per region is a ProductOffering
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property list<string> $services
 * @property bool $egress_default_allow
 * @property bool $is_enabled
 * @property bool $is_free not billed (no CloudBill offering)
 * @property int $sort
 * @property string|null $cloudbill_meter
 * @property CarbonImmutable|null $missing_at
 */
class NetworkOffering extends Model
{
    use HasUuids;
    use SoldInCloudBill;

    public const string ISOLATED = 'isolated';

    public const string VPC = 'vpc';

    public const string L2 = 'l2';

    /** Staff created it in the cloud for many customers; machines join it (free). */
    public const string SHARED = 'shared';

    /** @var array<string, string> the kinds as shown */
    public const array KINDS = ['isolated' => 'Isolated', 'l2' => 'L2', 'shared' => 'Shared', 'vpc' => 'VPC'];

    protected $table = 'catalog_network_offerings';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_free' => 'boolean', 'services' => 'array', 'egress_default_allow' => 'boolean', 'is_enabled' => 'boolean', 'missing_at' => 'immutable_datetime'];
    }

    /** @param  Builder<self>  $query */
    public function scopeOffered(Builder $query): void
    {
        $query->where('is_enabled', true)->whereNull('missing_at');
    }

    public function reference(BillingCycle $cycle): ?PriceReference
    {
        return $cycle->isHourly() ? $this->priceReference() : $this->termReference($cycle);
    }

    /** A shared network is free (the cloud's own), and so is a type staff made free; every other type is an offering. */
    public function isFree(): bool
    {
        return $this->kind === self::SHARED || $this->is_free;
    }

    public function published(): ?array
    {
        return $this->isFree() ? null : ['code' => "cloud.network.type.{$this->code}", 'service' => 'cloud.networking',
            'unit' => $this->kind === self::VPC ? 'VPC' : 'network', 'meter' => $this->kind === self::VPC ? 'network.vpc.hours' : 'network.network.hours'];
    }

    /**
     * Prices to try, in order, for a network billed with a resource on this cycle: its own rate; for a long term without
     * one (every 6 months…), monthly.
     *
     * @return list<PriceReference>
     */
    public function candidates(BillingCycle $cycle): array
    {
        return array_values(array_filter($cycle->isHourly() || $cycle->is(BillingCycle::MONTHLY) ? [$this->reference($cycle)] : [$this->reference($cycle), $this->reference(BillingCycle::monthly())]));
    }

    /** The network offering this type uses in a region (null: not available there; docs/ADMIN_PLAN.md S3e). */
    public function offeringIn(string $regionId): ?ProductOffering
    {
        return ProductOffering::for(ProductOffering::NETWORK_TYPE, $this->id, $regionId);
    }
}
