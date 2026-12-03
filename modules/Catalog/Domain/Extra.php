<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Modules\Billing\Application\PriceReference;

/**
 * An option billed on its own next to a machine (code `public_ipv4` today).
 *
 * @property string $id
 * @property string $code
 * @property string $kind
 * @property string|null $term_offering
 * @property string $quantity_basis
 * @property string $name
 * @property string|null $description
 * @property bool $is_enabled
 * @property string|null $cloudbill_offering
 * @property string|null $cloudbill_charge_type
 * @property string|null $cloudbill_meter
 * @property string|null $cloudbill_billing_cycle
 * @property string|null $price_unit
 * @property 'automatic'|'staff' $delivery an add-on: works at once, or staff set it up first (docs/ADDONS.md)
 * @property 'linux'|'windows'|null $os_family an add-on only for machines of this OS family
 * @property string|null $details
 * @property int $sort
 * @property string|null $service_group account services that replace each other (support plans)
 */
class Extra extends Model
{
    use HasUuids;

    public const string PUBLIC_IPV4 = 'public_ipv4';

    public const string ADDON = 'addon';

    public const string SERVICE = 'service';

    public const string ONE_TIME = 'one_time';

    /** A price for a billable unit of a cloud service (load balancer per hour, backup per GB…; docs/ADMIN_PLAN.md §3a). */
    public const string CLOUD_UNIT = 'cloud_unit';

    protected $table = 'catalog_extras';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'sort' => 'integer'];
    }

    public static function offered(string $code): ?self
    {
        return self::query()->where('code', $code)->where('is_enabled', true)->first();
    }

    /**
     * The prices this option could be billed at for a machine's cycle, best first, at its quantity (1, the vCPUs of a
     * per-vCPU licence, or the GB of a volume). The option follows the machine (hourly → its hourly price; monthly / yearly → its fixed-term
     * offering at that cycle) and falls back when that has no price: a yearly machine's option to the monthly term, an
     * hourly machine's option without an hourly price to the monthly term (prorated).
     *
     * @return list<PriceReference>
     */
    public function candidates(BillingCycle $cycle, int $units): array
    {
        // $units: the machine's vCPUs for a per-vCPU option, the volume's GB for a per-GB one; a per-machine option is 1.
        $quantity = in_array($this->quantity_basis, ['vcpu', 'gb'], true) ? max(1, $units) : 1;
        $term = fn (BillingCycle $c): ?PriceReference => $this->term_offering === null ? null : new PriceReference($this->term_offering, 'recurring', null, $c->cloudBillCycle(), $c->unit());
        $order = match ($cycle) {
            BillingCycle::Hourly => [$this->priceReference(), $term(BillingCycle::Monthly)],
            BillingCycle::Monthly => [$term(BillingCycle::Monthly), $this->priceReference()],
            BillingCycle::Annual => [$term(BillingCycle::Annual), $term(BillingCycle::Monthly)],
        };

        return array_values(array_map(static fn (PriceReference $r): PriceReference => $r->times($quantity), array_filter($order)));
    }

    public function priceReference(): ?PriceReference
    {
        return $this->cloudbill_offering === null || $this->cloudbill_charge_type === null || $this->price_unit === null ? null
            : new PriceReference($this->cloudbill_offering, $this->cloudbill_charge_type, $this->cloudbill_meter, $this->cloudbill_billing_cycle, $this->price_unit);
    }
}
