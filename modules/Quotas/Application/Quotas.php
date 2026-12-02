<?php

declare(strict_types=1);

namespace Modules\Quotas\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Quotas\Domain\ProjectQuota;
use Modules\Quotas\Domain\QuotaOverride;
use Modules\Quotas\Domain\QuotaResource;
use Modules\Quotas\Domain\QuotaTier;
use Modules\Quotas\Domain\QuotaTierLimit;

/**
 * App-level limits (docs/QUOTAS.md). Layers, the lowest one applying wins:
 *  1. the organization's tier (staff-edited sets: Starter, Standard, Business…), per resource, optionally per region;
 *  2. staff overrides for the organization, in place of the tier's for that resource (and region);
 *  3. a project's own caps, set by the organization's admins.
 * Use is counted from the portal's records by each resource's counter, never asked from the cloud provider.
 *
 * Callers check while holding the organization's row lock (the same lock every order takes), so two orders at once
 * cannot pass a limit together.
 */
final readonly class Quotas
{
    public function __construct(private QuotaRegistry $registry) {}

    /**
     * Refuses (a validation error on `$field`) when adding these would pass a limit: the project's, the organization's
     * in total, or the organization's in the region. Additions of zero or less are not checked (a smaller resize).
     * `$projectOnly`: the organization's total does not change (moving between projects), so only the project's apply.
     *
     * @param  array<string, int>  $adds  resource key → amount added
     */
    public function check(string $organizationId, ?string $projectId, ?string $regionId, array $adds, string $field, bool $projectOnly = false): void
    {
        $limits = null;
        foreach ($adds as $key => $amount) {
            if ($amount <= 0 || ! $this->registry->has($key)) {
                continue;
            }
            $resource = $this->registry->get($key);
            if ($projectId !== null && ($cap = ProjectQuota::query()->where('project_id', $projectId)->where('resource', $key)->value('limit')) !== null) {
                $wouldBe = $resource->used($organizationId, $projectId) + $amount;
                if ($wouldBe > (int) $cap) {
                    $project = (string) DB::table('projects')->where('id', $projectId)->value('name');
                    throw ValidationException::withMessages([$field => "This would use {$this->amount($wouldBe)} of {$project}'s {$this->amount((int) $cap)} {$resource->noun}."]);
                }
            }
            if ($projectOnly) {
                continue;
            }
            $limits ??= $this->limits($organizationId);
            if (($total = $limits[$key][''] ?? null) !== null && ($wouldBe = $resource->used($organizationId) + $amount) > $total['limit']) {
                throw ValidationException::withMessages([$field => "This would use {$this->amount($wouldBe)} of your organization's {$this->amount($total['limit'])} {$resource->noun}. Ask for more under Organization → Limits."]);
            }
            if ($regionId !== null && $resource->regional && ($inRegion = $limits[$key][$regionId] ?? null) !== null
                && ($wouldBe = $resource->used($organizationId, null, $regionId) + $amount) > $inRegion['limit']) {
                $region = (string) DB::table('catalog_regions')->where('id', $regionId)->value('name');
                throw ValidationException::withMessages([$field => "This would use {$this->amount($wouldBe)} of the {$this->amount($inRegion['limit'])} {$resource->noun} your organization can have in {$region}. Ask for more under Organization → Limits."]);
            }
        }
    }

    /**
     * The organization's limits: resource → region id ('' for all regions together) → the limit and where it comes from.
     *
     * @return array<string, array<string, array{limit: int, source: 'tier'|'override'}>>
     */
    public function limits(string $organizationId): array
    {
        $limits = [];
        foreach (QuotaTierLimit::query()->where('quota_tier_id', $this->tier($organizationId)->id)->get() as $row) {
            $limits[$row->resource][$row->region_id ?? ''] = ['limit' => $row->limit, 'source' => 'tier'];
        }
        foreach (QuotaOverride::query()->where('organization_id', $organizationId)->get() as $row) {
            $limits[$row->resource][$row->region_id ?? ''] = ['limit' => $row->limit, 'source' => 'override'];
        }

        return $limits;
    }

    /** The organization's limit for a resource in total (null: none). */
    public function limit(string $organizationId, string $resource): ?int
    {
        return $this->limits($organizationId)[$resource]['']['limit'] ?? null;
    }

    /**
     * Use against limits, for screens: every resource with its use and limit in total, each region that has a limit of
     * its own, and (for a project) the project's use and caps.
     *
     * @return list<array{key: string, label: string, unit: string, group: string, used: int, limit: int|null, source: string|null,
     *     regions: list<array{region_id: string, region: string, used: int, limit: int, source: string}>, project: array{used: int, limit: int|null}|null}>
     */
    public function usage(string $organizationId, ?string $projectId = null): array
    {
        $limits = $this->limits($organizationId);
        $caps = $projectId === null ? [] : ProjectQuota::query()->where('project_id', $projectId)->pluck('limit', 'resource')->all();
        $regionNames = DB::table('catalog_regions')->pluck('name', 'id')->all();

        return array_map(function (QuotaResource $r) use ($organizationId, $projectId, $limits, $caps, $regionNames): array {
            $regions = [];
            foreach ($limits[$r->key] ?? [] as $region => $limit) {
                if ($region !== '' && $r->regional) {
                    $regions[] = ['region_id' => $region, 'region' => (string) ($regionNames[$region] ?? $region), 'used' => $r->used($organizationId, null, $region),
                        'limit' => $limit['limit'], 'source' => $limit['source']];
                }
            }

            return ['key' => $r->key, 'label' => $r->label, 'unit' => $r->unit->value, 'group' => $r->group, 'used' => $r->used($organizationId),
                'limit' => $limits[$r->key]['']['limit'] ?? null, 'source' => $limits[$r->key]['']['source'] ?? null, 'regions' => $regions,
                'project' => $projectId === null ? null : ['used' => $r->used($organizationId, $projectId), 'limit' => isset($caps[$r->key]) ? (int) $caps[$r->key] : null]];
        }, $this->registry->all());
    }

    /** The organization's tier; one with none yet is given the default tier (and keeps it if the default changes). */
    public function tier(string $organizationId): QuotaTier
    {
        $id = DB::table('organization_quota_tiers')->where('organization_id', $organizationId)->value('quota_tier_id');
        if (is_string($id) && ($tier = QuotaTier::query()->find($id)) !== null) {
            return $tier;
        }
        $default = QuotaTier::query()->where('is_default', true)->first() ?? QuotaTier::query()->orderBy('sort')->firstOrFail();
        DB::table('organization_quota_tiers')->insertOrIgnore(['organization_id' => $organizationId, 'quota_tier_id' => $default->id, 'created_at' => now(), 'updated_at' => now()]);

        return $default;
    }

    public function assignTier(string $organizationId, QuotaTier $tier): void
    {
        DB::table('organization_quota_tiers')->upsert([['organization_id' => $organizationId, 'quota_tier_id' => $tier->id, 'created_at' => now(), 'updated_at' => now()]],
            ['organization_id'], ['quota_tier_id', 'updated_at']);
    }

    /** Billing became ready: an organization on a tier that upgrades (Starter → Standard) moves up, once. */
    public function promote(string $organizationId): ?QuotaTier
    {
        $tier = $this->tier($organizationId);
        $next = $tier->upgradesTo;
        if ($next !== null) {
            $this->assignTier($organizationId, $next);
        }

        return $next;
    }

    /** Staff: the organization's own limit for a resource (and region), or back to the tier's (null). */
    public function setOverride(string $organizationId, string $resource, ?string $regionId, ?int $limit, ?string $note = null): void
    {
        $this->registry->get($resource);
        $query = QuotaOverride::query()->where('organization_id', $organizationId)->where('resource', $resource)
            ->when($regionId === null, fn ($q) => $q->whereNull('region_id'), fn ($q) => $q->where('region_id', $regionId));
        if ($limit === null) {
            $query->delete();

            return;
        }
        $row = $query->first() ?? new QuotaOverride(['organization_id' => $organizationId, 'resource' => $resource, 'region_id' => $regionId]);
        $row->forceFill(['limit' => $limit, 'note' => $note])->save();
    }

    /** @return array<string, int> resource → the project's own cap */
    public function projectLimits(string $projectId): array
    {
        return array_map('intval', ProjectQuota::query()->where('project_id', $projectId)->pluck('limit', 'resource')->all());
    }

    /** @param  array<string, int|null>  $limits  resource → cap, or null for none */
    public function setProjectLimits(string $projectId, array $limits): void
    {
        foreach ($limits as $resource => $limit) {
            $this->registry->get($resource);
            if ($limit === null) {
                ProjectQuota::query()->where('project_id', $projectId)->where('resource', $resource)->delete();
            } else {
                ProjectQuota::query()->updateOrCreate(['project_id' => $projectId, 'resource' => $resource], ['limit' => $limit]);
            }
        }
    }

    private function amount(int $value): string
    {
        return number_format($value);
    }
}
