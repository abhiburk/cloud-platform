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
     * organization's own account in that cloud (made on first use; docs/NETWORKING.md, accounts). Given a portal
     * project, on a connection set to map projects, it creates in that project's own cloud project (made on first use).
     */
    public function forOrganization(string $regionId, string $service, string $organizationId, ?string $projectId = null): CloudProvider
    {
        $connectionId = $this->connectionId($regionId, $service);
        $cloud = $this->forRegion($regionId, $service);
        $account = DB::table('cloud_accounts')->where('organization_id', $organizationId)->where('connection_id', $connectionId)->value('provider_account');
        // Gone from the cloud (a test cloud reset, staff removed it): forget it and its projects, and make it again.
        if (is_string($account) && ! $this->stillThere("account.{$connectionId}.{$account}", fn (): bool => $cloud->hasAccount($account))) {
            DB::table('cloud_projects')->where('connection_id', $connectionId)->whereIn('project_id', DB::table('projects')->where('organization_id', $organizationId)->select('id'))->delete();
            DB::table('cloud_accounts')->where('organization_id', $organizationId)->where('connection_id', $connectionId)->delete();
            $account = null;
        }
        if (! is_string($account)) {
            // No personal details: the account is named after the organization's id.
            $account = $cloud->ensureAccount('org-'.str_replace('-', '', substr($organizationId, -12)));
            DB::table('cloud_accounts')->insertOrIgnore(['id' => (string) Str::uuid7(), 'organization_id' => $organizationId, 'connection_id' => $connectionId,
                'provider_account' => $account, 'created_at' => now(), 'updated_at' => now()]);
        }
        $cloud = $cloud->forAccount($account);
        if ($projectId === null || ! $this->mapsProjects($connectionId)) {
            return $cloud;
        }
        $mapped = DB::table('cloud_projects')->where('project_id', $projectId)->where('connection_id', $connectionId)->value('provider_project_id');
        if (is_string($mapped) && ! $this->stillThere("project.{$connectionId}.{$mapped}", fn (): bool => $cloud->hasProject($mapped))) {
            DB::table('cloud_projects')->where('project_id', $projectId)->where('connection_id', $connectionId)->delete();
            $mapped = null;
        }
        if (! is_string($mapped)) {
            $mapped = $cloud->ensureProject(self::projectName((string) DB::table('projects')->where('id', $projectId)->value('name'), $projectId),
                (string) DB::table('projects')->where('id', $projectId)->value('name'));
            // The connection's own account joins it, so its keys may act on all of it (affinity groups need membership).
            $this->forRegion($regionId, $service)->joinProject($mapped);
            DB::table('cloud_projects')->insertOrIgnore(['id' => (string) Str::uuid7(), 'project_id' => $projectId, 'connection_id' => $connectionId,
                'provider_project_id' => $mapped, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $cloud->forProject($mapped);
    }

    /**
     * The cloud acting for the owner of a parent resource: its cloud project, else the organization's account, else
     * (both null: made before per-organization accounts) the connection's, so the child lands where CloudStack allows it.
     */
    public function forOwner(string $regionId, string $service, string $organizationId, ?string $account, ?string $project = null): CloudProvider
    {
        return match (true) {
            $project !== null => $this->forOrganization($regionId, $service, $organizationId)->forProject($project),
            $account !== null => $this->forOrganization($regionId, $service, $organizationId),
            default => $this->forRegion($regionId, $service),
        };
    }

    /** The organization's account name in the cloud serving a service in a region (null before its first resource there). */
    public function accountOf(string $regionId, string $service, string $organizationId): ?string
    {
        $account = DB::table('cloud_accounts')->where('organization_id', $organizationId)->where('connection_id', $this->connectionId($regionId, $service))->value('provider_account');

        return is_string($account) ? $account : null;
    }

    /** The cloud project a portal project's new resources go in there (null: the connection doesn't map projects, or none yet). */
    public function projectOf(string $regionId, string $service, string $projectId): ?string
    {
        $connectionId = $this->connectionId($regionId, $service);
        $mapped = $this->mapsProjects($connectionId) ? DB::table('cloud_projects')->where('project_id', $projectId)->where('connection_id', $connectionId)->value('provider_project_id') : null;

        return is_string($mapped) ? $mapped : null;
    }

    /**
     * A cloud project's name: the portal project's, then its id's last 12 hex digits, e.g. "my-project-0f3a9c21b7e4" (easy
     * to find in the cloud, and unique even when names repeat or change).
     */
    public static function projectName(string $name, string $projectId): string
    {
        $slug = Str::limit(Str::slug($name), 40, '');

        return ($slug === '' ? 'project' : rtrim($slug, '-')).'-'.str_replace('-', '', substr($projectId, -12));
    }

    /**
     * Whether an account or project the portal recorded is still in the cloud: asked at most every 10 minutes while
     * it is (an answer of "no" is never kept, so it is made again at once).
     *
     * @param  callable(): bool  $ask
     */
    private function stillThere(string $key, callable $ask): bool
    {
        if ($this->cache->has("cloud.there.{$key}")) {
            return true;
        }
        $there = $ask();
        if ($there) {
            $this->cache->put("cloud.there.{$key}", true, 600);
        }

        return $there;
    }

    public function connectionId(string $regionId, string $service): string
    {
        $own = DB::table('region_services')->where('region_id', $regionId)->where('service_key', $service)->value('connection_id');

        return is_string($own) ? $own : (string) DB::table('catalog_regions')->where('id', $regionId)->value('connection_id');
    }

    private function mapsProjects(string $connectionId): bool
    {
        return Connection::query()->with('provider')->find($connectionId)?->setting('project_mapping') === 'per_project';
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
