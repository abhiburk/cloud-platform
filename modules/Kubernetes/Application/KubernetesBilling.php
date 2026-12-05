<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Application;

use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Size;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesNode;
use Throwable;

/**
 * What a cluster costs and its registration in CloudBill (docs/KUBERNETES.md), hourly only:
 *  - the cluster fee (Cloud services → Kubernetes, `cluster_hour`; free when not priced), type `kubernetes.cluster`;
 *  - its public IP (as an IPv4 address), `network.ip_address` under the cluster's id;
 *  - each node as a machine on the cluster's plan (`compute.instance`) and, for plans without a disk, its disk
 *    (`storage.volume`, GB), both under the node's id: registered as a node joins, ended as it leaves, so scaling
 *    (by hand or by the autoscaler) bills exactly the nodes that ran. A stopped cluster stays billed, as machines do.
 */
final readonly class KubernetesBilling
{
    public const int DEFAULT_NODE_DISK_GB = 30;

    public function __construct(private Ordering $ordering, private BillableResources $billing) {}

    /**
     * The prices a new cluster is billed at: fee, node, node disk (per GB, null when the plan has a disk) and IP.
     *
     * @return array{fee: PriceReference|null, node: PriceReference, disk: PriceReference|null, ip: PriceReference|null}
     */
    public function prices(BillingProfile $profile, Size $size, string $regionId, int $diskGb): array
    {
        $hourly = BillingCycle::hourly();
        $node = $this->ordering->offered($profile, $size->reference($hourly), 'size_id', "{$size->name} is not offered hourly. Choose another plan.");
        $disk = null;
        if ($size->disk_gb <= 0) {
            $disk = $this->ordering->first($profile, Extra::storageClass(null, $regionId, 'node_disk_gb')->candidates($hourly, $diskGb))
                ?? throw ValidationException::withMessages(['node_disk_gb' => 'Disks are not offered hourly right now.']);
        }
        $ipExtra = Extra::offered(Extra::PUBLIC_IPV4);
        $ip = $ipExtra === null ? null : $this->ordering->first($profile, $ipExtra->candidates($hourly, 1));

        return ['fee' => self::fee($profile, $this->ordering), 'node' => $node, 'disk' => $disk, 'ip' => $ip];
    }

    /** The cluster fee's price, or null when Kubernetes is free (not priced in Cloud services). */
    public static function fee(BillingProfile $profile, Ordering $ordering): ?PriceReference
    {
        $extraId = CloudServiceCharge::query()->where('service_key', 'kubernetes')->where('unit', 'cluster_hour')->value('extra_id');
        $extra = $extraId === null ? null : Extra::query()->whereKey($extraId)->where('is_enabled', true)->first();
        if ($extra === null) {
            return null;
        }

        return $ordering->first($profile, $extra->candidates(BillingCycle::hourly(), 1))
            ?? throw ValidationException::withMessages(['region_id' => 'Kubernetes clusters are not offered for your account right now.']);
    }

    /**
     * All of a cluster's billed parts for `$workers` workers, the quantity being nodes (and their disks' GB), for
     * totals: what the cluster costs per hour and about a month.
     *
     * @param  array{fee: PriceReference|null, node: PriceReference, disk: PriceReference|null, ip: PriceReference|null}  $prices
     * @return list<PriceReference>
     */
    public static function parts(array $prices, int $nodes, int $diskGb): array
    {
        return array_values(array_filter([$prices['fee'], $prices['node']->times($nodes), $prices['disk']?->times($nodes * $diskGb), $prices['ip']]));
    }

    /** Registers what started and ends what stopped; retried by platform:kubernetes:sync until CloudBill has it. */
    public function sync(KubernetesCluster $cluster): void
    {
        if ($cluster->node_price_reference === null) {
            return;   // made before billing (never billed)
        }
        try {
            $this->syncCluster($cluster);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Clusters with billing work outstanding. */
    public function syncAll(): int
    {
        $open = KubernetesCluster::query()->whereNotNull('node_price_reference')->where(fn ($q) => $q
            ->where(fn ($r) => $r->whereNotNull('ready_at')->whereNull('billed_at'))
            ->orWhere(fn ($r) => $r->whereNotNull('billed_at')->whereNull('billing_ended_at')->where('status', 'deleted'))
            ->orWhereHas('allNodes', fn ($n) => $n->where(fn ($m) => $m->whereNull('billed_at')->whereNull('removed_at'))
                ->orWhere(fn ($m) => $m->whereNotNull('billed_at')->whereNull('billing_ended_at')->whereNotNull('removed_at'))
                ->orWhere(fn ($m) => $m->whereNotNull('billed_at')->whereNull('removed_at')->whereRaw("price_reference->>'offering' <> kubernetes_clusters.node_price_reference->>'offering'"))))
            ->limit(500)->get();
        foreach ($open as $cluster) {
            $this->sync($cluster);
        }

        return $open->count();
    }

    private function syncCluster(KubernetesCluster $cluster): void
    {
        $type = 'kubernetes.cluster';
        $meta = ['cluster' => $cluster->name, 'project_id' => (string) $cluster->project_id];
        if ($cluster->billed_at === null && $cluster->ready_at !== null) {
            $profile = BillingProfile::query()->where('organization_id', $cluster->organization_id)->firstOrFail();
            if ($cluster->price_reference !== null) {
                $this->billing->register($profile, $type, $cluster->id, $cluster->price_reference['offering'], "Kubernetes cluster {$cluster->name}", $cluster->ready_at, $meta, 'hourly');
            }
            if ($cluster->ip_price_reference !== null) {
                $this->billing->register($profile, 'network.ip_address', $cluster->id, $cluster->ip_price_reference['offering'], "Kubernetes cluster {$cluster->name} public IPv4",
                    $cluster->ready_at, $meta, 'hourly');
            }
            $cluster->forceFill(['billed_at' => now()])->save();
        }
        if ($cluster->billed_at !== null) {
            $this->syncNodes($cluster, $meta);
        }
        if ($cluster->status->value === 'deleted' && $cluster->billed_at !== null && $cluster->billing_ended_at === null) {
            $at = $cluster->deleted_at ?? now();
            if ($cluster->price_reference !== null) {
                $this->billing->terminate($type, $cluster->id, $at);
            }
            if ($cluster->ip_price_reference !== null) {
                $this->billing->terminate('network.ip_address', $cluster->id, $at);
            }
            $cluster->forceFill(['billing_ended_at' => now()])->save();
        }
    }

    /** @param  array<string, string>  $meta */
    private function syncNodes(KubernetesCluster $cluster, array $meta): void
    {
        $node = $cluster->node_price_reference;
        if ($node === null) {
            return;
        }
        $disk = $cluster->disk_price_reference;
        $diskGb = $cluster->node_disk_gb ?? self::DEFAULT_NODE_DISK_GB;
        $profile = null;
        foreach (KubernetesNode::query()->where('kubernetes_cluster_id', $cluster->id)->where(fn ($q) => $q->whereNull('billing_ended_at'))->get() as $n) {
            if ($n->billed_at === null && $n->removed_at === null) {
                $profile ??= BillingProfile::query()->where('organization_id', $cluster->organization_id)->firstOrFail();
                $from = $n->joined_at->max($cluster->ready_at ?? $n->joined_at);
                $this->billing->register($profile, 'compute.instance', $n->id, $node['offering'], "{$cluster->name} node {$n->name}", $from,
                    [...$meta, 'role' => $n->role, 'size' => (string) $cluster->size->code], 'hourly');
                if ($disk !== null) {
                    $this->billing->register($profile, 'storage.volume', $n->id, $disk['offering'], "{$cluster->name} node {$n->name} disk ({$diskGb} GB)", $from, $meta, 'hourly', (string) $diskGb);
                }
                $n->forceFill(['billed_at' => now(), 'price_reference' => $node])->save();

                continue;
            }
            if ($n->billed_at !== null && $n->removed_at === null && ($n->price_reference['offering'] ?? null) !== $node['offering']) {
                // The cluster moved to another plan (scale): its nodes are billed at it from now.
                $this->billing->change('compute.instance', $n->id, "plan:compute.instance:{$n->id}:{$node['offering']}", now(), $node['offering'], 'hourly');
                $n->forceFill(['price_reference' => $node])->save();
            }
            if ($n->billed_at !== null && $n->removed_at !== null) {
                $this->billing->terminate('compute.instance', $n->id, $n->removed_at);
                if ($disk !== null) {
                    $this->billing->terminate('storage.volume', $n->id, $n->removed_at);
                }
                $n->forceFill(['billing_ended_at' => now()])->save();
            }
        }
    }
}
