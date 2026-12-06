<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\PriceReference;

/**
 * An option billed on its own next to a machine (code `public_ipv4` today).
 *
 * @property string $id
 * @property string $code
 * @property string $kind
 * @property string $quantity_basis
 * @property string $name
 * @property string|null $description
 * @property bool $is_enabled
 * @property string|null $cloudbill_meter
 * @property 'automatic'|'staff' $delivery an add-on: works at once, or staff set it up first (docs/ADDONS.md)
 * @property 'linux'|'windows'|null $os_family an add-on only for machines of this OS family
 * @property string|null $details
 * @property int $sort
 * @property string|null $service_group account services that replace each other (support plans)
 */
class Extra extends Model
{
    use HasUuids;
    use SoldInCloudBill;

    public const string PUBLIC_IPV4 = 'public_ipv4';

    /** A storage class (SSD, HDD…): volumes and boot disks, per GB (docs/ADMIN_PLAN.md S3b). */
    public const string VOLUME = 'volume';

    /** A backup plan (daily, weekly…): machine backups, per GB (docs/ADMIN_PLAN.md S3d). */
    public const string BACKUP_PLAN = 'backup_plan';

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
        $term = fn (BillingCycle $c): ?PriceReference => $this->termReference($c);
        // Hourly: the hourly price, else monthly. Monthly: monthly, else hourly. A longer term (yearly, 6 months…): its
        // own rate, else monthly (e.g. an IPv4 without a yearly price stays monthly on a yearly machine).
        $order = match (true) {
            $cycle->isHourly() => [$this->priceReference(), $term(BillingCycle::monthly())],
            $cycle->is(BillingCycle::MONTHLY) => [$term(BillingCycle::monthly()), $this->priceReference()],
            default => [$term($cycle), $term(BillingCycle::monthly())],
        };

        return array_values(array_map(static fn (PriceReference $r): PriceReference => $r->times($quantity), array_filter($order)));
    }

    /**
     * Its offering in CloudBill. A cloud unit's meter is what the platform measures for it (`cloudbill_meter`); the known
     * ones keep their own code. An add-on is billed hourly on `service.addon.hours` (the add-on resource's hours).
     */
    public function published(): ?array
    {
        $per = match ($this->quantity_basis) {
            'gb' => 'GB', 'vcpu' => 'vCPU', default => 'machine'
        };
        $spec = static fn (string $code, string $service, string $unit, ?string $meter): array => ['code' => $code, 'service' => $service, 'unit' => $unit, 'meter' => $meter];

        return match ($this->kind) {
            self::VOLUME => $spec("cloud.storage.class.{$this->code}", 'cloud.storage', 'GB', 'storage.volume.hours'),
            'snapshot' => $spec('cloud.storage.snapshot', 'cloud.storage', 'GB', 'storage.snapshot.hours'),
            self::BACKUP_PLAN => $spec("cloud.storage.backup.{$this->code}", 'cloud.storage', 'GB', 'storage.backup.hours'),
            'image_storage' => $spec('cloud.storage.image', 'cloud.storage', 'GB', 'storage.image.hours'),
            self::PUBLIC_IPV4 => $spec('cloud.network.ipv4', 'cloud.networking', 'address', 'network.ip_address.hours'),
            'licence' => $spec('cloud.licence.'.Str::after($this->code, 'licence_'), 'cloud.licences', $per, 'license.os.hours'),
            self::ADDON => $spec("cloud.addon.{$this->code}", 'cloud.addons', $per, 'service.addon.hours'),
            self::SERVICE, self::ONE_TIME => $spec("cloud.service.{$this->code}", 'cloud.addons', $this->kind === self::ONE_TIME ? 'order' : 'account', null),
            self::CLOUD_UNIT => match ($this->cloudbill_meter) {
                null => null,
                'network.load_balancer.hours' => $spec('cloud.network.load_balancer', 'cloud.networking', 'load balancer', $this->cloudbill_meter),
                'network.vpn_connection.hours' => $spec('cloud.network.vpn', 'cloud.networking', 'connection', $this->cloudbill_meter),
                'network.bandwidth.gb' => $spec('cloud.network.bandwidth', 'cloud.networking', 'GB', $this->cloudbill_meter),
                'kubernetes.cluster.hours' => $spec('cloud.kubernetes.cluster', 'cloud.containers', 'cluster', $this->cloudbill_meter),
                'storage.object.gb_hours' => $spec('cloud.storage.object', 'cloud.storage', 'GB', $this->cloudbill_meter),
                default => $spec("cloud.unit.{$this->code}", 'cloud.networking', 'unit', $this->cloudbill_meter),
            },
            default => null,
        };
    }

    /** A storage class's disk offering in a region (null: the class is not available there). */
    public function offeringIn(string $regionId): ?ProductOffering
    {
        return ProductOffering::for(ProductOffering::STORAGE_CLASS, $this->id, $regionId);
    }

    /**
     * The storage class a customer asked for, or the region's first one: offered and mapped in the region.
     *
     * @throws ValidationException
     */
    public static function storageClass(?string $id, string $regionId, string $field = 'storage_class_id'): self
    {
        $class = self::query()->where('kind', self::VOLUME)->where('is_enabled', true)
            ->whereIn('id', ProductOffering::query()->where('product_type', ProductOffering::STORAGE_CLASS)->where('region_id', $regionId)->select('product_id'))
            ->when($id !== null, fn ($q) => $q->whereKey($id))->orderBy('sort')->orderBy('name')->first();

        return $class ?? throw ValidationException::withMessages([$field => $id === null ? 'Disks are not offered in this region.' : 'This storage plan is not offered in this region.']);
    }
}
