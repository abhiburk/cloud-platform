<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\CloudBill\CloudBillException;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Size;
use Throwable;

/**
 * Publishes the platform's catalog to CloudBill (CloudBill ADR-0064; docs/CATALOG_PUBLISHING.md): its services and
 * meters once, then one offering per product (code, name, service, the unit and meter the platform measures it in;
 * nothing about prices or billing cycles, which staff set in CloudBill). Idempotent: an unchanged product isn't sent
 * again (fingerprint), a changed one updates its offering, a removed one makes it inactive (never deleted). Run after a
 * product is saved, every few minutes (platform:catalog:publish, which retries failures) and from the admin.
 */
final readonly class CatalogPublisher
{
    /**
     * The platform's own CloudBill services, by code: its own (`cloud.*`), never ones staff made by hand (those may
     * require attributes the platform doesn't send). Resource types move onto them when the platform bills by these
     * offerings (docs/CATALOG_PUBLISHING.md step 5).
     */
    public const array SERVICES = ['cloud.compute' => 'Compute', 'cloud.storage' => 'Storage', 'cloud.networking' => 'Networking', 'cloud.licences' => 'Licences', 'cloud.addons' => 'Add-ons and services'];

    /** Meters the platform reports, by code: [name, unit, aggregation, resource type or null]. Duration meters count hours. */
    public const array METERS = [
        'compute.instance.hours' => ['Machine hours', 'hour', 'duration', 'compute.instance'],
        'storage.volume.hours' => ['Volume GB-hours', 'hour', 'duration', 'storage.volume'],
        'storage.snapshot.hours' => ['Snapshot GB-hours', 'hour', 'duration', 'storage.snapshot'],
        'storage.backup.hours' => ['Backup GB-hours', 'hour', 'duration', 'storage.backup'],
        'storage.image.hours' => ['Template and ISO GB-hours', 'hour', 'duration', 'storage.image'],
        'license.os.hours' => ['Licence hours', 'hour', 'duration', 'license.os'],
        'network.ip_address.hours' => ['Public IP hours', 'hour', 'duration', 'network.ip_address'],
        'network.network.hours' => ['Network hours', 'hour', 'duration', 'network.network'],
        'network.vpc.hours' => ['VPC hours', 'hour', 'duration', 'network.vpc'],
        'network.load_balancer.hours' => ['Load balancer hours', 'hour', 'duration', 'network.load_balancer'],
        'network.vpn_connection.hours' => ['VPN connection hours', 'hour', 'duration', 'network.vpn_connection'],
        'network.bandwidth.gb' => ['Outbound traffic', 'gb', 'sum', null],
    ];

    public function __construct(private CloudBillClient $cloudBill) {}

    /**
     * Every product the platform sells, as the offering it is in CloudBill (hidden products too, so staff can price
     * them before offering them). Codes start with `cloud.`: the platform's own, never colliding with offerings staff
     * made by hand.
     *
     * @return list<array{product_type: string, product_id: string, code: string, name: string, service: string, unit: string, meter: ?string}>
     */
    public function specs(): array
    {
        $specs = [];
        foreach (Size::query()->orderBy('code')->get() as $size) {
            $specs[] = self::spec('size', $size->id, "cloud.compute.plan.{$size->code}", $size->name, 'cloud.compute', 'machine', 'compute.instance.hours');
        }
        foreach (Extra::query()->orderBy('code')->get() as $e) {
            $per = match ($e->quantity_basis) {
                'gb' => 'GB', 'vcpu' => 'vCPU', default => 'machine'
            };
            $spec = match ($e->kind) {
                Extra::VOLUME => self::spec('extra', $e->id, "cloud.storage.class.{$e->code}", $e->name, 'cloud.storage', 'GB', 'storage.volume.hours'),
                'snapshot' => self::spec('extra', $e->id, 'cloud.storage.snapshot', $e->name, 'cloud.storage', 'GB', 'storage.snapshot.hours'),
                Extra::BACKUP_PLAN => self::spec('extra', $e->id, "cloud.storage.backup.{$e->code}", $e->name, 'cloud.storage', 'GB', 'storage.backup.hours'),
                'image_storage' => self::spec('extra', $e->id, 'cloud.storage.image', $e->name, 'cloud.storage', 'GB', 'storage.image.hours'),
                Extra::PUBLIC_IPV4 => self::spec('extra', $e->id, 'cloud.network.ipv4', $e->name, 'cloud.networking', 'address', 'network.ip_address.hours'),
                'licence' => self::spec('extra', $e->id, 'cloud.licence.'.Str::after($e->code, 'licence_'), $e->name, 'cloud.licences', $per, 'license.os.hours'),
                Extra::ADDON => self::spec('extra', $e->id, "cloud.addon.{$e->code}", $e->name, 'cloud.addons', $per, null),
                Extra::SERVICE, Extra::ONE_TIME => self::spec('extra', $e->id, "cloud.service.{$e->code}", $e->name, 'cloud.addons', 'account', null),
                Extra::CLOUD_UNIT => match ($e->cloudbill_meter) {
                    'network.load_balancer.hours' => self::spec('extra', $e->id, 'cloud.network.load_balancer', $e->name, 'cloud.networking', 'load balancer', 'network.load_balancer.hours'),
                    'network.vpn_connection.hours' => self::spec('extra', $e->id, 'cloud.network.vpn', $e->name, 'cloud.networking', 'connection', 'network.vpn_connection.hours'),
                    'network.bandwidth.gb' => self::spec('extra', $e->id, 'cloud.network.bandwidth', $e->name, 'cloud.networking', 'GB', 'network.bandwidth.gb'),
                    default => null,
                },
                default => null,
            };
            if ($spec !== null) {
                $specs[] = $spec;
            }
        }
        foreach (NetworkOffering::query()->where('kind', '!=', NetworkOffering::SHARED)->orderBy('code')->get() as $type) {
            $specs[] = self::spec('network_type', $type->id, "cloud.network.type.{$type->code}", $type->name, 'cloud.networking', $type->kind === NetworkOffering::VPC ? 'VPC' : 'network',
                $type->kind === NetworkOffering::VPC ? 'network.vpc.hours' : 'network.network.hours');
        }

        return $specs;
    }

    /**
     * Publishes what changed (or everything, `$force`): services and meters first, then the offerings; offerings of
     * products gone are made inactive. Never throws: each offering's failure is recorded and retried next time.
     *
     * @return array{published: int, unchanged: int, retired: int, failed: int}
     */
    public function publishAll(bool $force = false): array
    {
        $result = ['published' => 0, 'unchanged' => 0, 'retired' => 0, 'failed' => 0];
        try {
            $this->ensureServicesAndMeters();
        } catch (Throwable $exception) {
            report($exception);
            $result['failed'] = count($this->specs());

            return $result;
        }
        $specs = $this->specs();
        foreach ($specs as $spec) {
            $row = DB::table('catalog_publications')->where('offering_code', $spec['code'])->first();
            $fingerprint = hash('sha256', json_encode($spec, JSON_THROW_ON_ERROR));
            if (! $force && $row !== null && $row->fingerprint === $fingerprint && $row->published_at !== null && $row->retired_at === null) {
                $result['unchanged']++;

                continue;
            }
            try {
                $this->publish($spec);
                DB::table('catalog_publications')->updateOrInsert(['offering_code' => $spec['code']], ['id' => $row->id ?? (string) Str::uuid7(), 'product_type' => $spec['product_type'],
                    'product_id' => $spec['product_id'], 'fingerprint' => $fingerprint, 'published_at' => now(), 'retired_at' => null, 'failure_message' => null,
                    'created_at' => $row->created_at ?? now(), 'updated_at' => now()]);
                $result['published']++;
            } catch (Throwable $exception) {
                report($exception);
                DB::table('catalog_publications')->updateOrInsert(['offering_code' => $spec['code']], ['id' => $row->id ?? (string) Str::uuid7(), 'product_type' => $spec['product_type'],
                    'product_id' => $spec['product_id'], 'fingerprint' => null, 'failure_message' => mb_substr($exception->getMessage(), 0, 500),
                    'created_at' => $row->created_at ?? now(), 'updated_at' => now()]);
                $result['failed']++;
            }
        }
        // Products no longer sold here: their offering stays in CloudBill (bills keep it), inactive.
        $codes = array_column($specs, 'code');
        foreach (DB::table('catalog_publications')->whereNull('retired_at')->whereNotIn('offering_code', $codes === [] ? [''] : $codes)->get() as $gone) {
            try {
                $this->cloudBill->patch("catalog/offerings/{$gone->offering_code}", ['status' => 'inactive']);
                DB::table('catalog_publications')->where('id', $gone->id)->update(['retired_at' => now(), 'failure_message' => null, 'updated_at' => now()]);
                $result['retired']++;
            } catch (Throwable $exception) {
                report($exception);
                $result['failed']++;
            }
        }

        return $result;
    }

    /** What CloudBill has for a product: published (and when), failed (why), or not yet. */
    public static function statusOf(string $productType, string $productId): ?object
    {
        return DB::table('catalog_publications')->where('product_type', $productType)->where('product_id', $productId)->whereNull('retired_at')->first();
    }

    /** @param  array{product_type: string, product_id: string, code: string, name: string, service: string, unit: string, meter: ?string}  $spec */
    private function publish(array $spec): void
    {
        $current = $this->offering($spec['code']);
        if ($current === null) {
            $this->cloudBill->post('catalog/offerings', ['code' => $spec['code'], 'service' => $spec['service'], 'name' => $spec['name'], 'unit_label' => $spec['unit'],
                'meter' => $spec['meter'], 'publish' => true], "offering-{$spec['code']}");

            return;
        }
        $this->cloudBill->patch("catalog/offerings/{$spec['code']}", ['unit_label' => $spec['unit'], 'meter' => $spec['meter'], 'status' => 'active']);
        if (($current['name'] ?? null) !== $spec['name']) {   // its name lives in a version: a new one with the new name
            $draft = $this->cloudBill->post("catalog/offerings/{$spec['code']}/versions", ['name' => $spec['name']], 'offering-'.$spec['code'].'-'.hash('crc32b', $spec['name']));
            $number = (int) ($draft['data']['version_number'] ?? 0);
            if ($number > 0) {
                $this->cloudBill->post("catalog/offerings/{$spec['code']}/versions/{$number}/publish");
            }
        }
    }

    private function ensureServicesAndMeters(): void
    {
        foreach (self::SERVICES as $code => $name) {
            if ($this->exists("catalog/services/{$code}") === false) {
                $this->cloudBill->post('catalog/services', ['code' => $code, 'name' => $name], "service-{$code}");
            }
        }
        foreach (self::METERS as $code => [$name, $unit, $aggregation, $resourceType]) {
            if ($this->exists("catalog/meters/{$code}") === false) {
                $this->cloudBill->post('catalog/meters', array_filter(['code' => $code, 'name' => $name, 'unit' => $unit, 'aggregation' => $aggregation, 'resource_type' => $resourceType,
                    'time_unit' => $aggregation === 'duration' ? 'hour' : null, 'time_rounding' => $aggregation === 'duration' ? 'up_to_hour' : null,
                    'allow_corrections' => $aggregation !== 'duration'], static fn (mixed $v): bool => $v !== null), "meter-{$code}");
            }
        }
    }

    /** @return array<string, mixed>|null the offering CloudBill has (null: none) */
    private function offering(string $code): ?array
    {
        try {
            $data = $this->cloudBill->get("catalog/offerings/{$code}")['data'] ?? null;

            return is_array($data) ? $data : null;
        } catch (CloudBillException $exception) {
            if ($exception->status === 404) {
                return null;
            }
            throw $exception;
        }
    }

    private function exists(string $path): bool
    {
        try {
            $this->cloudBill->get($path);

            return true;
        } catch (CloudBillException $exception) {
            if ($exception->status === 404) {
                return false;
            }
            throw $exception;
        }
    }

    /** @return array{product_type: string, product_id: string, code: string, name: string, service: string, unit: string, meter: ?string} */
    private static function spec(string $type, string $id, string $code, string $name, string $service, string $unit, ?string $meter): array
    {
        return ['product_type' => $type, 'product_id' => $id, 'code' => $code, 'name' => $name, 'service' => $service, 'unit' => $unit, 'meter' => $meter];
    }
}
