<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Application;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Infrastructure\CloudStack\CloudStackClient;
use Modules\Infrastructure\CloudStack\CloudStackCloud;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use RuntimeException;
use Throwable;

/**
 * Which connection runs what (docs/ADMIN_PLAN.md §3): the connector for a connection, or for a region; its health
 * check (reachable, and its parent domain exists); its live inventory, cached a few minutes.
 */
final class Connections
{
    private const int INVENTORY_SECONDS = 300;

    /** @var array<string, CloudProvider> */
    private array $connectors = [];

    public function __construct(private readonly Container $app, private readonly Cache $cache) {}

    public function for(Connection $connection): CloudProvider
    {
        return $this->connectors[$connection->id] ??= match (true) {
            $connection->simulated && $connection->provider->code === 'cloudstack' => $this->app->make(SimulatedCloudStack::class),
            $connection->provider->code === 'cloudstack' => new CloudStackCloud(
                new CloudStackClient($this->app->make(Http::class), (string) $connection->endpoint, (string) ($connection->credentials['api_key'] ?? ''),
                    (string) ($connection->credentials['secret_key'] ?? ''), (int) $connection->setting('api_timeout')),
                (string) $connection->parent_domain_id,
                collect($connection->provider->definition()->settings)->mapWithKeys(fn ($s): array => [$s->key => $connection->setting($s->key)])->all(),
            ),
            default => throw new RuntimeException($connection->provider->name.' has no connector in this release yet.'),
        };
    }

    /** The connector serving a service in a region: the region's own, or (standalone services) the one chosen for it. */
    public function forRegion(string $regionId, string $service = 'virtual_machines'): CloudProvider
    {
        // shortcut: reads the catalog tables directly; move behind a Catalog contract if they leave this database.
        $own = DB::table('region_services')->where('region_id', $regionId)->where('service_key', $service)->value('connection_id');
        $id = is_string($own) ? $own : DB::table('catalog_regions')->where('id', $regionId)->value('connection_id');
        $connection = is_string($id) ? Connection::query()->with('provider')->whereKey($id)->first() : null;

        return $this->for($connection ?? throw new RuntimeException("Region {$regionId} has no connection."));
    }

    /**
     * The connector serving a service in a region, acting for an organization: what it creates belongs to the
     * organization's own account in that cloud (made on first use; docs/NETWORKING.md, accounts).
     */
    public function forOrganization(string $regionId, string $service, string $organizationId): CloudProvider
    {
        $own = DB::table('region_services')->where('region_id', $regionId)->where('service_key', $service)->value('connection_id');
        $connectionId = is_string($own) ? $own : (string) DB::table('catalog_regions')->where('id', $regionId)->value('connection_id');
        $cloud = $this->forRegion($regionId, $service);
        $account = DB::table('cloud_accounts')->where('organization_id', $organizationId)->where('connection_id', $connectionId)->value('provider_account');
        if (! is_string($account)) {
            // No personal details: the account is named after the organization's id.
            $account = $cloud->ensureAccount('org-'.str_replace('-', '', substr($organizationId, -12)));
            DB::table('cloud_accounts')->insertOrIgnore(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'connection_id' => $connectionId,
                'provider_account' => $account, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $cloud->forAccount($account);
    }

    /**
     * The cloud acting for the account that owns a parent resource: the organization's own, or (null: a parent made
     * before per-organization accounts) the connection's, so the child lands where CloudStack allows it.
     */
    public function forOwner(string $regionId, string $service, string $organizationId, ?string $account): CloudProvider
    {
        return $account === null ? $this->forRegion($regionId, $service) : $this->forOrganization($regionId, $service, $organizationId);
    }

    /** The organization's account name in the cloud serving a service in a region (null before its first resource there). */
    public function accountOf(string $regionId, string $service, string $organizationId): ?string
    {
        $own = DB::table('region_services')->where('region_id', $regionId)->where('service_key', $service)->value('connection_id');
        $connectionId = is_string($own) ? $own : (string) DB::table('catalog_regions')->where('id', $regionId)->value('connection_id');
        $account = DB::table('cloud_accounts')->where('organization_id', $organizationId)->where('connection_id', $connectionId)->value('provider_account');

        return is_string($account) ? $account : null;
    }

    /** A service's choice in a region (e.g. the disk offering for volumes), or null. */
    public function regionSetting(string $regionId, string $service, string $key): mixed
    {
        $settings = DB::table('region_services')->where('region_id', $regionId)->where('service_key', $service)->value('settings');

        return is_string($settings) ? (json_decode($settings, true)[$key] ?? null) : null;
    }

    /** Reaches the cloud and checks the parent domain exists there; records status, error and time. */
    public function check(Connection $connection): bool
    {
        if (! $connection->provider->definition()->hasConnector) {
            $connection->forceFill(['status' => 'unsupported', 'last_error' => 'No connector for '.$connection->provider->name.' in this release yet.', 'last_checked_at' => now()])->save();

            return false;
        }
        try {
            $connector = $this->for($connection);
            $connector->zones();
            if ($connection->provider->definition()->requiresParentDomain
                && ! collect($connector->inventory(InventoryKind::Domains, $connection->parent_domain_id))->contains(fn (InventoryItem $d): bool => $d->id === $connection->parent_domain_id)) {
                throw new RuntimeException("The parent domain {$connection->parent_domain_id} was not found with these keys.");
            }
            $connection->forceFill(['status' => 'connected', 'last_error' => null, 'last_checked_at' => now()])->save();
            $this->forget($connection);

            return true;
        } catch (Throwable $exception) {
            report($exception);
            $connection->forceFill(['status' => 'error', 'last_error' => mb_substr($exception->getMessage(), 0, 500), 'last_checked_at' => now()])->save();

            return false;
        }
    }

    /** @return list<InventoryItem> what the cloud has of a kind, in the connection's parent domain (cached) */
    public function inventory(Connection $connection, InventoryKind $kind): array
    {
        // Cached as plain data (the cache store refuses objects).
        /** @var list<array{id: string, name: string, details: array<string, string>}> $rows */
        $rows = $this->cache->remember("connections.{$connection->id}.inventory.{$kind->value}", self::INVENTORY_SECONDS,
            fn (): array => array_map(static fn (InventoryItem $i): array => ['id' => $i->id, 'name' => $i->name, 'details' => $i->details], $this->for($connection)->inventory($kind, $connection->parent_domain_id)));

        return array_map(static fn (array $r): InventoryItem => new InventoryItem($r['id'], $r['name'], $r['details']), $rows);
    }

    /** Fresh lists on the next look (Refresh, or after a check). */
    public function forget(Connection $connection): void
    {
        foreach (InventoryKind::cases() as $kind) {
            $this->cache->forget("connections.{$connection->id}.inventory.{$kind->value}");
        }
    }

    /** @return array<string, string> the connection's places (zones…) by id => "name (code)", for pickers */
    public function places(Connection $connection): array
    {
        $places = [];
        foreach ($this->for($connection)->zones() as $zone) {
            $places[$zone->id] = "{$zone->name} ({$zone->code})";
        }

        return $places;
    }

    /** @return array<string, string> an inventory as id => name, for pickers */
    public function options(Connection $connection, InventoryKind $kind): array
    {
        try {
            return collect($this->inventory($connection, $kind))->mapWithKeys(fn (InventoryItem $i): array => [$i->id => $i->name])->all();
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }
}
