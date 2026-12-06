<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Illuminate\Support\Facades\DB;
use Modules\Billing\Domain\BillingProfile;
use stdClass;

/**
 * Everything the organization has bought and is billed for now (and, ended, what it was billed for), in one list: each machine (with its public IPv4 and
 * licence), volume and network the portal registered with CloudBill and has not ended, and anything else CloudBill bills
 * on a term (plans, later). Each with how it is billed (hourly, monthly, yearly), its current term and renewal when on a
 * term (CloudBill's terms), and what it has run up since the last invoice (CloudBill's estimate). Before tax.
 */
final readonly class Subscriptions
{
    public function __construct(private Terms $terms, private Spend $spend) {}

    /** @return list<array<string, mixed>> */
    public function of(BillingProfile $profile): array
    {
        $terms = [];
        foreach ($this->terms->of($profile) as $t) {
            $terms[(string) $t['key']] = $t;
        }
        $soFar = [];
        foreach ($this->spend->of($profile)['resources'] as $r) {
            $soFar["{$r['kind']}:{$r['id']}"] = $r['amount'];
        }

        $rows = [];
        // shortcut: reads the resource tables directly, as the resource directory does; move behind contracts if those modules leave this database.
        // Billed now, and (for the "Ended" filter) ended: `billing_ended_at` set.
        foreach ([false, true] as $ended) {
            $billed = static fn (string $table) => DB::table($table)->where("{$table}.organization_id", $profile->organization_id)
                ->whereNotNull("{$table}.billed_at")->when($ended, fn ($q) => $q->whereNotNull("{$table}.billing_ended_at"), fn ($q) => $q->whereNull("{$table}.billing_ended_at"))
                ->leftJoin('projects', 'projects.id', '=', "{$table}.project_id");
            foreach ($billed('machines')->join('catalog_sizes', 'catalog_sizes.id', '=', 'machines.size_id')
                ->get(['machines.*', 'catalog_sizes.name as size_name', 'projects.name as project_name']) as $m) {
                $rows[] = self::row('machine', $m, array_values(array_filter([(string) $m->size_name, $m->public_ipv4 ? 'Public IPv4' : null, $m->licence_name])));
            }
            foreach ($billed('volumes')->get(['volumes.*', 'projects.name as project_name']) as $v) {
                $rows[] = self::row('volume', $v, [$v->size_gb.' GB', $v->kind === 'boot' ? 'Boot disk' : 'Data disk']);
            }
            foreach ($billed('networks')->get(['networks.*', 'projects.name as project_name']) as $n) {
                $rows[] = self::row('network', $n, $n->cidr === null ? [] : [(string) $n->cidr]);
            }
            // Kubernetes clusters (docs/KUBERNETES.md): one line each, with its nodes, their disks and its IP (billed under
            // the cluster in CloudBill's spend, as a machine's IPv4 and licence are under the machine). Hourly only.
            foreach ($billed('kubernetes_clusters')->join('catalog_sizes', 'catalog_sizes.id', '=', 'kubernetes_clusters.size_id')
                ->get(['kubernetes_clusters.*', 'catalog_sizes.name as size_name', 'projects.name as project_name']) as $k) {
                $nodes = (int) $k->control_nodes + (int) $k->workers;
                $rows[] = self::row('kubernetes', (object) [...(array) $k, 'billing_cycle' => 'hourly', 'paid_monthly' => false], array_values(array_filter([
                    "{$nodes} nodes · {$k->size_name}", $k->autoscaling ? "Autoscaling {$k->min_workers}–{$k->max_workers} workers" : null, $k->public_ip === null ? null : 'Public IPv4',
                ])));
            }
            // Autoscale groups (docs/MACHINE_AUTOSCALING.md): one line each, with the machines it ran (billed under it in spend). Hourly only.
            foreach ($billed('autoscale_groups')->join('catalog_sizes', 'catalog_sizes.id', '=', 'autoscale_groups.size_id')
                ->get(['autoscale_groups.*', 'catalog_sizes.name as size_name', 'projects.name as project_name']) as $g) {
                $rows[] = self::row('autoscale', (object) [...(array) $g, 'billing_cycle' => 'hourly', 'paid_monthly' => false],
                    ["{$g->min_members}–{$g->max_members} machines · {$g->size_name}"]);
            }
            // Machine add-ons and account services (docs/ADDONS.md): each thing bought is a line of its own.
            foreach (DB::table('machine_addons')->join('machines', 'machines.id', '=', 'machine_addons.machine_id')->leftJoin('projects', 'projects.id', '=', 'machines.project_id')
                ->where('machine_addons.organization_id', $profile->organization_id)->whereNotNull('machine_addons.billed_at')
                ->when($ended, fn ($q) => $q->whereNotNull('machine_addons.billing_ended_at'), fn ($q) => $q->whereNull('machine_addons.billing_ended_at'))
                ->get(['machine_addons.*', 'machines.name as machine_name', 'machines.project_id', 'machines.billing_cycle', 'machines.paid_monthly', 'projects.name as project_name']) as $a) {
                $row = self::row('addon', (object) [...(array) $a, 'name' => $a->name, 'status' => $a->status], ["On {$a->machine_name}"]);
                // An add-on follows its machine's billing; an hourly machine's add-on is billed monthly.
                $rows[] = [...$row, 'billing' => $a->paid_monthly || $a->billing_cycle === 'hourly' ? 'monthly' : (string) $a->billing_cycle, 'paid_monthly' => false, 'machine_id' => (string) $a->machine_id];
            }
            foreach (DB::table('service_subscriptions')->where('organization_id', $profile->organization_id)->whereNotNull('billed_at')
                ->when($ended, fn ($q) => $q->whereNotNull('billing_ended_at'), fn ($q) => $q->whereNull('billing_ended_at'))->get() as $s) {
                $rows[] = self::row('service', (object) [...(array) $s, 'project_id' => null, 'project_name' => null, 'paid_monthly' => false],
                    [$s->service_group === 'support' ? 'Support plan' : 'Service']);
            }
        }

        foreach ($rows as $i => $row) {
            $term = $row['ended_at'] === null ? ($terms[$row['key']] ?? null) : null;
            if ($row['ended_at'] === null) {
                unset($terms[$row['key']]);
            }
            $rows[$i]['term'] = $term === null ? null : self::term($term);
            $rows[$i]['so_far'] = $soFar[$row['key']] ?? null;
        }
        // Billed on a term but not one of the portal's resources: a plan, or a resource it no longer has.
        foreach ($terms as $key => $t) {
            $rows[] = ['key' => $key, 'kind' => 'other', 'id' => null, 'name' => $t['name'], 'project' => $t['project'], 'status' => 'active',
                'billing' => $t['cycle'], 'paid_monthly' => $t['commitment'] !== null, 'since' => null, 'created_at' => null, 'ended_at' => null, 'details' => [], 'term' => self::term($t), 'so_far' => $soFar[$key] ?? null];
        }
        // Newest first (when created; plans CloudBill bills without a portal resource last), ended ones after the live ones.
        usort($rows, static fn (array $a, array $b): int => [$a['ended_at'] !== null, $b['created_at'] ?? '', mb_strtolower((string) $a['name'])]
            <=> [$b['ended_at'] !== null, $a['created_at'] ?? '', mb_strtolower((string) $b['name'])]);

        return $rows;
    }

    /**
     * @param  list<string>  $details
     * @return array<string, mixed>
     */
    private static function row(string $kind, stdClass $r, array $details): array
    {
        return ['key' => "{$kind}:{$r->id}", 'kind' => $kind, 'id' => (string) $r->id, 'name' => (string) $r->name,
            'project' => $r->project_id === null ? null : ['id' => (string) $r->project_id, 'name' => (string) $r->project_name],
            'status' => (string) $r->status, 'billing' => (string) $r->billing_cycle, 'paid_monthly' => (bool) $r->paid_monthly,
            'since' => date('Y-m-d\TH:i:s\Z', (int) strtotime((string) $r->billed_at)), 'created_at' => date('Y-m-d\TH:i:s\Z', (int) strtotime((string) $r->created_at)),
            'ended_at' => $r->billing_ended_at === null ? null : date('Y-m-d\TH:i:s\Z', (int) strtotime((string) $r->billing_ended_at)), 'details' => $details];
    }

    /**
     * @param  array<string, mixed>  $t
     * @return array<string, mixed>
     */
    private static function term(array $t): array
    {
        return ['cycle' => $t['cycle'], 'period' => $t['period'], 'charged' => $t['charged'], 'renews_at' => $t['renews_at'],
            'ends_at' => $t['ends_at'], 'next_amount' => $t['next_amount'], 'switch' => $t['switch'], 'commitment' => $t['commitment']];
    }
}
