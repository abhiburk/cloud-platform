<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;

/**
 * What the organization has run up since its last invoice, before tax, per resource as the portal knows them: a machine
 * with its public IPv4 and licence, a volume, a network. CloudBill's estimate (the invoice is the final word), read
 * through one call and kept for a minute, since every resource page asks.
 */
final readonly class Spend
{
    /** CloudBill resource types billed as part of a machine (registered with the machine's id). */
    public const array MACHINE_PARTS = ['compute.instance' => 'machine', 'network.ip_address' => 'public_ipv4', 'license.os' => 'licence'];

    public function __construct(private CloudBillClient $cloudBill, private Cache $cache) {}

    /**
     * @return array{as_of: string|null, currency: string, total: array{amount: string, currency: string}, other: array{amount: string, currency: string},
     *     resources: list<array{kind: string, id: string, name: string|null, project_id: string|null, amount: array{amount: string, currency: string}, parts: list<array{part: string, amount: string}>}>,
     *     projects: list<array{id: string, name: string, amount: array{amount: string, currency: string}}>}
     */
    public function of(BillingProfile $profile): array
    {
        $account = (string) $profile->cloudbill_billing_account_id;
        /** @var array<string, mixed> $data */
        $data = $this->cache->remember("billing.spend.{$account}", 60, fn (): array => $this->cloudBill->get("billing-accounts/{$account}/unbilled-charges")['data'] ?? []);
        $currency = (string) ($data['currency'] ?? $profile->currency);
        $grouped = [];
        foreach (is_array($data['resources'] ?? null) ? $data['resources'] : [] as $r) {
            if (! is_array($r) || ! is_string($r['external_resource_id'] ?? null)) {
                continue;
            }
            $type = (string) ($r['external_resource_type'] ?? '');
            [$kind, $id, $part] = self::owner($type, $r['external_resource_id']);
            $key = "{$kind}:{$id}";
            $amount = self::decimal($r['amount']['amount'] ?? null);
            $grouped[$key] ??= ['kind' => $kind, 'id' => $id, 'name' => null, 'total' => '0.00', 'parts' => []];
            $grouped[$key]['total'] = bcadd($grouped[$key]['total'], $amount, 2);
            $grouped[$key]['parts'][] = ['part' => $part, 'amount' => bcadd($amount, '0', 2)];
            // A machine is named by its instance; other parts' names describe the part ("… public IPv4").
            if ($part === 'machine' || $part === $kind || $grouped[$key]['name'] === null) {
                $grouped[$key]['name'] = is_string($r['display_name'] ?? null) ? $r['display_name'] : null;
            }
        }
        // Each resource's project, and the totals per project (resources of a deleted project count as "other").
        // shortcut: reads the resource tables directly; move behind contracts if those modules leave this database.
        $projectOf = [];
        foreach (['machine' => 'machines', 'volume' => 'volumes', 'network' => 'networks', 'kubernetes' => 'kubernetes_clusters', 'bucket' => 'buckets', 'autoscale' => 'autoscale_groups'] as $kind => $table) {
            $ids = array_values(array_filter(array_map(static fn (array $g): string => (string) $g['id'], array_filter($grouped, static fn (array $g): bool => $g['kind'] === $kind)),
                Str::isUuid(...)));   // CloudBill's references are opaque: only ours are ids
            foreach ($ids === [] ? [] : DB::table($table)->whereIn('id', $ids)->pluck('project_id', 'id')->all() as $id => $project) {
                $projectOf["{$kind}:{$id}"] = (string) $project;
            }
        }
        $resources = [];
        $byProject = [];
        foreach ($grouped as $key => $g) {
            $project = $projectOf[$key] ?? null;
            $resources[] = ['kind' => $g['kind'], 'id' => $g['id'], 'name' => $g['name'], 'project_id' => $project,
                'amount' => ['amount' => $g['total'], 'currency' => $currency], 'parts' => $g['parts']];
            if ($project !== null) {
                $byProject[$project] = bcadd($byProject[$project] ?? '0', $g['total'], 2);
            }
        }
        usort($resources, static fn (array $a, array $b): int => bccomp($b['amount']['amount'], $a['amount']['amount'], 2));
        $names = $byProject === [] ? [] : DB::table('projects')->whereIn('id', array_keys($byProject))->pluck('name', 'id')->all();
        $projects = [];
        foreach ($byProject as $id => $amount) {
            $projects[] = ['id' => $id, 'name' => (string) ($names[$id] ?? ''), 'amount' => ['amount' => $amount, 'currency' => $currency]];
        }
        usort($projects, static fn (array $a, array $b): int => bccomp($b['amount']['amount'], $a['amount']['amount'], 2));

        return ['as_of' => is_string($data['as_of'] ?? null) ? $data['as_of'] : null, 'currency' => $currency,
            'total' => ['amount' => bcadd(self::decimal($data['total']['amount'] ?? null), '0', 2), 'currency' => $currency],
            'other' => ['amount' => bcadd(self::decimal($data['other']['amount'] ?? null), '0', 2), 'currency' => $currency], 'resources' => $resources, 'projects' => $projects];
    }

    /**
     * The portal resource a CloudBill resource type and id bill: [kind, part] — a machine's instance, IPv4 and licence are
     * all the machine; a volume; a network; anything else is "other".
     *
     * @return array{0: string, 1: string}
     */
    public static function kindOf(string $type): array
    {
        return match (true) {
            isset(self::MACHINE_PARTS[$type]) => ['machine', self::MACHINE_PARTS[$type]],
            $type === 'storage.volume' => ['volume', 'volume'],
            $type === 'network.network', $type === 'network.vpc_tier' => ['network', 'network'],
            $type === 'network.vpc' => ['vpc', 'vpc'],
            $type === 'storage.bucket' => ['bucket', 'bucket'],
            default => ['other', $type],
        };
    }

    /**
     * What a billed CloudBill resource belongs to in the portal: [kind, id, part]. A machine add-on (docs/ADDONS.md) is
     * part of its machine where costs add up (`$inMachine`), else an add-on of its own (subscriptions, renewals: each
     * thing bought is a line); an account service is a service of its own; the rest as kindOf().
     *
     * shortcut: reads machine_addons directly (one query per add-on, memoised); move behind a contract if Compute leaves this database.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function owner(string $type, string $externalId, bool $inMachine = true): array
    {
        static $machines = [];
        if ($type === 'service.addon' && ! $inMachine) {
            return ['addon', $externalId, 'addon'];
        }
        if ($type === 'service.addon') {
            $machines[$externalId] ??= Str::isUuid($externalId) ? DB::table('machine_addons')->where('id', $externalId)->value('machine_id') : null;
            $machine = $machines[$externalId];

            return is_string($machine) ? ['machine', $machine, "addon:{$externalId}"] : ['other', $externalId, $type];
        }
        if ($type === 'service.account') {
            return ['service', $externalId, 'service'];
        }
        $cluster = self::kubernetesClusterOf($type, $externalId);
        if ($cluster !== null) {
            return ['kubernetes', $cluster, match ($type) {
                'kubernetes.cluster' => 'cluster', 'network.ip_address' => 'public_ipv4', 'compute.instance' => "node:{$externalId}", default => "disk:{$externalId}",
            }];
        }
        $group = self::autoscaleGroupOf($type, $externalId);
        if ($group !== null) {
            return ['autoscale', $group, ($type === 'compute.instance' ? 'member:' : 'disk:').$externalId];
        }
        [$kind, $part] = self::kindOf($type);

        return [$kind, $externalId, $part];
    }

    /**
     * The Kubernetes cluster a CloudBill resource bills (docs/KUBERNETES.md): its fee and IP are registered under the
     * cluster's id, each node and its disk under the node's, so every node the autoscaler added or removed adds up
     * under its cluster. Null for anything else.
     *
     * shortcut: reads the Kubernetes tables directly (one query per id, memoised), like machine add-ons above.
     */
    private static function kubernetesClusterOf(string $type, string $externalId): ?string
    {
        static $memo = [];
        if (! in_array($type, ['kubernetes.cluster', 'network.ip_address', 'compute.instance', 'storage.volume'], true) || ! Str::isUuid($externalId)) {
            return null;
        }
        if ($type === 'kubernetes.cluster') {
            return $externalId;
        }
        $key = "{$type}:{$externalId}";
        if (! array_key_exists($key, $memo)) {
            $found = $type === 'network.ip_address'
                ? DB::table('kubernetes_clusters')->where('id', $externalId)->value('id')
                : DB::table('kubernetes_nodes')->where('id', $externalId)->value('kubernetes_cluster_id');
            $memo[$key] = is_string($found) ? $found : null;
        }

        return $memo[$key];
    }

    /**
     * The autoscale group a member's machine or disk belongs to (docs/MACHINE_AUTOSCALING.md): each member is billed under
     * its own id, so the machines a group ran add up under it. Null for anything else.
     *
     * shortcut: reads autoscale_members directly (one query per id, memoised), like Kubernetes above.
     */
    private static function autoscaleGroupOf(string $type, string $externalId): ?string
    {
        static $memo = [];
        if (! in_array($type, ['compute.instance', 'storage.volume'], true) || ! Str::isUuid($externalId)) {
            return null;
        }
        if (! array_key_exists($externalId, $memo)) {
            $found = DB::table('autoscale_members')->where('id', $externalId)->value('autoscale_group_id');
            $memo[$externalId] = is_string($found) ? $found : null;
        }

        return $memo[$externalId];
    }

    /** @return numeric-string */
    private static function decimal(mixed $value): string
    {
        return is_string($value) && is_numeric($value) ? $value : '0';
    }
}
