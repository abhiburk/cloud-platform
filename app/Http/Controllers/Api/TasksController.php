<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Compute\Application\MachineBackups;
use Modules\Compute\Application\MachineIsos;
use Modules\Compute\Application\Machines;
use Modules\Compute\Domain\Machine;
use Modules\Kubernetes\Application\ClusterSync;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Network\Application\LoadBalancers;
use Modules\Network\Application\NetworkAcls;
use Modules\Network\Application\Networks;
use Modules\Network\Application\PrivateGateways;
use Modules\Network\Application\PublicIps;
use Modules\Network\Application\RemoteAccessVpns;
use Modules\Network\Application\Vpcs;
use Modules\Network\Application\Vpns;
use Modules\Network\Domain\LoadBalancer;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkAclList;
use Modules\Network\Domain\PrivateGateway;
use Modules\Network\Domain\PublicIp;
use Modules\Network\Domain\RemoteAccessVpn;
use Modules\Network\Domain\Vpc;
use Modules\Network\Domain\VpnConnection;
use Modules\Network\Domain\VpnGateway;
use Modules\Network\Domain\VpnUser;
use Modules\ObjectStorage\Application\Buckets;
use Modules\ObjectStorage\Domain\Bucket;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Storage\Application\Snapshots;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\Volume;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Throwable;

/**
 * The organization's cloud work in progress (a machine starting, a volume attaching, a backup being taken…), for the
 * header's task indicator and its toasts. Each task is a resource that is busy now, keyed `{kind}:{id}`; the busy ones
 * are moved along here (as their own pages do), so a finished one shows without waiting for the sync. `watch[]`: keys
 * the client saw running; those no longer running come back in `finished` with how they ended (failure_message).
 */
final readonly class TasksController
{
    private const int SETTLE_LIMIT = 20;

    public function __invoke(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        if (! $member->can(Permission::ViewResources)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot see its resources.');
        }
        $request->validate(['watch' => ['sometimes', 'array', 'max:100'], 'watch.*' => ['string', 'max:80']]);
        $allowed = $member->projectIds();

        $this->settle($organization->id, $allowed);
        $running = $this->running($organization->id, $allowed);
        $runningKeys = array_column($running, 'key');
        $finished = [];
        foreach (array_diff(array_map('strval', (array) $request->input('watch', [])), $runningKeys) as $key) {
            if (($outcome = $this->outcome($organization->id, $allowed, $key)) !== null) {
                $finished[] = ['key' => $key, ...$outcome];
            }
        }

        return new JsonResponse(['data' => ['object' => 'tasks', 'running' => $running, 'finished' => $finished]]);
    }

    /**
     * Busy rows of each kind, newest first.
     *
     * @param  list<string>|null  $allowed
     * @return list<array{key: string, kind: string, id: string, label: string, href: string, since: string}>
     */
    private function running(string $org, ?array $allowed): array
    {
        $tasks = [];
        $add = static function (string $kind, string $id, string $label, string $href, mixed $since) use (&$tasks): void {
            $tasks[] = ['key' => "{$kind}:{$id}", 'kind' => $kind, 'id' => $id, 'label' => $label, 'href' => $href, 'since' => CarbonImmutable::parse((string) $since)->toIso8601ZuluString()];
        };
        foreach ($this->machines($org, $allowed)->where(fn ($q) => $q->whereIn('status', ['provisioning', 'starting', 'stopping', 'rebooting', 'destroying', 'resizing'])
            ->orWhereIn('pending_operation', ['reset_password', 'reset_ssh_key', 'reinstall', 'add_nic', 'remove_nic', 'default_nic', 'set_affinity'])
            ->orWhereIn('iso_status', ['attaching', 'detaching'])->orWhereNotNull('backup_job_id'))->get() as $m) {
            $href = "/virtual-machines/{$m->id}";
            $label = match (true) {
                $m->pending_operation === 'reset_ssh_key' => 'Resetting the SSH key of', $m->pending_operation === 'reinstall' => 'Reinstalling',
                $m->pending_operation === 'add_nic' => 'Adding a network to', $m->pending_operation === 'remove_nic' => 'Removing a network from',
                $m->pending_operation === 'default_nic' => 'Changing the default network of', $m->pending_operation === 'set_affinity' => 'Changing the affinity groups of', $m->pending_operation === 'reset_password' => 'Resetting the password of',
                default => match ($m->status) {
                    'provisioning' => 'Creating', 'starting' => 'Starting', 'stopping' => 'Stopping', 'rebooting' => 'Rebooting', 'destroying' => 'Destroying', 'resizing' => 'Resizing', default => null,
                },
            };
            if ($label !== null) {
                $add('machine', $m->id, "{$label} {$m->name}", $href, $m->updated_at);
            }
            if (in_array($m->iso_status, ['attaching', 'detaching'], true)) {
                $add('machine_iso', $m->id, ($m->iso_status === 'attaching' ? 'Attaching an ISO to ' : 'Detaching the ISO from ').$m->name, $href, $m->updated_at);
            }
            if ($m->backup_job_id !== null) {
                $add('machine_backups', $m->id, match ($m->backup_status) {
                    'enabling' => "Turning on backups for {$m->name}", 'disabling' => "Turning off backups for {$m->name}", default => "Backing up {$m->name}",
                }, $href, $m->updated_at);
            }
        }
        foreach ($this->scoped('backups', $org, $allowed, 'machine')->whereNotNull('backups.provider_job_id')->join('machines', 'machines.id', '=', 'backups.machine_id')
            ->get(['backups.id', 'backups.status', 'backups.machine_id', 'backups.updated_at', 'machines.name']) as $b) {
            $add('backup', $b->id, ($b->status === 'restoring' ? 'Restoring a backup of ' : 'Deleting a backup of ').$b->name, "/virtual-machines/{$b->machine_id}", $b->updated_at);
        }
        foreach ($this->scoped('volumes', $org, $allowed)->whereIn('status', ['creating', 'attaching', 'detaching', 'deleting', 'resizing'])->get() as $v) {
            $add('volume', $v->id, ucfirst((string) $v->status)." volume {$v->name}", "/volumes/{$v->id}", $v->updated_at);
        }
        foreach ($this->scoped('snapshots', $org, $allowed)->whereNotNull('pending_operation')->get() as $s) {
            $add('snapshot', $s->id, match ($s->pending_operation) {
                'delete' => 'Deleting', 'revert' => 'Restoring', default => 'Taking'
            }." snapshot {$s->name}", '/snapshots', $s->updated_at);
        }
        foreach ($this->scoped('networks', $org, $allowed)->whereNotNull('pending_operation')->get() as $n) {
            $add('network', $n->id, match ($n->pending_operation) {
                'delete' => 'Deleting', 'create', 'creating' => 'Creating', 'restart' => 'Restarting', default => 'Updating'
            }." network {$n->name}", "/networks/{$n->id}", $n->updated_at);
        }
        foreach ($this->scoped('vpcs', $org, $allowed)->where(fn ($q) => $q->whereIn('status', ['creating', 'deleting'])->orWhereIn('pending_operation', ['update', 'restart']))->get() as $v) {
            $add('vpc', $v->id, match (true) {
                $v->status === 'creating' => 'Creating', $v->status === 'deleting' => 'Deleting', $v->pending_operation === 'restart' => 'Restarting', default => 'Updating'
            }." VPC {$v->name}", "/vpcs/{$v->id}", $v->updated_at);
        }
        foreach ($this->scoped('public_ips', $org, $allowed, 'network')->where(fn ($q) => $q->whereNotNull('public_ips.pending_operation')->orWhere('public_ips.status', 'acquiring'))
            ->get(['public_ips.id', 'public_ips.address', 'public_ips.status', 'public_ips.pending_operation', 'public_ips.updated_at']) as $ip) {
            $what = match (true) {
                $ip->status === 'acquiring' => 'Acquiring a public IP',
                $ip->pending_operation === 'release' => 'Releasing '.($ip->address ?? 'a public IP'),
                $ip->pending_operation === 'disable_nat' => 'Turning off static NAT on '.($ip->address ?? 'a public IP'),
                default => 'Updating '.($ip->address ?? 'a public IP'),
            };
            $add('public_ip', $ip->id, $what, "/public-ips/{$ip->id}", $ip->updated_at);
        }
        foreach ($this->scoped('load_balancers', $org, $allowed, 'public_ip')->where(fn ($q) => $q->whereNotNull('load_balancers.provider_job_id')->orWhereNotNull('load_balancers.stickiness_job_id'))
            ->get(['load_balancers.id', 'load_balancers.name', 'load_balancers.status', 'load_balancers.public_ip_id', 'load_balancers.updated_at']) as $lb) {
            $add('load_balancer', $lb->id, ($lb->status === 'deleting' ? 'Deleting' : ($lb->status === 'active' ? 'Updating' : 'Setting up'))." load balancer {$lb->name}", "/public-ips/{$lb->public_ip_id}", $lb->updated_at);
        }
        foreach ($this->scoped('network_acl_lists', $org, $allowed, 'vpc')->whereNotNull('provider_job_id')->get(['network_acl_lists.id', 'network_acl_lists.name', 'network_acl_lists.status', 'network_acl_lists.vpc_id', 'network_acl_lists.updated_at']) as $l) {
            $add('acl_list', $l->id, ($l->status === 'deleting' ? 'Deleting' : 'Creating')." ACL list {$l->name}", "/vpcs/{$l->vpc_id}?tab=acl-lists", $l->updated_at);
        }
        foreach ($this->scoped('vpn_gateways', $org, $allowed, 'vpc')->whereNotNull('provider_job_id')->get(['vpn_gateways.id', 'vpn_gateways.status', 'vpn_gateways.vpc_id', 'vpn_gateways.updated_at']) as $g) {
            $add('vpn_gateway', $g->id, $g->status === 'deleting' ? 'Turning off a VPN gateway' : 'Turning on a VPN gateway', "/vpcs/{$g->vpc_id}?tab=vpn", $g->updated_at);
        }
        foreach ($this->scoped('vpn_connections', $org, $allowed, 'vpc')->whereNotNull('provider_job_id')->get(['vpn_connections.id', 'vpn_connections.status', 'vpn_connections.vpc_id', 'vpn_connections.updated_at']) as $c) {
            $add('vpn_connection', $c->id, match ($c->status) {
                'deleting' => 'Deleting a VPN connection', 'resetting' => 'Resetting a VPN connection', default => 'Connecting a VPN'
            }, "/vpcs/{$c->vpc_id}?tab=vpn", $c->updated_at);
        }
        foreach ($this->scoped('private_gateways', $org, $allowed, 'vpc')->whereNotNull('provider_job_id')->get(['private_gateways.id', 'private_gateways.status', 'private_gateways.vpc_id', 'private_gateways.ip_address', 'private_gateways.updated_at']) as $g) {
            $add('private_gateway', $g->id, ($g->status === 'deleting' ? 'Deleting' : 'Adding')." private gateway {$g->ip_address}", "/vpcs/{$g->vpc_id}?tab=private-gateways", $g->updated_at);
        }
        foreach ($this->scoped('remote_access_vpns', $org, $allowed, 'owner')->whereNotNull('provider_job_id')->get(['remote_access_vpns.id', 'remote_access_vpns.status', 'remote_access_vpns.network_id', 'remote_access_vpns.vpc_id', 'remote_access_vpns.updated_at']) as $v) {
            $add('remote_access_vpn', $v->id, $v->status === 'deleting' ? 'Turning off remote access VPN' : 'Turning on remote access VPN',
                $v->vpc_id !== null ? "/vpcs/{$v->vpc_id}?tab=vpn" : "/networks/{$v->network_id}", $v->updated_at);
        }
        foreach (DB::table('vpn_users')->where('organization_id', $org)->whereNotNull('provider_job_id')->get(['id', 'username', 'status', 'updated_at']) as $u) {
            $add('vpn_user', $u->id, ($u->status === 'removing' ? 'Removing VPN user ' : 'Adding VPN user ').$u->username, '/vpn-users', $u->updated_at);
        }
        foreach ($this->scoped('kubernetes_clusters', $org, $allowed)->where(fn ($q) => $q->whereNotNull('provider_job_id')->orWhere(fn ($p) => $p->where('status', 'provisioning')->whereNull('provider_cluster_id')))
            ->get(['id', 'name', 'pending_operation', 'updated_at']) as $c) {
            $add('kubernetes', $c->id, match ($c->pending_operation) {
                'start' => 'Starting', 'stop' => 'Stopping', 'delete' => 'Deleting', 'scale', 'autoscale' => 'Scaling', 'upgrade' => 'Upgrading', default => 'Creating',
            }." cluster {$c->name}", "/kubernetes/{$c->id}", $c->updated_at);
        }
        foreach ($this->scoped('buckets', $org, $allowed)->where('status', 'creating')->get(['id', 'name', 'updated_at']) as $b) {
            $add('bucket', $b->id, "Creating bucket {$b->name}", "/buckets/{$b->id}", $b->updated_at);
        }
        usort($tasks, static fn (array $a, array $b): int => strcmp($b['since'], $a['since']));

        return $tasks;
    }

    /**
     * How a task that stopped running ended: its resource's failure message, or none (it worked or is gone).
     *
     * @param  list<string>|null  $allowed
     * @return array{ok: bool, message: string|null}|null null: not one of this organization's resources
     */
    private function outcome(string $org, ?array $allowed, string $key): ?array
    {
        [$kind, $id] = array_pad(explode(':', $key, 2), 2, '');
        if (! Str::isUuid($id)) {
            return null;
        }
        $row = match ($kind) {
            'machine' => $this->machines($org, $allowed)->where('id', $id)->first(['status', 'failure_message']),
            'machine_iso' => $this->machines($org, $allowed)->where('id', $id)->first(['iso_failure as failure_message']),
            'machine_backups' => $this->machines($org, $allowed)->where('id', $id)->first(['backup_failure as failure_message']),
            'backup' => $this->scoped('backups', $org, $allowed, 'machine')->where('backups.id', $id)->first(['backups.failure_message']),
            'volume' => $this->scoped('volumes', $org, $allowed)->where('id', $id)->first(['status', 'failure_message']),
            'snapshot' => $this->scoped('snapshots', $org, $allowed)->where('id', $id)->first(['status', 'failure_message']),
            'network' => $this->scoped('networks', $org, $allowed)->where('id', $id)->first(['failure_message']),
            'vpc' => $this->scoped('vpcs', $org, $allowed)->where('id', $id)->first(['status', 'failure_message']),
            'public_ip' => $this->scoped('public_ips', $org, $allowed, 'network')->where('public_ips.id', $id)->first(['public_ips.status', 'public_ips.failure_message']),
            'vpn_gateway' => $this->scoped('vpn_gateways', $org, $allowed, 'vpc')->where('vpn_gateways.id', $id)->first(['vpn_gateways.status', 'vpn_gateways.failure_message']),
            'vpn_connection' => $this->scoped('vpn_connections', $org, $allowed, 'vpc')->where('vpn_connections.id', $id)->first(['vpn_connections.status', 'vpn_connections.failure_message']),
            'private_gateway' => $this->scoped('private_gateways', $org, $allowed, 'vpc')->where('private_gateways.id', $id)->first(['private_gateways.status', 'private_gateways.failure_message']),
            'remote_access_vpn' => $this->scoped('remote_access_vpns', $org, $allowed, 'owner')->where('remote_access_vpns.id', $id)->first(['remote_access_vpns.status', 'remote_access_vpns.failure_message']),
            'vpn_user' => DB::table('vpn_users')->where('organization_id', $org)->where('id', $id)->first(['status', 'failure_message']),
            'acl_list' => $this->scoped('network_acl_lists', $org, $allowed, 'vpc')->where('network_acl_lists.id', $id)->first(['network_acl_lists.status', 'network_acl_lists.failure_message']),
            'load_balancer' => $this->scoped('load_balancers', $org, $allowed, 'public_ip')->where('load_balancers.id', $id)->first(['load_balancers.status', 'load_balancers.failure_message']),
            'kubernetes' => $this->scoped('kubernetes_clusters', $org, $allowed)->where('id', $id)->first(['status', 'failure_message']),
            'bucket' => $this->scoped('buckets', $org, $allowed)->where('id', $id)->first(['status', 'failure_message']),
            default => null,
        };
        if ($row === null) {
            return null;
        }
        $message = $row->failure_message ?? null;
        $ok = $message === null && ($row->status ?? null) !== 'failed';

        return ['ok' => $ok, 'message' => $ok ? null : ($message ?? 'The cloud reported an error.')];
    }

    /**
     * Moves the busy resources along (the same reads their pages make), a few per request.
     *
     * @param  list<string>|null  $allowed
     */
    private function settle(string $org, ?array $allowed): void
    {
        $left = self::SETTLE_LIMIT;
        $each = function (iterable $rows, callable $settle) use (&$left): void {
            foreach ($rows as $row) {
                if ($left-- <= 0) {
                    return;
                }
                try {
                    $settle($row);
                } catch (Throwable $exception) {
                    report($exception);   // the sync commands try again
                }
            }
        };
        $machineIds = $this->machines($org, $allowed)->where(fn ($q) => $q->whereIn('status', ['provisioning', 'starting', 'stopping', 'rebooting', 'destroying', 'resizing'])
            ->orWhereIn('iso_status', ['attaching', 'detaching'])->orWhereNotNull('backup_job_id')->orWhereNotNull('provider_job_id')
            ->orWhereIn('id', DB::table('backups')->whereNotNull('provider_job_id')->select('machine_id')))->pluck('id');
        $each(Machine::query()->whereIn('id', $machineIds)->get(), function (Machine $m): void {
            $m = app(Machines::class)->refresh($m);
            $m = app(MachineIsos::class)->settle($m);
            app(MachineBackups::class)->settle($m);
        });
        $each(Volume::query()->whereIn('id', $this->scoped('volumes', $org, $allowed)->whereIn('status', ['creating', 'attaching', 'detaching', 'deleting', 'resizing'])->select('id'))->get(),
            fn (Volume $v) => app(Volumes::class)->refresh($v));
        $each(Snapshot::query()->whereIn('id', $this->scoped('snapshots', $org, $allowed)->whereNotNull('pending_operation')->select('id'))->get(), fn (Snapshot $s) => app(Snapshots::class)->refresh($s));
        $each(Network::query()->whereIn('id', $this->scoped('networks', $org, $allowed)->whereNotNull('pending_operation')->select('id'))->get(), fn (Network $n) => app(Networks::class)->refresh($n));
        $each(Vpc::query()->whereIn('id', $this->scoped('vpcs', $org, $allowed)->where(fn ($q) => $q->whereIn('status', ['creating', 'deleting'])->orWhereNotNull('pending_operation'))->select('id'))->get(), fn (Vpc $v) => app(Vpcs::class)->refresh($v));
        $each(PublicIp::query()->whereIn('id', $this->scoped('public_ips', $org, $allowed, 'network')->where(fn ($q) => $q->whereNotNull('public_ips.pending_operation')->orWhere('public_ips.status', 'acquiring'))
            ->select('public_ips.id'))->get(), fn (PublicIp $ip) => app(PublicIps::class)->settle($ip));
        $each(NetworkAclList::query()->whereIn('id', $this->scoped('network_acl_lists', $org, $allowed, 'vpc')->whereNotNull('network_acl_lists.provider_job_id')->select('network_acl_lists.id'))->get(),
            fn (NetworkAclList $l) => app(NetworkAcls::class)->settleList($l));
        $each(VpnGateway::query()->whereIn('id', $this->scoped('vpn_gateways', $org, $allowed, 'vpc')->whereNotNull('vpn_gateways.provider_job_id')->select('vpn_gateways.id'))->get(),
            fn (VpnGateway $g) => app(Vpns::class)->settleGateway($g));
        $each(VpnConnection::query()->whereIn('id', $this->scoped('vpn_connections', $org, $allowed, 'vpc')->whereNotNull('vpn_connections.provider_job_id')->select('vpn_connections.id'))->get(),
            fn (VpnConnection $c) => app(Vpns::class)->settleConnection($c));
        $each(PrivateGateway::query()->whereIn('id', $this->scoped('private_gateways', $org, $allowed, 'vpc')->whereNotNull('private_gateways.provider_job_id')->select('private_gateways.id'))->get(),
            fn (PrivateGateway $g) => app(PrivateGateways::class)->settle($g));
        $each(RemoteAccessVpn::query()->whereIn('id', $this->scoped('remote_access_vpns', $org, $allowed, 'owner')->whereNotNull('remote_access_vpns.provider_job_id')->select('remote_access_vpns.id'))->get(),
            fn (RemoteAccessVpn $v) => app(RemoteAccessVpns::class)->settle($v));
        $each(VpnUser::query()->where('organization_id', $org)->whereNotNull('provider_job_id')->get(), fn (VpnUser $u) => app(RemoteAccessVpns::class)->settleUser($u));
        $each(LoadBalancer::query()->whereIn('id', $this->scoped('load_balancers', $org, $allowed, 'public_ip')->where(fn ($q) => $q->whereNotNull('load_balancers.provider_job_id')->orWhereNotNull('load_balancers.stickiness_job_id'))->select('load_balancers.id'))->get(),
            fn (LoadBalancer $lb) => app(LoadBalancers::class)->settle($lb));
        $each(KubernetesCluster::query()->whereIn('id', $this->scoped('kubernetes_clusters', $org, $allowed)->whereNotNull('provider_job_id')->select('id'))->get(),
            fn (KubernetesCluster $c) => app(ClusterSync::class)->refresh($c));
        $each(Bucket::query()->whereIn('id', $this->scoped('buckets', $org, $allowed)->where('status', 'creating')->select('id'))->get(), fn (Bucket $b) => app(Buckets::class)->refresh($b));
    }

    /** @param  list<string>|null  $allowed */
    private function machines(string $org, ?array $allowed): Builder
    {
        return $this->scoped('machines', $org, $allowed);
    }

    /**
     * A table's rows in the organization, narrowed to the member's projects (through the machine, network or public IP
     * they belong to when the table has no project of its own).
     *
     * shortcut: reads the resource modules' tables directly, like the dashboard; a contract if they leave this database.
     *
     * @param  list<string>|null  $allowed
     */
    private function scoped(string $table, string $org, ?array $allowed, ?string $via = null): Builder
    {
        $query = DB::table($table)->where("{$table}.organization_id", $org);
        if ($allowed === null) {
            return $query;
        }

        return match ($via) {
            'machine' => $query->whereIn("{$table}.machine_id", DB::table('machines')->whereIn('project_id', $allowed)->select('id')),
            'network' => $query->whereIn("{$table}.network_id", DB::table('networks')->whereIn('project_id', $allowed)->select('id')),
            'owner' => $query->where(fn ($q) => $q->whereIn("{$table}.network_id", DB::table('networks')->whereIn('project_id', $allowed)->select('id'))
                ->orWhereIn("{$table}.vpc_id", DB::table('vpcs')->whereIn('project_id', $allowed)->select('id'))),
            'vpc' => $query->whereIn("{$table}.vpc_id", DB::table('vpcs')->whereIn('project_id', $allowed)->select('id')),
            'public_ip' => $query->whereIn("{$table}.public_ip_id", DB::table('public_ips')->whereIn('network_id', DB::table('networks')->whereIn('project_id', $allowed)->select('id'))->select('id')),
            default => $query->whereIn("{$table}.project_id", $allowed),
        };
    }
}
