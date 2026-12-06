<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Billing\Application\BillableResources;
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
    public const array SERVICES = ['cloud.compute' => 'Compute', 'cloud.storage' => 'Storage', 'cloud.networking' => 'Networking', 'cloud.licences' => 'Licences', 'cloud.addons' => 'Add-ons and services', 'cloud.containers' => 'Containers'];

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
        'storage.object.gb_hours' => ['Object storage GB-hours', 'gb_hour', 'sum', null],   // summed meters name no resource type (CloudBill)
        'service.addon.hours' => ['Add-on hours', 'hour', 'duration', 'service.addon'],
        'compute.memory.hours' => ['Memory GB-hours', 'hour', 'duration', 'compute.memory'],
        'kubernetes.cluster.hours' => ['Kubernetes cluster hours', 'hour', 'duration', 'kubernetes.cluster'],
    ];

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string|null}> the meters, typed loosely (static analysis) */
    private static function meters(): array
    {
        return self::METERS;
    }

    /** Checked once a day per set of types, services and meters: one added in a release is created on the next run. */
    private static function ensuredKey(): string
    {
        return 'catalog.publisher.ensured.'.hash('crc32b', (string) json_encode([BillableResources::TYPES, self::SERVICES, self::METERS]));
    }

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
        foreach ([['size', Size::query()], ['extra', Extra::query()], ['network_type', NetworkOffering::query()]] as [$type, $query]) {
            foreach ($query->orderBy('code')->get() as $product) {
                foreach ($product->publishedParts() as $p) {   // a custom compute plan: two
                    if (! isset($specs[$p['code']])) {   // two traffic directions may share one offering
                        $specs[$p['code']] = ['product_type' => $type, 'product_id' => (string) $product->id, 'code' => $p['code'], 'name' => $p['name'] ?? (string) $product->name,
                            'service' => $p['service'], 'unit' => $p['unit'], 'meter' => $p['meter']];
                    }
                }
            }
        }

        return array_values($specs);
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
        if (! $this->cloudBill->isConfigured()) {
            return $result;   // no CloudBill (a test, a fresh install): nothing to publish to
        }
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
        // Its name lives in its current version: a new version with the new name (keyed by the version it follows, so a
        // name used before is a new request, not a replay).
        $version = is_array($current['current_version'] ?? null) ? $current['current_version'] : [];
        if (($version['name'] ?? null) !== $spec['name']) {
            $after = (int) ($version['version_number'] ?? 0);
            $draft = $this->cloudBill->post("catalog/offerings/{$spec['code']}/versions", ['name' => $spec['name']], "offering-{$spec['code']}-after-{$after}-".hash('crc32b', $spec['name']));
            $number = (int) ($draft['data']['version_number'] ?? 0);
            if ($number > 0) {
                $this->cloudBill->post("catalog/offerings/{$spec['code']}/versions/{$number}/publish");
            }
        }
    }

    /** The platform's resource types, services and meters in CloudBill (created when missing; checked once a day). */
    public function ensureServicesAndMeters(): void
    {
        if (Cache::get(self::ensuredKey()) === true) {
            return;
        }
        foreach (BillableResources::TYPES as $type => [$name]) {
            $this->cloudBill->put("resource-types/{$type}", ['name' => $name]);   // meters name them
        }
        foreach (self::SERVICES as $code => $name) {
            if ($this->exists("catalog/services/{$code}") === false) {
                $this->cloudBill->post('catalog/services', ['code' => $code, 'name' => $name], "service-{$code}");
            }
        }
        foreach (self::meters() as $code => [$name, $unit, $aggregation, $resourceType]) {
            if ($this->exists("catalog/meters/{$code}") === false) {
                $body = array_filter(['code' => $code, 'name' => $name, 'unit' => $unit, 'aggregation' => $aggregation, 'resource_type' => $resourceType,
                    'time_unit' => $aggregation === 'duration' ? 'hour' : null, 'time_rounding' => $aggregation === 'duration' ? 'up_to_hour' : null,
                    'allow_corrections' => $aggregation !== 'duration'], static fn (mixed $v): bool => $v !== null);
                // The key names this exact definition: a corrected one (after CloudBill refused it) is a new request, not a reuse.
                $this->cloudBill->post('catalog/meters', $body, "meter-{$code}-".hash('crc32b', (string) json_encode($body)));
            }
        }
        Cache::put(self::ensuredKey(), true, now()->addDay());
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
}
