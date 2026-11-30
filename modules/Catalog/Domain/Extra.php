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
 * @property string $name
 * @property string|null $description
 * @property bool $is_enabled
 * @property string|null $cloudbill_offering
 * @property string|null $cloudbill_charge_type
 * @property string|null $cloudbill_meter
 * @property string|null $cloudbill_billing_cycle
 * @property string|null $price_unit
 */
class Extra extends Model
{
    use HasUuids;

    public const string PUBLIC_IPV4 = 'public_ipv4';

    protected $table = 'catalog_extras';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_enabled' => 'boolean'];
    }

    public static function offered(string $code): ?self
    {
        return self::query()->where('code', $code)->where('is_enabled', true)->first();
    }

    public function priceReference(): ?PriceReference
    {
        return $this->cloudbill_offering === null || $this->cloudbill_charge_type === null || $this->price_unit === null ? null
            : new PriceReference($this->cloudbill_offering, $this->cloudbill_charge_type, $this->cloudbill_meter, $this->cloudbill_billing_cycle, $this->price_unit);
    }
}
