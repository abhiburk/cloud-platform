<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Application;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Domain\Cloud;
use Modules\Infrastructure\Domain\CloudType;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use RuntimeException;
use Throwable;

/**
 * Which cloud runs what (ADMIN_PLAN §3): the connector for a cloud connection, or for the cloud a region runs on.
 * Every change to a machine, volume, network or snapshot goes to its region's cloud.
 */
final class Clouds
{
    /** @var array<string, CloudProvider> */
    private array $connectors = [];

    public function __construct(private readonly Container $app) {}

    public function for(Cloud $cloud): CloudProvider
    {
        return $this->connectors[$cloud->id] ??= match ($cloud->type) {
            CloudType::Simulated => $this->app->make(SimulatedCloudStack::class),
            default => throw new RuntimeException("{$cloud->type->label()} has no connector in this release yet."),
        };
    }

    public function forRegion(string $regionId): CloudProvider
    {
        // shortcut: reads the region's cloud from the catalog table directly; move behind a Catalog contract if it leaves this database.
        $cloudId = DB::table('catalog_regions')->where('id', $regionId)->value('cloud_id');
        $cloud = is_string($cloudId) ? Cloud::query()->find($cloudId) : null;

        return $this->for($cloud ?? throw new RuntimeException("Region {$regionId} has no cloud."));
    }

    /** Reaches the cloud and records the result (status, error, time); the places it has on success. */
    public function check(Cloud $cloud): bool
    {
        if (! $cloud->type->hasConnector()) {
            $cloud->forceFill(['status' => 'unsupported', 'last_error' => 'No connector for '.$cloud->type->label().' in this release yet.', 'last_checked_at' => now()])->save();

            return false;
        }
        try {
            $this->for($cloud)->zones();
            $cloud->forceFill(['status' => 'connected', 'last_error' => null, 'last_checked_at' => now()])->save();

            return true;
        } catch (Throwable $exception) {
            report($exception);
            $cloud->forceFill(['status' => 'error', 'last_error' => mb_substr($exception->getMessage(), 0, 500), 'last_checked_at' => now()])->save();

            return false;
        }
    }

    /** @return array<string, string> the cloud's places (zones, regions, clusters) by id => "name (code)", for pickers */
    public function places(Cloud $cloud): array
    {
        $places = [];
        foreach ($this->for($cloud)->zones() as $zone) {
            $places[$zone->id] = "{$zone->name} ({$zone->code})";
        }

        return $places;
    }
}
