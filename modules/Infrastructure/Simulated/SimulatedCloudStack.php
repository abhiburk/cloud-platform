<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Simulated;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Modules\Infrastructure\Cidr;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\AutoscaleCondition;
use Modules\Infrastructure\Contracts\AutoscaleCounter;
use Modules\Infrastructure\Contracts\AutoscaleGroup;
use Modules\Infrastructure\Contracts\AutoscaleMember;
use Modules\Infrastructure\Contracts\AutoscalePolicy;
use Modules\Infrastructure\Contracts\Backup;
use Modules\Infrastructure\Contracts\Bucket;
use Modules\Infrastructure\Contracts\Capabilities;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\ComputeOffering;
use Modules\Infrastructure\Contracts\CreateAutoscaleGroup;
use Modules\Infrastructure\Contracts\CreateBucket;
use Modules\Infrastructure\Contracts\CreateKubernetesCluster;
use Modules\Infrastructure\Contracts\DeployVirtualMachine;
use Modules\Infrastructure\Contracts\ImageStatus;
use Modules\Infrastructure\Contracts\ImageUpload;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Contracts\KubernetesCluster;
use Modules\Infrastructure\Contracts\KubernetesNode;
use Modules\Infrastructure\Contracts\KubernetesVersion;
use Modules\Infrastructure\Contracts\Network;
use Modules\Infrastructure\Contracts\NetworkOffering;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Contracts\PublicIp;
use Modules\Infrastructure\Contracts\RegisterImage;
use Modules\Infrastructure\Contracts\Snapshot;
use Modules\Infrastructure\Contracts\Template;
use Modules\Infrastructure\Contracts\VirtualMachine;
use Modules\Infrastructure\Contracts\VirtualMachineMetrics;
use Modules\Infrastructure\Contracts\VmNic;
use Modules\Infrastructure\Contracts\Volume;
use Modules\Infrastructure\Contracts\Vpc;
use Modules\Infrastructure\Contracts\VpnCustomerGateway;
use Modules\Infrastructure\Contracts\Zone;
use stdClass;

/**
 * A stand-in CloudStack (design pack §5). Its own tables hold zones, templates, offerings, machines and async jobs.
 * Every change is a job that finishes `jobSeconds` after it starts; a job is settled when it is next read (job() or
 * virtualMachine()), so no worker is needed and tests move time with the clock. `failNext()` makes the next job of an
 * operation fail, to exercise error screens.
 */
final readonly class SimulatedCloudStack implements CloudProvider
{
    /** Fixed-size disk offerings (volume plans), by id: their size in GB. */
    public const array FIXED_DISKS = ['do-ssd-50' => 50, 'do-ssd-100' => 100];

    /** The built-in default_deny ACL list's id here (default_allow is a tier without a list). */
    public const string DEFAULT_DENY_ACL = '00000000-0000-4000-8000-00000000dead';

    private const string FAIL_KEY = 'simulated-cloudstack.fail-next.';

    public function __construct(private ConnectionInterface $db, private Cache $cache, private int $jobSeconds, private ?string $account = null, private ?string $project = null) {}

    public function ensureAccount(string $name): string
    {
        $this->db->table('sim_accounts')->insertOrIgnore(['name' => $name, 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $name;
    }

    /** Source NAT addresses have no row of their own here: their id is the network's (or VPC's) with a prefix. */
    public function sourceNatIpId(?string $networkId, ?string $vpcId = null): ?string
    {
        $owner = $vpcId !== null ? $this->db->table('sim_vpcs')->where('id', $vpcId)->first() : ($networkId === null ? null : $this->db->table('sim_networks')->where('id', $networkId)->first());

        if ($owner === null || $owner->source_nat_ip === null) {
            return null;
        }
        // As CloudStack: the outbound address is an IP of the network (or VPC) with an id of its own.
        $column = $vpcId !== null ? 'vpc_id' : 'network_id';
        $found = $this->db->table('sim_public_ips')->where($column, $vpcId ?? $networkId)->where('address', $owner->source_nat_ip)->value('id');
        if (is_string($found)) {
            return $found;
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_public_ips')->insert(['id' => $id, $column => $vpcId ?? $networkId, 'address' => $owner->source_nat_ip, 'state' => 'Allocated',
            'account' => $owner->account ?? null, 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $id;
    }

    public function createRemoteAccessVpn(string $publicIpId, ?string $ipRange): AsyncJob
    {
        $address = $this->sourceNatAddress($publicIpId) ?? throw new ProviderError('Remote access VPN runs on a source NAT address.');
        if ($this->db->table('sim_remote_access_vpns')->where('public_ip_id', $publicIpId)->whereIn('state', ['Added', 'Running'])->exists()) {
            throw new ProviderError('Remote access VPN is already on for this address.');
        }
        $this->db->table('sim_remote_access_vpns')->updateOrInsert(['public_ip_id' => $publicIpId], ['public_ip' => $address, 'account' => $this->account, 'ip_range' => $ipRange ?? '10.1.2.1-10.1.2.8',
            'preshared_key' => Str::random(24), 'state' => 'Added', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_ravpn', null, $publicIpId);
    }

    public function remoteAccessVpn(string $publicIpId): ?array
    {
        $this->settle($this->pendingJobIds($publicIpId, 'resource_id'));
        $v = $this->db->table('sim_remote_access_vpns')->where('public_ip_id', $publicIpId)->whereIn('state', ['Added', 'Running'])->first();

        return $v === null ? null : ['preshared_key' => $v->preshared_key, 'ip_range' => $v->ip_range, 'public_ip' => $v->public_ip, 'state' => $v->state];
    }

    public function deleteRemoteAccessVpn(string $publicIpId): AsyncJob
    {
        if (! $this->db->table('sim_remote_access_vpns')->where('public_ip_id', $publicIpId)->whereIn('state', ['Added', 'Running'])->exists()) {
            throw new ProviderError('Remote access VPN is not on for this address.');
        }

        return $this->startJob('delete_ravpn', null, $publicIpId);
    }

    public function addVpnUser(string $username, #[\SensitiveParameter] string $password): AsyncJob
    {
        if ($this->db->table('sim_vpn_users')->where('account', $this->account)->where('username', $username)->whereIn('state', ['Add', 'Active'])->exists()) {
            throw new ProviderError('There is already a VPN user with this name.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_vpn_users')->insert(['id' => $id, 'account' => $this->account, 'username' => $username, 'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_user_ravpn', null, $id);
    }

    public function removeVpnUser(string $username): AsyncJob
    {
        $id = $this->db->table('sim_vpn_users')->where('account', $this->account)->where('username', $username)->where('state', 'Active')->value('id') ?? throw new ProviderError('Unknown VPN user.');

        return $this->startJob('remove_user_ravpn', null, (string) $id);
    }

    private function sourceNatAddress(string $publicIpId): ?string
    {
        $ip = $this->db->table('sim_public_ips')->where('id', $publicIpId)->first();
        if ($ip === null) {
            return null;
        }
        $nat = $ip->vpc_id !== null ? $this->db->table('sim_vpcs')->where('id', $ip->vpc_id)->value('source_nat_ip') : $this->db->table('sim_networks')->where('id', $ip->network_id)->value('source_nat_ip');

        return $nat === $ip->address ? $ip->address : null;
    }

    public function hasAccount(string $name): bool
    {
        return $this->db->table('sim_accounts')->where('name', $name)->exists();
    }

    public function hasProject(string $projectId): bool
    {
        return $this->db->table('sim_projects')->where('id', $projectId)->exists();
    }

    public function ensureProject(string $name, string $displayText): string
    {
        if ($this->account === null) {
            throw new ProviderError('A project belongs to an account: act for one first.');
        }
        $found = $this->db->table('sim_projects')->where('account', $this->account)->where('name', $name)->value('id');
        if (is_string($found)) {
            return $found;
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_projects')->insert(['id' => $id, 'name' => $name, 'account' => $this->account, 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $id;
    }

    public function joinProject(string $projectId): void
    {
        // The simulator checks no membership.
    }

    public function deleteProject(string $projectId): void
    {
        foreach (['sim_virtual_machines', 'sim_volumes', 'sim_networks', 'sim_vpcs', 'sim_public_ips'] as $table) {
            // Deleted things stay as rows here (Destroy, Destroyed, Expunging…): only live ones keep a project.
            if ($this->db->table($table)->where('project_id', $projectId)->whereNotIn('state', ['Destroy', 'Destroyed', 'Expunging', 'Expunged', 'Released'])->exists()) {
                throw new ProviderError('The project still holds resources.');
            }
        }
        $this->db->table('sim_projects')->where('id', $projectId)->delete();
    }

    public function renameProject(string $projectId, string $name, string $displayText): void
    {
        $this->db->table('sim_projects')->where('id', $projectId)->update(['name' => $name, 'updated_at' => $this->now()]);
    }

    public function forProject(string $projectId): CloudProvider
    {
        if (! $this->db->table('sim_projects')->where('id', $projectId)->exists()) {
            throw new ProviderError("Unknown project {$projectId}.");
        }

        return new self($this->db, $this->cache, $this->jobSeconds, $this->account, $projectId);
    }

    public function forAccount(string $account): CloudProvider
    {
        if (! $this->db->table('sim_accounts')->where('name', $account)->exists()) {
            throw new ProviderError("Unknown account {$account}.");
        }

        return new self($this->db, $this->cache, $this->jobSeconds, $account);
    }

    /** Make the next job of this operation (deploy, start, stop, reboot, destroy) fail with this message. */
    public function failNext(string $operation, string $message = 'Insufficient capacity in this zone.'): void
    {
        $this->cache->put(self::FAIL_KEY.$operation, $message, 3600);
    }

    public function capabilities(): Capabilities
    {
        // As CloudStack: offerings for sizes and disks, templates per zone, isolated networks, VM snapshots.
        return new Capabilities('offerings', 'disk_offerings', true, ['isolated'], true, false);
    }

    /** The simulator's two domains: ROOT and one below it (as a reseller's). */
    private const array DOMAINS = ['sim-domain-root' => ['ROOT', '/', null], 'sim-domain-jeev' => ['jeev', 'ROOT/jeev', 'sim-domain-root']];

    public function inventory(InventoryKind $kind, ?string $domainId = null): array
    {
        if ($domainId !== null && ! isset(self::DOMAINS[$domainId])) {
            return [];   // a domain this cloud does not have: nothing is visible
        }
        $zones = $this->db->table('sim_zones')->orderBy('name')->get();
        $item = static fn (string $id, string $name, array $details = []): InventoryItem => new InventoryItem($id, $name, $details);

        return match ($kind) {
            InventoryKind::Zones => array_values($zones->map(static fn (stdClass $z): InventoryItem => $item($z->id, $z->name, ['Code' => $z->code, 'Network' => 'Advanced']))->all()),
            InventoryKind::PrimaryStorage => array_values($zones->flatMap(static fn (stdClass $z): array => [
                $item("ps-{$z->code}-ssd", "ceph-ssd-{$z->code}", ['Zone' => $z->name, 'Type' => 'RBD', 'Tags' => 'ssd', 'Capacity' => '40 TB']),
                $item("ps-{$z->code}-hdd", "zfs-hdd-{$z->code}", ['Zone' => $z->name, 'Type' => 'NetworkFilesystem', 'Tags' => 'hdd', 'Capacity' => '120 TB']),
            ])->all()),
            InventoryKind::ObjectStorage => [$item('os-minio-1', 'minio-mumbai', ['Provider' => 'MinIO', 'URL' => 'https://s3.sim.local'])],
            InventoryKind::Domains => (array_map(static fn (string $id, array $d): InventoryItem => $item($id, $d[0], ['Path' => $d[1]]),
                array_keys($visible = array_filter(self::DOMAINS, static fn (array $d, string $id): bool => $domainId === null || $id === $domainId || $d[2] === $domainId, ARRAY_FILTER_USE_BOTH)), $visible)),
            InventoryKind::ComputeOfferings => (array_map(static fn (ComputeOffering $o): InventoryItem => $item($o->id, $o->name,
                ['Code' => $o->code, 'CPU' => (string) $o->cpu, 'Memory' => ($o->memoryMb / 1024).' GB', 'Root disk' => $o->diskGb > 0 ? "{$o->diskGb} GB" : 'from template']), $this->computeOfferings())),
            InventoryKind::DiskOfferings => [$item('do-ssd', 'SSD (custom size)', ['Tags' => 'ssd', 'Size' => 'custom', 'IOPS' => '3000']),
                ...array_map(fn (string $id): InventoryItem => $item($id, 'SSD '.self::FIXED_DISKS[$id].' GB', ['Tags' => 'ssd', 'Size' => self::FIXED_DISKS[$id].' GB']), array_keys(self::FIXED_DISKS)),
                $item('do-hdd', 'HDD (custom size)', ['Tags' => 'hdd', 'Size' => 'custom', 'IOPS' => '500'])],
            InventoryKind::NetworkOfferings => array_values($this->db->table('sim_network_offerings')->orderBy('name')->get()
                ->map(static fn (stdClass $o): InventoryItem => $item($o->id, $o->name, ['Code' => $o->code, 'Type' => $o->guest_type, 'Services' => implode(', ', (array) json_decode((string) $o->services, true))]))->all()),
            InventoryKind::SharedNetworks => array_values($this->db->table('sim_networks')->join('sim_zones', 'sim_zones.id', '=', 'sim_networks.zone_id')->where('guest_type', 'Shared')
                ->orderBy('sim_networks.name')->get(['sim_networks.id', 'sim_networks.name', 'sim_networks.cidr', 'sim_zones.name as zone'])
                ->map(static fn (stdClass $n): InventoryItem => $item($n->id, $n->name, ['Zone' => $n->zone, 'CIDR' => $n->cidr]))->all()),
            InventoryKind::VpcOfferings => [$item('vpc-default', 'Default VPC offering', ['Services' => 'Dhcp, Dns, SourceNat, StaticNat, NetworkACL, Lb'])],
            InventoryKind::Templates => array_values($this->db->table('sim_templates')->join('sim_zones', 'sim_zones.id', '=', 'sim_templates.zone_id')->orderBy('sim_templates.name')
                ->get(['sim_templates.id', 'sim_templates.name', 'sim_templates.os_family', 'sim_templates.min_disk_gb', 'sim_zones.name as zone'])
                ->map(static fn (stdClass $t): InventoryItem => $item($t->id, $t->name, ['Zone' => $t->zone, 'OS' => $t->os_family, 'Min disk' => "{$t->min_disk_gb} GB"]))->all()),
            InventoryKind::Isos => [$item('iso-sysrescue', 'SystemRescue 11', ['OS' => 'linux', 'Bootable' => 'yes'])],
            InventoryKind::VmSettings => array_map(static fn (string $key, array $values): InventoryItem => $item($key, $key, ['Values' => implode(', ', $values) ?: 'free text']),
                array_keys(self::DETAIL_OPTIONS), self::DETAIL_OPTIONS),
            InventoryKind::BackupOfferings => [$item('bo-daily', 'Daily backup (7 kept)', ['Provider' => 'dummy'])],
        };
    }

    public function zones(): array
    {
        return array_values($this->db->table('sim_zones')->orderBy('name')->get()->map(static fn (stdClass $z): Zone => new Zone($z->id, $z->code, $z->name))->all());
    }

    public function templates(string $zoneId): array
    {
        return array_values($this->db->table('sim_templates')->where('zone_id', $zoneId)->orderBy('name')->get()
            ->map(static fn (stdClass $t): Template => new Template($t->id, $t->name, $t->os_family, (int) $t->min_disk_gb))->all());
    }

    public function computeOfferings(): array
    {
        return array_values($this->db->table('sim_compute_offerings')->orderBy('cpu')->orderBy('memory_mb')->get()
            ->map(static fn (stdClass $o): ComputeOffering => new ComputeOffering($o->id, $o->code, $o->name, (int) $o->cpu, (int) $o->memory_mb, (int) $o->disk_gb))->all());
    }

    public function deployVirtualMachine(DeployVirtualMachine $request): AsyncJob
    {
        return $this->db->transaction(function () use ($request): AsyncJob {
            $template = $this->db->table('sim_templates')->where('id', $request->templateId)->where('zone_id', $request->zoneId)->first();
            // A customer's own template or ISO (ready); an ISO needs the empty boot disk's offering.
            $own = $template === null ? $this->db->table('sim_images')->where('id', $request->templateId)->where('zone_id', $request->zoneId)->where('state', 'Ready')->first() : null;
            if ($own !== null) {
                if ($own->kind === 'iso' && $request->isoDiskOfferingId === null) {
                    throw new ProviderError('A machine from an ISO needs a disk offering for its boot disk.');
                }
                $template = (object) ['id' => $own->id, 'name' => $own->name, 'os_family' => 'linux', 'min_disk_gb' => 1];
            }
            $offering = $this->db->table('sim_compute_offerings')->where('id', $request->computeOfferingId)->first();
            if ($template === null || $offering === null) {
                throw new ProviderError('Unknown zone, template or compute offering.');
            }
            // An offering without a disk takes the boot disk size at deploy (CloudStack rootdisksize), never below the template's.
            $rootGb = (int) $offering->disk_gb === 0 ? ($request->rootDiskGb ?? throw new ProviderError('Give the boot disk size for this compute offering.')) : null;
            if ($rootGb !== null && $rootGb < (int) $template->min_disk_gb) {
                throw new ProviderError("The boot disk must be at least {$template->min_disk_gb} GB for this template.");
            }
            // CloudStack takes user data base64-encoded, at most 32 KB of it.
            if ($request->userData !== null && strlen(base64_encode($request->userData)) > 32768) {
                throw new ProviderError('The startup script is too large (at most 32 KB once encoded).');
            }
            $privateIp = $this->nextPrivateIp();
            if ($request->networkId !== null) {
                $network = $this->db->table('sim_networks')->where('id', $request->networkId)->lockForUpdate()->first();
                if ($network === null || $network->zone_id !== $request->zoneId || $network->state === 'Destroyed') {
                    throw new ProviderError('The network is not in this zone or no longer exists.');
                }
                // The first machine implements the network: its virtual router starts and takes the source NAT address.
                // An L2 network has no router: implemented, no source NAT, and the machine gets no address from the cloud.
                if ($network->state === 'Allocated') {
                    $this->db->table('sim_networks')->where('id', $network->id)->update(['state' => 'Implemented', 'updated_at' => $this->now(),
                        'source_nat_ip' => $network->guest_type === 'L2' ? null : $this->freePublicIp($request->zoneId)]);
                }
                $privateIp = $network->guest_type === 'L2' ? null : $this->freeAddressIn($network->id, $network->cidr, $network->gateway);
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_virtual_machines')->insert(['account' => $this->account, 'project_id' => $this->project,
                'id' => $id, 'name' => $request->name, 'state' => 'Starting', 'zone_id' => $request->zoneId, 'template_id' => $request->templateId,
                'compute_offering_id' => $request->computeOfferingId, 'ssh_public_key' => $request->sshPublicKey, 'network_id' => $request->networkId, 'user_data' => $request->userData,
                // A public IPv4 comes later: an IP acquired on the network, pointed at the machine by static NAT (as CloudStack).
                'public_ip' => null, 'private_ip' => $privateIp,
                'created_at' => $this->now(), 'updated_at' => $this->now(),
            ]);
            if ($rootGb !== null) {
                $this->db->table('sim_volumes')->insert(['account' => $this->account, 'project_id' => $this->project, 'id' => (string) Str::uuid7(), 'name' => "ROOT-{$request->name}", 'type' => 'ROOT', 'state' => 'Ready', 'zone_id' => $request->zoneId,
                    'size_gb' => $rootGb, 'virtual_machine_id' => $id, 'device_id' => 0, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
            }

            foreach ($request->securityGroupIds as $groupId) {
                $this->db->table('sim_vm_security_groups')->insert(['virtual_machine_id' => $id, 'security_group_id' => $groupId]);
            }

            return $this->startJob('deploy', $id);
        });
    }

    public function startVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->transition($virtualMachineId, 'start', ['Stopped'], 'Starting');
    }

    public function stopVirtualMachine(string $virtualMachineId, bool $forced = false): AsyncJob
    {
        return $this->transition($virtualMachineId, 'stop', $forced ? ['Running', 'Starting', 'Error'] : ['Running'], 'Stopping');
    }

    public function rebootVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->transition($virtualMachineId, 'reboot', ['Running'], null);
    }

    public function destroyVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->transition($virtualMachineId, 'destroy', ['Running', 'Stopped', 'Error'], null);
    }

    public function virtualMachine(string $virtualMachineId): ?VirtualMachine
    {
        $this->settle($this->pendingJobIds($virtualMachineId));
        $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first();

        $root = $vm === null ? null : $this->db->table('sim_volumes')->where('virtual_machine_id', $vm->id)->where('type', 'ROOT')->value('id');

        return $vm === null ? null : new VirtualMachine($vm->id, $vm->name, $vm->state, $vm->zone_id, $vm->template_id, $vm->compute_offering_id, $vm->public_ip, $vm->private_ip, $vm->network_id,
            $root === null ? null : (string) $root);
    }

    /**
     * Believable figures without storing anything: each machine gets its own steady level from its id, waves over
     * minutes and hours, and a busy hour a day. Counters grow with time at a rate that always stays above zero, so they
     * only go up (as a real machine's do between reboots).
     */
    public function virtualMachineMetrics(string $virtualMachineId): ?VirtualMachineMetrics
    {
        $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first();
        if ($vm === null || $vm->state !== 'Running') {
            return null;
        }
        $memoryKbs = (int) $this->db->table('sim_compute_offerings')->where('id', $vm->compute_offering_id)->value('memory_mb') * 1024;
        $rootGb = $this->db->table('sim_volumes')->where('virtual_machine_id', $vm->id)->where('type', 'ROOT')->value('size_gb');
        $seed = crc32($vm->id);
        $phase = ($seed % 628) / 100;
        $t = (float) Date::now()->getTimestamp();
        $busy = ((int) ($t / 3600) + $seed % 24) % 24 === 20 ? 30.0 : 0.0;
        $cpu = 10 + $seed % 25 + 12 * sin($t / 1800 + $phase) + 6 * sin($t / 420 + 2 * $phase) + $busy;
        $used = 0.45 + ($seed % 20) / 100 + 0.05 * sin($t / 7200 + $phase);
        // ∫ rate·(1 + 0.55·cos(t/p + φ) + 0.25·cos(t/p₂ + 2φ)) dt: busier and quieter over hours, a little jitter on top;
        // the rate never drops below 0.2·rate, so the counter only grows.
        $counter = static fn (float $rate, float $period): int => (int) ($rate * $t + 0.55 * $rate * $period * sin($t / $period + $phase)
            + 0.25 * $rate * ($period / 7) * sin($t / ($period / 7) + 2 * $phase));

        return new VirtualMachineMetrics(
            round(max(0.5, min(99.5, $cpu)), 2), $memoryKbs, (int) ($memoryKbs * (1 - $used)),
            $counter(200 + $seed % 300, 5400), $counter(400 + $seed % 500, 7200), $counter(60 + $seed % 100, 4800), $counter(25 + $seed % 50, 6600),
            $rootGb === null ? null : (int) ($rootGb * (0.25 + ($seed % 40) / 100) * 1024 ** 3),
        );
    }

    public function kubernetesVersions(?string $zoneId = null): array
    {
        return array_values($this->db->table('sim_kubernetes_versions')->when($zoneId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('zone_id')->orWhere('zone_id', $zoneId)))
            ->orderBy('semantic_version')->get()->map(static fn (object $v): KubernetesVersion => new KubernetesVersion((string) $v->id, (string) $v->name, (string) $v->semantic_version,
                (int) $v->min_cpu, (int) $v->min_memory_mb, (bool) $v->supports_ha, (bool) $v->supports_autoscaling, $v->state === 'Enabled', true, $v->zone_id))->all());
    }

    public function kubernetesClusters(): array
    {
        $ids = $this->db->table('sim_kubernetes_clusters')->where('state', '!=', 'Destroyed')->when($this->account !== null, fn ($q) => $q->where('account', $this->account))
            ->orderBy('created_at')->pluck('id');

        return array_values(array_filter($ids->map(fn (mixed $id): ?KubernetesCluster => $this->kubernetesCluster((string) $id))->all()));
    }

    public function kubernetesCluster(string $clusterId): ?KubernetesCluster
    {
        $this->settle($this->pendingJobIds($clusterId, 'resource_id'));
        $c = $this->db->table('sim_kubernetes_clusters')->where('id', $clusterId)->where('state', '!=', 'Destroyed')->first();
        if ($c === null) {
            return null;
        }
        $version = $this->db->table('sim_kubernetes_versions')->where('id', $c->version_id)->first();
        $ip = $c->public_ip_id === null ? null : $this->db->table('sim_public_ips')->where('id', $c->public_ip_id)->value('address');
        $nodes = $this->db->table('sim_virtual_machines')->where('kubernetes_cluster_id', $c->id)->where('state', '!=', 'Destroyed')->orderBy('created_at')->get()
            ->map(static fn (object $vm): KubernetesNode => new KubernetesNode((string) $vm->id, (string) $vm->name, (string) $vm->state, $vm->kubernetes_role === 'control' ? 'control' : 'worker',
                $vm->private_ip, $vm->compute_offering_id))->all();

        return new KubernetesCluster((string) $c->id, (string) $c->name, (string) $c->state, (string) $c->zone_id, (string) $c->version_id, $version?->name, (int) $c->workers,
            (int) $c->control_nodes, (string) $c->compute_offering_id, $c->network_id, $c->public_ip_id, is_string($ip) ? $ip : null, is_string($ip) ? "https://{$ip}:6443/" : null,
            (bool) $c->autoscaling, $c->min_size === null ? null : (int) $c->min_size, $c->max_size === null ? null : (int) $c->max_size, $c->keypair, array_values($nodes));
    }

    public function createKubernetesCluster(CreateKubernetesCluster $request): AsyncJob
    {
        $version = $this->db->table('sim_kubernetes_versions')->where('id', $request->versionId)->where('state', 'Enabled')->first() ?? throw new ProviderError('Unknown or disabled Kubernetes version.');
        $offering = $this->db->table('sim_compute_offerings')->where('id', $request->computeOfferingId)->first() ?? throw new ProviderError('Unknown compute offering.');
        if ((int) $offering->cpu < (int) $version->min_cpu || (int) $offering->memory_mb < (int) $version->min_memory_mb) {
            throw new ProviderError("Kubernetes {$version->name} needs at least {$version->min_cpu} vCPU and {$version->min_memory_mb} MB per node.");
        }
        if ($request->controlNodes > 1 && ! (bool) $version->supports_ha) {
            throw new ProviderError('This Kubernetes version does not support HA.');
        }
        if (! $this->db->table('sim_zones')->where('id', $request->zoneId)->exists() || $request->workers < 1) {
            throw new ProviderError('Unknown zone, or no worker nodes.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_kubernetes_clusters')->insert(['id' => $id, 'account' => $this->account, 'project_id' => $this->project, 'name' => $request->name, 'state' => 'Starting',
            'zone_id' => $request->zoneId, 'version_id' => $request->versionId, 'compute_offering_id' => $request->computeOfferingId, 'workers' => $request->workers,
            'control_nodes' => $request->controlNodes, 'network_id' => $request->networkId, 'keypair' => $request->sshPublicKey === null ? null : 'key-'.substr(sha1($request->sshPublicKey), 0, 8), 'root_disk_gb' => $request->rootDiskGb,
            'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('create_kubernetes', null, $id);
    }

    public function startKubernetesCluster(string $clusterId): AsyncJob
    {
        return $this->kubernetesJob($clusterId, 'start_kubernetes', ['Stopped'], 'Starting');
    }

    public function stopKubernetesCluster(string $clusterId): AsyncJob
    {
        return $this->kubernetesJob($clusterId, 'stop_kubernetes', ['Running'], 'Stopping');
    }

    public function deleteKubernetesCluster(string $clusterId): AsyncJob
    {
        return $this->kubernetesJob($clusterId, 'delete_kubernetes', ['Running', 'Stopped', 'Error', 'Alert'], 'Destroying');
    }

    public function scaleKubernetesCluster(string $clusterId, ?int $workers = null, ?string $computeOfferingId = null, array $removeNodeIds = [],
        ?bool $autoscaling = null, ?int $minSize = null, ?int $maxSize = null): AsyncJob
    {
        if ($autoscaling === true && ($minSize === null || $maxSize === null || $minSize < 1 || $maxSize < $minSize)) {
            throw new ProviderError('Autoscaling needs a minimum of at least 1 and a maximum not below it.');
        }

        return $this->kubernetesJob($clusterId, 'scale_kubernetes', ['Running'], 'Scaling', array_filter(['workers' => $workers, 'offering' => $computeOfferingId,
            'remove' => $removeNodeIds === [] ? null : $removeNodeIds], static fn (mixed $v): bool => $v !== null)
            + ($autoscaling === null ? [] : ['autoscaling' => $autoscaling, 'min' => $minSize, 'max' => $maxSize]));
    }

    public function upgradeKubernetesCluster(string $clusterId, string $versionId): AsyncJob
    {
        if (! $this->db->table('sim_kubernetes_versions')->where('id', $versionId)->where('state', 'Enabled')->exists()) {
            throw new ProviderError('Unknown or disabled Kubernetes version.');
        }

        return $this->kubernetesJob($clusterId, 'upgrade_kubernetes', ['Running'], 'Upgrading', ['version' => $versionId]);
    }

    public function buckets(): array
    {
        return array_values($this->db->table('sim_buckets')->where('account', $this->account)->where('state', '!=', 'Deleted')
            ->when($this->project !== null, fn ($q) => $q->where('project_id', $this->project))->orderBy('name')->get()->map(fn (stdClass $b): Bucket => $this->toBucket($b))->all());
    }

    public function bucket(string $bucketId): ?Bucket
    {
        $b = $this->db->table('sim_buckets')->where('id', $bucketId)->where('state', '!=', 'Deleted')->first();

        return $b === null ? null : $this->toBucket($b);
    }

    public function createBucket(CreateBucket $request): AsyncJob
    {
        if (! preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $request->name)) {
            throw new ProviderError('Invalid bucket name.');
        }
        if ($this->db->table('sim_buckets')->where('name', $request->name)->where('state', '!=', 'Deleted')->exists()) {
            throw new ProviderError("A bucket named {$request->name} already exists in the object store.");
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_buckets')->where('name', $request->name)->delete();   // a deleted one's name is free again
        $this->db->table('sim_buckets')->insert(['id' => $id, 'account' => $this->account, 'project_id' => $this->project, 'name' => $request->name,
            'object_store_id' => $request->objectStoreId, 'quota_gb' => $request->quotaGb, 'policy' => $request->policy, 'versioning' => $request->versioning,
            'state' => 'Creating', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('create_bucket', null, $id);
    }

    public function updateBucket(string $bucketId, ?int $quotaGb = null, ?string $policy = null, ?bool $versioning = null): void
    {
        $this->bucket($bucketId) ?? throw new ProviderError('Unknown bucket.');
        $this->db->table('sim_buckets')->where('id', $bucketId)->update(array_filter(['quota_gb' => $quotaGb, 'policy' => $policy, 'versioning' => $versioning,
            'updated_at' => $this->now()], static fn (mixed $v): bool => $v !== null));
    }

    public function deleteBucket(string $bucketId): void
    {
        $b = $this->db->table('sim_buckets')->where('id', $bucketId)->where('state', '!=', 'Deleted')->first() ?? throw new ProviderError('Unknown bucket.');
        if ((int) $b->size_bytes > 0) {
            throw new ProviderError('The bucket is not empty: delete its objects first.');
        }
        $this->db->table('sim_buckets')->where('id', $bucketId)->update(['state' => 'Deleted', 'updated_at' => $this->now()]);
    }

    public function bucketCredentials(string $bucketId): ?array
    {
        $b = $this->db->table('sim_buckets')->where('id', $bucketId)->first();

        // One pair per account, as CloudStack's object store user.
        return $b === null ? null : ['access_key' => 'SIM'.strtoupper(substr(hash('sha256', 'access:'.$b->account), 0, 17)), 'secret_key' => substr(hash('sha256', 'secret:'.$b->account), 0, 40)];
    }

    /** Development: what a bucket holds (as if objects were uploaded or deleted). */
    public function simulateBucketSize(string $bucketId, int $bytes): void
    {
        $this->db->table('sim_buckets')->where('id', $bucketId)->update(['size_bytes' => max(0, $bytes), 'updated_at' => $this->now()]);
    }

    private function toBucket(stdClass $b): Bucket
    {
        return new Bucket((string) $b->id, (string) $b->name, (string) $b->state, (int) $b->size_bytes, $b->quota_gb === null ? null : (int) $b->quota_gb,
            (string) $b->policy, (bool) $b->versioning, false, false, $b->state === 'Created' ? "https://s3.sim.local/{$b->name}" : null, (string) $b->object_store_id);
    }

    /** The counters the simulated cloud offers (as CloudStack's virtual routers). */
    public const array COUNTERS = ['sim-cpu' => ['VM CPU - average percentage', 'CPU'], 'sim-memory' => ['VM Memory - average percentage', 'MEMORY'],
        'sim-rx' => ['Public Network - mbps received per vm', 'VIRTUALROUTER'], 'sim-tx' => ['Public Network - mbps transmit per vm', 'VIRTUALROUTER'],
        'sim-lb' => ['Load Balancer - average connections per vm', 'VIRTUALROUTER']];

    public function autoscaleGroup(string $groupId): ?AutoscaleGroup
    {
        $g = $this->db->table('sim_autoscale_groups')->where('id', $groupId)->first();
        if ($g === null) {
            return null;
        }
        $members = $this->db->table('sim_virtual_machines')->where('autoscale_group_id', $groupId)->where('state', '!=', 'Destroyed')->orderBy('created_at')->get()
            ->map(static fn (stdClass $vm): AutoscaleMember => new AutoscaleMember((string) $vm->id, (string) $vm->name, (string) $vm->state, $vm->private_ip === null ? null : (string) $vm->private_ip));
        $policies = array_map(static fn (array $p): AutoscalePolicy => new AutoscalePolicy((string) $p['action'], (string) $p['name'], (int) $p['duration'], (int) $p['quiet'],
            array_values(array_map(static fn (array $c): AutoscaleCondition => new AutoscaleCondition((string) $c['counter'], (string) $c['operator'], (int) $c['threshold'], (string) $c['id']), $p['conditions'])),
            (string) $p['id']), (array) json_decode((string) ($g->policies ?? '[]'), true));

        return new AutoscaleGroup((string) $g->id, (string) $g->name, (string) $g->state, (int) $g->min_members, (int) $g->max_members, (int) $g->interval_seconds,
            (string) $g->lb_rule_id, array_values($policies), array_values($members->all()));
    }

    public function autoscaleCounters(string $provider): array
    {
        $out = [];
        foreach (self::COUNTERS as $id => [$name, $source]) {
            $out[] = new AutoscaleCounter($id, $name, $source, $provider);
        }

        return $out;
    }

    public function createAutoscaleGroup(CreateAutoscaleGroup $request): string
    {
        if (! $this->db->table('sim_load_balancers')->where('id', $request->lbRuleId)->where('state', '!=', 'Revoked')->exists()) {
            throw new ProviderError('Unknown load balancer rule.');
        }
        if ($request->minMembers < 0 || $request->maxMembers < max(1, $request->minMembers)) {
            throw new ProviderError('The maximum must be at least the minimum, and at least 1.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_autoscale_groups')->insert(['id' => $id, 'account' => $this->account, 'project_id' => $this->project, 'name' => $request->name, 'state' => 'enabled',
            'min_members' => $request->minMembers, 'max_members' => $request->maxMembers, 'interval_seconds' => $request->intervalSeconds, 'lb_rule_id' => $request->lbRuleId,
            'zone_id' => $request->zoneId, 'network_id' => $request->networkId, 'template_id' => $request->templateId, 'compute_offering_id' => $request->computeOfferingId,
            'policies' => self::policiesJson($request->policies), 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        $this->simulateAutoscaleMembers($id, $request->minMembers);   // CloudStack starts the minimum at once

        return $id;
    }

    public function setAutoscaleGroupEnabled(string $groupId, bool $enabled): void
    {
        $this->autoscaleGroup($groupId) ?? throw new ProviderError('Unknown autoscale group.');
        $this->db->table('sim_autoscale_groups')->where('id', $groupId)->update(['state' => $enabled ? 'enabled' : 'disabled', 'updated_at' => $this->now()]);
    }

    public function updateAutoscaleGroup(string $groupId, int $minMembers, int $maxMembers, int $intervalSeconds, array $policies): void
    {
        $group = $this->autoscaleGroup($groupId) ?? throw new ProviderError('Unknown autoscale group.');
        if ($maxMembers < max(1, $minMembers)) {
            throw new ProviderError('The maximum must be at least the minimum, and at least 1.');
        }
        $this->db->table('sim_autoscale_groups')->where('id', $groupId)->update(['min_members' => $minMembers, 'max_members' => $maxMembers, 'interval_seconds' => $intervalSeconds,
            'policies' => self::policiesJson($policies), 'updated_at' => $this->now()]);
        $this->simulateAutoscaleMembers($groupId, max($minMembers, min($maxMembers, count($group->members))));   // kept within the new bounds
    }

    /** @param  list<AutoscalePolicy>  $policies */
    private static function policiesJson(array $policies): string
    {
        $actions = array_map(static fn (AutoscalePolicy $p): string => $p->action, $policies);
        if (! in_array('ScaleUp', $actions, true) || ! in_array('ScaleDown', $actions, true)) {
            throw new ProviderError('An autoscale group needs at least one scale-up and one scale-down policy.');
        }
        foreach ($policies as $p) {
            foreach ($p->conditions as $c) {
                isset(self::COUNTERS[$c->counterId]) || throw new ProviderError("Unknown counter {$c->counterId}.");
            }
        }

        return (string) json_encode(array_map(static fn (AutoscalePolicy $p): array => ['id' => (string) Str::uuid7(), 'action' => $p->action, 'name' => $p->name,
            'duration' => $p->durationSeconds, 'quiet' => $p->quietSeconds, 'conditions' => array_map(static fn (AutoscaleCondition $c): array => ['id' => (string) Str::uuid7(),
                'counter' => $c->counterId, 'operator' => $c->operator, 'threshold' => $c->threshold], $p->conditions)], $policies));
    }

    public function deleteAutoscaleGroup(string $groupId): void
    {
        $this->db->table('sim_virtual_machines')->where('autoscale_group_id', $groupId)->update(['state' => 'Destroyed', 'updated_at' => $this->now()]);
        $this->db->table('sim_load_balancer_members')->whereIn('virtual_machine_id', $this->db->table('sim_virtual_machines')->where('autoscale_group_id', $groupId)->select('id'))->delete();
        $this->db->table('sim_autoscale_groups')->where('id', $groupId)->delete();
    }

    /**
     * Development: what the group's policies would do under load: its members become `$count` (within its bounds) at
     * once, joining or leaving its load balancer. Returns the count before and after.
     *
     * @return array{from: int, to: int}
     */
    public function simulateAutoscaleMembers(string $groupId, int $count): array
    {
        $g = $this->db->table('sim_autoscale_groups')->where('id', $groupId)->first() ?? throw new ProviderError('Unknown autoscale group.');
        $target = max((int) $g->min_members, min((int) $g->max_members, $count));
        $live = fn () => $this->db->table('sim_virtual_machines')->where('autoscale_group_id', $groupId)->where('state', '!=', 'Destroyed');
        $from = $live()->count();
        $network = $this->db->table('sim_networks')->where('id', $g->network_id)->first();
        for ($have = $from; $have < $target; $have++) {
            $vm = (string) Str::uuid7();
            $this->db->table('sim_virtual_machines')->insert(['account' => $g->account, 'project_id' => $g->project_id, 'id' => $vm,
                'name' => 'autoScaleVm-'.Str::slug((string) $g->name).'-'.substr($vm, -4), 'state' => 'Running', 'zone_id' => $g->zone_id, 'template_id' => $g->template_id,
                'compute_offering_id' => $g->compute_offering_id, 'network_id' => $g->network_id, 'public_ip' => null,
                'private_ip' => $network === null ? $this->nextPrivateIp() : $this->freeAddressIn((string) $g->network_id, $network->cidr, $network->gateway),
                'autoscale_group_id' => $groupId, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
            $this->db->table('sim_load_balancer_members')->insertOrIgnore(['load_balancer_id' => $g->lb_rule_id, 'virtual_machine_id' => $vm]);
        }
        foreach ($live()->orderByDesc('created_at')->limit(max(0, $from - $target))->pluck('id') as $vm) {
            $this->db->table('sim_virtual_machines')->where('id', $vm)->update(['state' => 'Destroyed', 'updated_at' => $this->now()]);
            $this->db->table('sim_load_balancer_members')->where('virtual_machine_id', $vm)->delete();
        }

        return ['from' => $from, 'to' => $target];
    }

    public function publicIpRules(string $publicIpId): array
    {
        $vmNames = $this->db->table('sim_virtual_machines')->pluck('name', 'id')->all();

        return [
            'firewall' => array_values($this->db->table('sim_firewall_rules')->where('public_ip_id', $publicIpId)->where('state', '!=', 'Revoked')->orderBy('start_port')->get()
                ->map(static fn (stdClass $r): array => ['protocol' => (string) $r->protocol, 'start_port' => $r->start_port === null ? null : (int) $r->start_port,
                    'end_port' => $r->end_port === null ? null : (int) $r->end_port, 'cidrs' => (string) $r->cidrs])->all()),
            'port_forwarding' => array_values($this->db->table('sim_port_forwarding_rules')->where('public_ip_id', $publicIpId)->where('state', '!=', 'Revoked')->orderBy('public_start')->get()
                ->map(static fn (stdClass $r): array => ['protocol' => (string) $r->protocol, 'public_start' => (int) $r->public_start, 'public_end' => (int) $r->public_end,
                    'private_start' => (int) $r->private_start, 'private_end' => (int) $r->private_end, 'virtual_machine_id' => (string) $r->virtual_machine_id,
                    'virtual_machine_name' => isset($vmNames[$r->virtual_machine_id]) ? (string) $vmNames[$r->virtual_machine_id] : null])->all()),
            'load_balancing' => array_values($this->db->table('sim_load_balancers')->where('public_ip_id', $publicIpId)->where('state', '!=', 'Revoked')->get()
                ->map(fn (stdClass $r): array => ['name' => (string) $r->name, 'algorithm' => (string) $r->algorithm, 'protocol' => (string) $r->protocol, 'public_port' => (int) $r->public_port,
                    'private_port' => (int) $r->private_port, 'virtual_machine_ids' => array_values(array_map('strval',
                        $this->db->table('sim_load_balancer_members')->where('load_balancer_id', $r->id)->pluck('virtual_machine_id')->all()))])->all()),
        ];
    }

    /**
     * The rules CloudStack keeps on a cluster's IP: the API (6443) and SSH to the nodes open in the firewall, SSH
     * port 2222 + n forwarded to each node, and with HA the API balanced across the control nodes.
     */
    private function kubernetesRules(string $clusterId): void
    {
        $cluster = $this->db->table('sim_kubernetes_clusters')->where('id', $clusterId)->first();
        if ($cluster === null || $cluster->public_ip_id === null) {
            return;
        }
        $ip = (string) $cluster->public_ip_id;
        $now = $this->now();
        foreach (['sim_firewall_rules', 'sim_port_forwarding_rules', 'sim_load_balancers'] as $table) {
            $this->db->table($table)->where('public_ip_id', $ip)->delete();
        }
        $nodes = $this->db->table('sim_virtual_machines')->where('kubernetes_cluster_id', $clusterId)->where('state', '!=', 'Destroyed')->orderBy('kubernetes_role')->orderBy('created_at')->get();
        $rule = fn (string $table, array $row): bool => $this->db->table($table)->insert(['id' => (string) Str::uuid7(), 'public_ip_id' => $ip, 'state' => 'Active', 'created_at' => $now, 'updated_at' => $now, ...$row]);
        $rule('sim_firewall_rules', ['protocol' => 'tcp', 'start_port' => 6443, 'end_port' => 6443, 'cidrs' => '0.0.0.0/0']);
        $rule('sim_firewall_rules', ['protocol' => 'tcp', 'start_port' => 2222, 'end_port' => 2222 + max(0, $nodes->count() - 1), 'cidrs' => '0.0.0.0/0']);
        foreach ($nodes->values() as $i => $node) {
            $rule('sim_port_forwarding_rules', ['virtual_machine_id' => $node->id, 'protocol' => 'tcp', 'public_start' => 2222 + $i, 'public_end' => 2222 + $i, 'private_start' => 22, 'private_end' => 22]);
        }
        $control = $nodes->where('kubernetes_role', 'control');
        if ($control->count() > 1) {
            $lb = (string) Str::uuid7();
            $this->db->table('sim_load_balancers')->insert(['id' => $lb, 'public_ip_id' => $ip, 'name' => "{$cluster->name}-api", 'algorithm' => 'roundrobin', 'protocol' => 'tcp',
                'public_port' => 6443, 'private_port' => 6443, 'state' => 'Active', 'created_at' => $now, 'updated_at' => $now]);
            foreach ($control as $node) {
                $this->db->table('sim_load_balancer_members')->insert(['load_balancer_id' => $lb, 'virtual_machine_id' => $node->id]);
            }
        }
    }

    /**
     * Development: what the cluster autoscaler does under changing load. An autoscaling cluster's workers become
     * `$workers` (within its minimum and maximum) at once, outside any portal job, as Kubernetes adds and removes nodes
     * itself; the portal sees it on its next sync. Returns the workers before and after.
     *
     * @return array{from: int, to: int}
     */
    public function simulateAutoscaler(string $clusterId, int $workers): array
    {
        $cluster = $this->db->table('sim_kubernetes_clusters')->where('id', $clusterId)->first();
        if ($cluster === null || $cluster->state !== 'Running' || ! (bool) $cluster->autoscaling) {
            throw new ProviderError('Only a running cluster with autoscaling scales itself.');
        }
        $target = max((int) $cluster->min_size, min((int) $cluster->max_size, $workers));
        $now = $this->now();
        $live = fn () => $this->db->table('sim_virtual_machines')->where('kubernetes_cluster_id', $clusterId)->where('kubernetes_role', 'worker')->where('state', '!=', 'Destroyed');
        $from = $live()->count();
        for ($have = $from; $have < $target; $have++) {
            $this->kubernetesNode($cluster, (string) $cluster->network_id, 'worker');
        }
        foreach ($live()->orderByDesc('created_at')->limit(max(0, $from - $target))->pluck('id') as $idle) {
            $this->db->table('sim_virtual_machines')->where('id', $idle)->update(['state' => 'Destroyed', 'updated_at' => $now]);
        }
        $this->db->table('sim_kubernetes_clusters')->where('id', $clusterId)->update(['workers' => $target, 'updated_at' => $now]);
        $this->kubernetesRules($clusterId);

        return ['from' => $from, 'to' => $target];
    }

    public function kubernetesConfig(string $clusterId): ?string
    {
        $cluster = $this->kubernetesCluster($clusterId);

        return $cluster === null || $cluster->state !== 'Running' ? null
            : "apiVersion: v1\nkind: Config\nclusters:\n- name: {$cluster->name}\n  cluster:\n    server: {$cluster->endpoint}\ncontexts:\n- name: {$cluster->name}\n  context:\n    cluster: {$cluster->name}\n    user: admin\ncurrent-context: {$cluster->name}\n";
    }

    /**
     * @param  list<string>  $from  states the action starts from
     * @param  array<string, mixed>  $payload
     */
    private function kubernetesJob(string $clusterId, string $operation, array $from, string $during, array $payload = []): AsyncJob
    {
        return $this->db->transaction(function () use ($clusterId, $operation, $from, $during, $payload): AsyncJob {
            $this->settle($this->pendingJobIds($clusterId, 'resource_id'));
            $cluster = $this->db->table('sim_kubernetes_clusters')->where('id', $clusterId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown Kubernetes cluster.');
            if (! in_array($cluster->state, $from, true)) {
                throw new ProviderError("The cluster is {$cluster->state}; it can't do that now.");
            }
            $this->db->table('sim_kubernetes_clusters')->where('id', $clusterId)->update(['state' => $during, 'updated_at' => $this->now()]);
            if ($operation === 'scale_kubernetes' || $operation === 'upgrade_kubernetes') {
                // These end Running (or as they were on failure): the settle restores the state from the job.
                $payload['restore'] = $cluster->state;
            }

            return $this->startJob($operation, null, $clusterId, $payload === [] ? null : $payload);
        });
    }

    public function job(string $jobId): AsyncJob
    {
        $this->settle([$jobId]);
        $job = $this->db->table('sim_async_jobs')->where('id', $jobId)->first() ?? throw new ProviderError("Unknown job {$jobId}.");

        return new AsyncJob($job->id, $job->operation, $job->status, $job->virtual_machine_id, $job->error, $job->resource_id);
    }

    public function networkOfferings(): array
    {
        return array_values($this->db->table('sim_network_offerings')->where('guest_type', 'Isolated')->orderBy('name')->get()
            ->map(static fn (stdClass $o): NetworkOffering => new NetworkOffering($o->id, $o->code, $o->name, $o->description, array_values((array) json_decode($o->services, true)), (bool) $o->egress_default_allow))->all());
    }

    public function createL2Network(string $name, string $zoneId, string $offeringId): Network
    {
        if (! $this->db->table('sim_zones')->where('id', $zoneId)->exists() || ! $this->db->table('sim_network_offerings')->where('id', $offeringId)->where('guest_type', 'L2')->exists()) {
            throw new ProviderError('Unknown zone or L2 network offering.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_networks')->insert(['account' => $this->account, 'project_id' => $this->project, 'id' => $id, 'zone_id' => $zoneId, 'offering_id' => $offeringId, 'guest_type' => 'L2', 'name' => $name, 'cidr' => '', 'gateway' => '',
            'state' => 'Allocated', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->network($id) ?? throw new ProviderError('The network could not be created.');
    }

    public function createNetwork(string $name, string $zoneId, string $offeringId, string $cidr): Network
    {
        if (! $this->db->table('sim_zones')->where('id', $zoneId)->exists() || ! $this->db->table('sim_network_offerings')->where('id', $offeringId)->exists()) {
            throw new ProviderError('Unknown zone or network offering.');
        }
        [$base, $bits] = Cidr::parse($cidr) ?? throw new ProviderError('The range must be a private network (10/8, 172.16/12 or 192.168/16) from /16 to /28.');
        $id = (string) Str::uuid7();
        $this->db->table('sim_networks')->insert(['account' => $this->account, 'project_id' => $this->project, 'id' => $id, 'zone_id' => $zoneId, 'offering_id' => $offeringId, 'name' => $name, 'cidr' => long2ip($base).'/'.$bits,
            'gateway' => long2ip($base + 1), 'state' => 'Allocated', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->network($id) ?? throw new ProviderError('The network could not be created.');
    }

    public function network(string $networkId): ?Network
    {
        $this->settle($this->pendingJobIds($networkId, 'resource_id'));
        $n = $this->db->table('sim_networks')->where('id', $networkId)->first();

        return $n === null ? null : new Network($n->id, $n->name, $n->zone_id, $n->offering_id, $n->cidr, $n->gateway, $n->state, $n->source_nat_ip);
    }

    public function createVpc(string $name, string $zoneId, string $offeringId, string $cidr): AsyncJob
    {
        if (! $this->db->table('sim_zones')->where('id', $zoneId)->exists() || $offeringId !== 'vpc-default') {
            throw new ProviderError('Unknown zone or VPC offering.');
        }
        [$base, $bits] = Cidr::parse($cidr) ?? throw new ProviderError('The range must be a private network (10/8, 172.16/12 or 192.168/16) from /16 to /28.');
        $id = (string) Str::uuid7();
        $this->db->table('sim_vpcs')->insert(['account' => $this->account, 'project_id' => $this->project, 'id' => $id, 'zone_id' => $zoneId, 'offering_id' => $offeringId, 'name' => $name, 'cidr' => long2ip($base).'/'.$bits,
            'state' => 'Creating', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('create_vpc', null, $id);
    }

    public function assignBackupOffering(string $virtualMachineId, string $backupOfferingId): AsyncJob
    {
        $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first();
        if ($vm === null || $vm->state === 'Destroyed' || $vm->backup_offering_id !== null) {
            throw new ProviderError('The machine is unknown or already has a backup offering.');
        }

        return $this->startJob('assign_backup', null, $virtualMachineId, ['offering' => $backupOfferingId]);
    }

    public function removeBackupOffering(string $virtualMachineId): AsyncJob
    {
        if ($this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->value('backup_offering_id') === null) {
            throw new ProviderError('The machine has no backup offering.');
        }

        return $this->startJob('remove_backup', null, $virtualMachineId);
    }

    public function createBackupSchedule(string $virtualMachineId, string $interval): void
    {
        $this->settle($this->pendingJobIds($virtualMachineId, 'resource_id'));
        if ($this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->value('backup_offering_id') === null) {
            throw new ProviderError('Assign a backup offering first.');
        }
        $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->update(['backup_interval' => $interval, 'updated_at' => $this->now()]);
    }

    public function createBackup(string $virtualMachineId): AsyncJob
    {
        $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first();
        if ($vm === null || $vm->backup_offering_id === null) {
            throw new ProviderError('The machine has no backup offering.');
        }
        $id = (string) Str::uuid7();
        $size = max(1, (int) $this->db->table('sim_volumes')->where('virtual_machine_id', $virtualMachineId)->sum('size_gb'));
        $disks = $this->db->table('sim_volumes')->where('virtual_machine_id', $virtualMachineId)->get()
            ->map(fn (stdClass $v): array => ['id' => $v->id, 'type' => (int) $v->device_id === 0 ? 'ROOT' : 'DATADISK', 'size_gb' => (int) $v->size_gb, 'name' => $v->name])->values()->all();
        if (! collect($disks)->contains('type', 'ROOT')) {   // a size with its own disk: CloudStack still backs that disk up
            array_unshift($disks, ['id' => (string) Str::uuid7(), 'type' => 'ROOT', 'size_gb' => (int) ($this->db->table('sim_compute_offerings')->where('id', $vm->compute_offering_id)->value('disk_gb') ?: $size),
                'name' => "ROOT-{$vm->name}"]);
        }
        $this->db->table('sim_backups')->insert(['id' => $id, 'virtual_machine_id' => $virtualMachineId, 'size_gb' => $size, 'state' => 'BackingUp', 'volumes' => json_encode($disks),
            'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('create_backup', null, $id);
    }

    public function backups(string $virtualMachineId): array
    {
        $this->settle(array_values(array_map(strval(...), $this->db->table('sim_async_jobs')->where('status', 'pending')
            ->whereIn('resource_id', $this->db->table('sim_backups')->where('virtual_machine_id', $virtualMachineId)->select('id'))->pluck('id')->all())));

        return array_values($this->db->table('sim_backups')->where('virtual_machine_id', $virtualMachineId)->where('state', '!=', 'Removed')->orderBy('created_at')->get()
            ->map(fn (stdClass $b): Backup => new Backup($b->id, $virtualMachineId, $b->state, (int) $b->size_gb, new DateTimeImmutable((string) $b->created_at),
                array_values(array_map(static fn (array $v): array => ['id' => (string) $v['id'], 'type' => (string) $v['type'], 'size_gb' => (int) $v['size_gb']], (array) json_decode((string) ($b->volumes ?? '[]'), true)))))->all());
    }

    public function restoreBackupVolume(string $backupId, string $volumeId, string $virtualMachineId): AsyncJob
    {
        $backup = $this->db->table('sim_backups')->where('id', $backupId)->where('state', 'BackedUp')->first() ?? throw new ProviderError('Unknown backup.');
        $disk = collect((array) json_decode((string) ($backup->volumes ?? '[]'), true))->firstWhere('id', $volumeId) ?? throw new ProviderError('The backup has no such volume.');
        if (! in_array($this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->value('state'), ['Running', 'Stopped'], true)) {
            throw new ProviderError('The machine is not running or stopped.');
        }

        return $this->startJob('restore_bk_vol', $virtualMachineId, $backupId, ['volume' => $disk, 'vm' => $virtualMachineId]);
    }

    public function machineDataVolumes(string $virtualMachineId): array
    {
        return array_values($this->db->table('sim_volumes')->where('virtual_machine_id', $virtualMachineId)->where('device_id', '>', 0)->whereNotIn('state', ['Destroy', 'Expunged'])->get()
            ->map(fn (stdClass $v): Volume => new Volume($v->id, $v->name, $v->state, $v->zone_id, (int) $v->size_gb, $virtualMachineId, (int) $v->device_id))->all());
    }

    public function restoreBackup(string $backupId): AsyncJob
    {
        $backup = $this->db->table('sim_backups')->where('id', $backupId)->first();
        if ($backup === null || $backup->state !== 'BackedUp') {
            throw new ProviderError('Unknown backup.');
        }
        if ($this->db->table('sim_virtual_machines')->where('id', $backup->virtual_machine_id)->value('state') !== 'Stopped') {
            throw new ProviderError('Stop the machine before restoring a backup.');
        }

        return $this->startJob('restore_backup', null, $backupId);
    }

    public function deleteBackup(string $backupId): AsyncJob
    {
        if ($this->db->table('sim_backups')->where('id', $backupId)->value('state') !== 'BackedUp') {
            throw new ProviderError('Unknown backup.');
        }

        return $this->startJob('delete_backup', null, $backupId);
    }

    /** Seconds a registered image takes to download (or an uploaded one to arrive). */
    public const int IMAGE_READY_SECONDS = 8;

    public function registerImage(RegisterImage $request): string
    {
        if ($request->url === null || ! str_starts_with($request->url, 'http')) {
            throw new ProviderError('Give an http(s) URL to download from.');
        }

        return $this->insertImage($request, false);
    }

    public function imageUpload(RegisterImage $request): ImageUpload
    {
        $id = $this->insertImage($request, true);

        return new ImageUpload($id, "https://ssvm.simulated.test/upload/{$id}", base64_encode($id), hash('sha1', $id), $this->now()->addHour()->toIso8601ZuluString());
    }

    private function insertImage(RegisterImage $r, bool $uploaded): string
    {
        if (! $this->db->table('sim_zones')->where('id', $r->zoneId)->exists()) {
            throw new ProviderError('Unknown zone.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_images')->insert(['id' => $id, 'kind' => $r->kind, 'zone_id' => $r->zoneId, 'name' => $r->name, 'display_text' => $r->description, 'os_type_id' => $r->osTypeId,
            'format' => $r->format, 'account' => $this->account, 'project_id' => $this->project, 'uploaded' => $uploaded, 'state' => 'Downloading', 'size_gb' => 0,
            'ready_at' => $this->now()->addSeconds(self::IMAGE_READY_SECONDS), 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $id;
    }

    public function createTemplateFrom(string $from, string $sourceId, string $name, ?string $description, string $osTypeId, bool $passwordEnabled, bool $sshKeyEnabled): AsyncJob
    {
        if ($from === 'snapshot') {
            $s = $this->db->table('sim_snapshots')->where('id', $sourceId)->where('state', 'BackedUp')->first() ?? throw new ProviderError('Unknown or unfinished snapshot.');
            $volume = $this->db->table('sim_volumes')->where('id', $s->volume_id)->first();
        } else {
            $volume = $this->db->table('sim_volumes')->where('id', $sourceId)->first() ?? throw new ProviderError('Unknown volume.');
            if ($volume->virtual_machine_id !== null && $this->db->table('sim_virtual_machines')->where('id', $volume->virtual_machine_id)->value('state') !== 'Stopped') {
                throw new ProviderError('Stop the machine first: a template is made from a stopped machine\'s disk.');
            }
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_images')->insert(['id' => $id, 'kind' => 'template', 'zone_id' => $volume?->zone_id, 'name' => $name, 'display_text' => $description, 'os_type_id' => $osTypeId,
            'format' => 'QCOW2', 'account' => $this->account, 'project_id' => $this->project, 'uploaded' => false, 'state' => 'Downloading', 'size_gb' => 0,
            'ready_at' => $this->now()->addSeconds(self::IMAGE_READY_SECONDS), 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        $job = $this->startJob('create_template', null, $id);

        return new AsyncJob($job->id, $job->operation, $job->status, null, null, $id);
    }

    public function imageStatus(string $kind, string $imageId): ?ImageStatus
    {
        $this->settle($this->pendingJobIds($imageId, 'resource_id'));   // a template's create job decides first
        $i = $this->db->table('sim_images')->where('id', $imageId)->where('kind', $kind)->where('state', '!=', 'Removed')->first();
        if ($i === null) {
            return null;
        }
        if ($i->state === 'Downloading' && CarbonImmutable::parse($i->ready_at)->lte($this->now())) {
            $this->db->table('sim_images')->where('id', $imageId)->update(['state' => 'Ready', 'size_gb' => $kind === 'iso' ? 2 : 3, 'updated_at' => $this->now()]);
            $i = $this->db->table('sim_images')->where('id', $imageId)->first() ?? $i;
        }
        $ready = $i->state === 'Ready';

        return new ImageStatus($i->id, $ready, $ready ? 'Download Complete' : ($i->uploaded ? 'Waiting for the upload' : '50% Downloaded'), (int) $i->size_gb);
    }

    public function updateImage(string $kind, string $imageId, string $name, ?string $description, string $osTypeId): void
    {
        $this->db->table('sim_images')->where('id', $imageId)->update(['name' => $name, 'display_text' => $description, 'os_type_id' => $osTypeId, 'updated_at' => $this->now()]);
    }

    public function deleteImage(string $kind, string $imageId): AsyncJob
    {
        $this->db->table('sim_images')->where('id', $imageId)->update(['state' => 'Removed', 'updated_at' => $this->now()]);
        $job = $this->startJob('delete_image', null, $imageId);
        $this->db->table('sim_async_jobs')->where('id', $job->id)->update(['completes_at' => $this->now()]);   // nothing to wait for

        return $job;
    }

    public function osTypes(): array
    {
        return [['id' => 'os-ubuntu', 'name' => 'Ubuntu 24.04 LTS'], ['id' => 'os-debian', 'name' => 'Debian GNU/Linux 12 (64-bit)'], ['id' => 'os-windows', 'name' => 'Windows Server 2022 (64-bit)'],
            ['id' => 'os-other', 'name' => 'Other Linux (64-bit)']];
    }

    public function zoneHypervisor(string $zoneId): string
    {
        return 'KVM';
    }

    public function attachIso(string $isoId, string $virtualMachineId): AsyncJob
    {
        $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first();
        if ($vm === null || ! in_array($vm->state, ['Running', 'Stopped'], true)) {
            throw new ProviderError('ISOs attach to a running or stopped machine.');
        }
        if ($vm->iso_id !== null) {
            throw new ProviderError('The machine already has an ISO attached. Detach it first.');
        }

        return $this->startJob('attach_iso', null, $virtualMachineId, ['iso' => $isoId]);
    }

    public function detachIso(string $virtualMachineId): AsyncJob
    {
        if ($this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->value('iso_id') === null) {
            throw new ProviderError('No ISO is attached.');
        }

        return $this->startJob('detach_iso', null, $virtualMachineId);
    }

    public function acquirePublicIp(string $networkId): AsyncJob
    {
        return $this->db->transaction(function () use ($networkId): AsyncJob {
            $network = $this->db->table('sim_networks')->where('id', $networkId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown network.');
            if ($network->state === 'Destroyed' || $network->guest_type !== 'Isolated' || $network->vpc_id !== null) {
                throw new ProviderError('Public IPs are acquired on an isolated network that exists.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_public_ips')->insert(['account' => $this->account, 'project_id' => $this->project, 'id' => $id, 'network_id' => $networkId, 'address' => $this->freePublicIp($network->zone_id), 'state' => 'Allocating',
                'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('acquire_ip', null, $id);
        });
    }

    public function acquireVpcPublicIp(string $vpcId): AsyncJob
    {
        return $this->db->transaction(function () use ($vpcId): AsyncJob {
            $vpc = $this->db->table('sim_vpcs')->where('id', $vpcId)->lockForUpdate()->first();
            if ($vpc === null || $vpc->state !== 'Enabled') {
                throw new ProviderError('Public IPs are acquired on a VPC that is enabled.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_public_ips')->insert(['account' => $this->account, 'project_id' => $this->project, 'id' => $id, 'network_id' => null, 'vpc_id' => $vpcId, 'address' => $this->freePublicIp($vpc->zone_id), 'state' => 'Allocating',
                'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('acquire_ip', null, $id);
        });
    }

    /** A VPC IP joins the tier its first rule names (CloudStack: one tier per IP); other IPs keep their network. */
    private function bindToTier(stdClass $ip, ?string $networkId): stdClass
    {
        if ($ip->network_id !== null || ($ip->vpc_id ?? null) === null) {
            return $ip;
        }
        $tier = $networkId === null ? null : $this->db->table('sim_networks')->where('id', $networkId)->where('vpc_id', $ip->vpc_id)->first();
        if ($tier === null) {
            throw new ProviderError('Name the VPC tier (networkid) for a VPC IP\'s first rule.');
        }
        $this->db->table('sim_public_ips')->where('id', $ip->id)->update(['network_id' => $networkId, 'updated_at' => $this->now()]);
        $ip->network_id = $networkId;

        return $ip;
    }

    public function publicIp(string $publicIpId): ?PublicIp
    {
        $this->settle($this->pendingJobIds($publicIpId, 'resource_id'));
        $ip = $this->db->table('sim_public_ips')->where('id', $publicIpId)->first();

        return $ip === null ? null : new PublicIp($ip->id, $ip->address, $ip->state, $ip->virtual_machine_id);
    }

    public function enableStaticNat(string $publicIpId, string $virtualMachineId, string $networkId): void
    {
        $this->db->transaction(function () use ($publicIpId, $virtualMachineId, $networkId): void {
            $this->settle($this->pendingJobIds($publicIpId, 'resource_id'));
            $ip = $this->db->table('sim_public_ips')->where('id', $publicIpId)->lockForUpdate()->first();
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first();
            if ($ip === null || $ip->state !== 'Allocated') {
                throw new ProviderError('The IP is not allocated.');
            }
            $ip = $this->bindToTier($ip, $networkId);
            if ($vm === null || $vm->state === 'Destroyed' || $vm->network_id !== $ip->network_id || $networkId !== $ip->network_id) {
                throw new ProviderError('The machine must be on the IP\'s network.');
            }
            if ($ip->virtual_machine_id !== null || $vm->public_ip !== null) {
                throw new ProviderError('Static NAT is already enabled for this IP or machine.');
            }
            if ($this->db->table('sim_port_forwarding_rules')->where('public_ip_id', $publicIpId)->whereIn('state', ['Add', 'Active'])->exists()
                || $this->db->table('sim_load_balancers')->where('public_ip_id', $publicIpId)->whereIn('state', ['Add', 'Active'])->exists()) {
                throw new ProviderError('The IP has port forwarding or load balancing rules: no static NAT.');
            }
            $this->db->table('sim_public_ips')->where('id', $publicIpId)->update(['virtual_machine_id' => $virtualMachineId, 'updated_at' => $this->now()]);
            $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->update(['public_ip' => $ip->address, 'updated_at' => $this->now()]);
        });
    }

    public function disableStaticNat(string $publicIpId): AsyncJob
    {
        if ($this->db->table('sim_public_ips')->where('id', $publicIpId)->value('virtual_machine_id') === null) {
            throw new ProviderError('Static NAT is not enabled for this IP.');
        }

        return $this->startJob('disable_nat_ip', null, $publicIpId);
    }

    public function releasePublicIp(string $publicIpId): AsyncJob
    {
        $ip = $this->db->table('sim_public_ips')->where('id', $publicIpId)->first();
        if ($ip === null || $ip->state === 'Released') {
            throw new ProviderError('Unknown public IP.');
        }

        return $this->startJob('release_ip', null, $publicIpId);
    }

    public function createFirewallRule(string $publicIpId, string $protocol, ?int $startPort, ?int $endPort, array $cidrs): AsyncJob
    {
        $this->settle($this->pendingJobIds($publicIpId, 'resource_id'));
        if ($this->db->table('sim_public_ips')->where('id', $publicIpId)->value('state') !== 'Allocated') {
            throw new ProviderError('The IP is not allocated.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_firewall_rules')->insert(['id' => $id, 'public_ip_id' => $publicIpId, 'protocol' => $protocol, 'start_port' => $startPort, 'end_port' => $endPort ?? $startPort,
            'cidrs' => implode(',', $cidrs), 'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_firewall', null, $id);
    }

    public function createPortForwardingRule(string $publicIpId, string $protocol, int $publicStart, int $publicEnd, string $virtualMachineId, int $privateStart, int $privateEnd, ?string $networkId = null): AsyncJob
    {
        return $this->db->transaction(function () use ($publicIpId, $protocol, $publicStart, $publicEnd, $virtualMachineId, $privateStart, $privateEnd, $networkId): AsyncJob {
            $this->settle($this->pendingJobIds($publicIpId, 'resource_id'));
            $ip = $this->db->table('sim_public_ips')->where('id', $publicIpId)->lockForUpdate()->first();
            if ($ip === null || $ip->state !== 'Allocated') {
                throw new ProviderError('The IP is not allocated.');
            }
            if ($ip->virtual_machine_id !== null) {
                throw new ProviderError('Static NAT is enabled on this IP: no port forwarding.');
            }
            $ip = $this->bindToTier($ip, $networkId);
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first();
            if ($vm === null || $vm->state === 'Destroyed' || $vm->network_id !== $ip->network_id) {
                throw new ProviderError('The machine must be on the IP\'s network.');
            }
            if ($publicEnd - $publicStart !== $privateEnd - $privateStart) {
                throw new ProviderError('Public and private port ranges must be the same size.');
            }
            $overlap = $this->db->table('sim_port_forwarding_rules')->where('public_ip_id', $publicIpId)->where('protocol', $protocol)->whereIn('state', ['Add', 'Active'])
                ->where('public_start', '<=', $publicEnd)->where('public_end', '>=', $publicStart)->exists()
                || $this->db->table('sim_load_balancers')->where('public_ip_id', $publicIpId)->whereIn('state', ['Add', 'Active'])->whereBetween('public_port', [$publicStart, $publicEnd])->exists();
            if ($overlap) {
                throw new ProviderError('The public ports conflict with another rule on this IP.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_port_forwarding_rules')->insert(['id' => $id, 'public_ip_id' => $publicIpId, 'virtual_machine_id' => $virtualMachineId, 'protocol' => $protocol,
                'public_start' => $publicStart, 'public_end' => $publicEnd, 'private_start' => $privateStart, 'private_end' => $privateEnd, 'state' => 'Add',
                'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('add_forward', null, $id);
        });
    }

    public function createLoadBalancer(string $publicIpId, string $name, string $algorithm, string $protocol, int $publicPort, int $privatePort, ?string $networkId = null): AsyncJob
    {
        return $this->db->transaction(function () use ($publicIpId, $name, $algorithm, $protocol, $publicPort, $privatePort, $networkId): AsyncJob {
            $this->settle($this->pendingJobIds($publicIpId, 'resource_id'));
            $ip = $this->db->table('sim_public_ips')->where('id', $publicIpId)->lockForUpdate()->first();
            if ($ip === null || $ip->state !== 'Allocated' || $ip->virtual_machine_id !== null) {
                throw new ProviderError('Load balancers go on an allocated IP without static NAT.');
            }
            $ip = $this->bindToTier($ip, $networkId);
            $taken = $this->db->table('sim_load_balancers')->where('public_ip_id', $publicIpId)->whereIn('state', ['Add', 'Active'])->where('public_port', $publicPort)->exists()
                || $this->db->table('sim_port_forwarding_rules')->where('public_ip_id', $publicIpId)->whereIn('state', ['Add', 'Active'])
                    ->where('public_start', '<=', $publicPort)->where('public_end', '>=', $publicPort)->exists();
            if ($taken) {
                throw new ProviderError('The public port conflicts with another rule on this IP.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_load_balancers')->insert(['id' => $id, 'public_ip_id' => $publicIpId, 'name' => $name, 'algorithm' => $algorithm, 'protocol' => $protocol,
                'public_port' => $publicPort, 'private_port' => $privatePort, 'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('add_lb', null, $id);
        });
    }

    public function createStickinessPolicy(string $loadBalancerId, string $method, string $name, array $params): AsyncJob
    {
        return $this->db->transaction(function () use ($loadBalancerId, $method, $name, $params): AsyncJob {
            $this->settle($this->pendingJobIds($loadBalancerId, 'resource_id'));
            if ($this->db->table('sim_load_balancers')->where('id', $loadBalancerId)->lockForUpdate()->value('state') !== 'Active') {
                throw new ProviderError('Unknown load balancer.');
            }
            if (! in_array($method, ['LbCookie', 'AppCookie', 'SourceBased'], true)) {
                throw new ProviderError("Unknown stickiness method {$method}.");
            }
            if ($this->db->table('sim_lb_stickiness_policies')->where('load_balancer_id', $loadBalancerId)->whereIn('state', ['Add', 'Active'])->exists()) {
                throw new ProviderError('The load balancer already has a stickiness policy.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_lb_stickiness_policies')->insert(['id' => $id, 'load_balancer_id' => $loadBalancerId, 'method' => $method, 'name' => $name,
                'params' => json_encode((object) $params), 'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('add_stickiness', null, $id);
        });
    }

    public function deleteStickinessPolicy(string $policyId): AsyncJob
    {
        if ($this->db->table('sim_lb_stickiness_policies')->where('id', $policyId)->value('state') !== 'Active') {
            throw new ProviderError('Unknown stickiness policy.');
        }

        return $this->startJob('delete_stickiness', null, $policyId);
    }

    public function deleteLoadBalancer(string $loadBalancerId): AsyncJob
    {
        if (! in_array($this->db->table('sim_load_balancers')->where('id', $loadBalancerId)->value('state'), ['Add', 'Active'], true)) {
            throw new ProviderError('Unknown load balancer.');
        }

        return $this->startJob('delete_lb', null, $loadBalancerId);
    }

    public function assignToLoadBalancer(string $loadBalancerId, array $virtualMachineIds): AsyncJob
    {
        $this->settle($this->pendingJobIds($loadBalancerId, 'resource_id'));
        $lb = $this->db->table('sim_load_balancers')->where('id', $loadBalancerId)->first();
        if ($lb === null || $lb->state !== 'Active') {
            throw new ProviderError('The load balancer is not active.');
        }
        $network = $this->db->table('sim_public_ips')->where('id', $lb->public_ip_id)->value('network_id');
        $onNetwork = $this->db->table('sim_virtual_machines')->whereIn('id', $virtualMachineIds)->where('network_id', $network)->where('state', '!=', 'Destroyed')->count();
        if ($onNetwork !== count($virtualMachineIds)) {
            throw new ProviderError('The machines must be on the IP\'s network.');
        }

        return $this->startJob('assign_lb', null, $loadBalancerId, ['vms' => $virtualMachineIds]);
    }

    public function removeFromLoadBalancer(string $loadBalancerId, array $virtualMachineIds): AsyncJob
    {
        return $this->startJob('remove_lb', null, $loadBalancerId, ['vms' => $virtualMachineIds]);
    }

    public function updateNetworkAclList(string $listId, string $name, ?string $description): void
    {
        $this->db->table('sim_network_acl_lists')->where('id', $listId)->update(['name' => $name, 'updated_at' => $this->now()]);
    }

    public function updatePortForwardingRule(string $ruleId, string $virtualMachineId, int $privateStart, int $privateEnd): void
    {
        $this->db->table('sim_port_forwarding_rules')->where('id', $ruleId)->update(['virtual_machine_id' => $virtualMachineId, 'private_start' => $privateStart, 'private_end' => $privateEnd, 'updated_at' => $this->now()]);
    }

    public function updateNetworkAclRule(string $ruleId, int $number, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, string $action, string $direction, ?int $icmpType = null, ?int $icmpCode = null, ?string $reason = null): void
    {
        $listId = $this->db->table('sim_network_acl_rules')->where('id', $ruleId)->value('list_id');
        if ($this->db->table('sim_network_acl_rules')->where('list_id', $listId)->where('number', $number)->where('id', '!=', $ruleId)->whereIn('state', ['Add', 'Active'])->exists()) {
            throw new ProviderError("ACL item with number {$number} already exists in this list.");
        }
        $this->db->table('sim_network_acl_rules')->where('id', $ruleId)->update(['number' => $number, 'protocol' => $protocol, 'start_port' => $startPort, 'end_port' => $endPort ?? $startPort,
            'cidrs' => implode(',', $cidrs), 'action' => $action, 'direction' => $direction, 'updated_at' => $this->now()]);
    }

    public function updateLoadBalancer(string $loadBalancerId, string $name, string $algorithm): void
    {
        $this->db->table('sim_load_balancers')->where('id', $loadBalancerId)->update(['name' => $name, 'algorithm' => $algorithm, 'updated_at' => $this->now()]);
    }

    public function createNetworkAclList(string $vpcId, string $name): AsyncJob
    {
        if (! in_array($this->db->table('sim_vpcs')->where('id', $vpcId)->value('state'), ['Enabled', 'Creating'], true)) {
            throw new ProviderError('Unknown VPC.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_network_acl_lists')->insert(['id' => $id, 'vpc_id' => $vpcId, 'name' => $name, 'state' => 'Creating', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_acl_list', null, $id);
    }

    public function createNetworkAclRule(string $listId, int $number, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, string $action, string $direction, ?int $icmpType = null, ?int $icmpCode = null, ?string $reason = null): AsyncJob
    {
        $this->settle($this->pendingJobIds($listId, 'resource_id'));
        if ($this->db->table('sim_network_acl_lists')->where('id', $listId)->value('state') !== 'Ready') {
            throw new ProviderError('Unknown network ACL list.');
        }
        if ($this->db->table('sim_network_acl_rules')->where('list_id', $listId)->where('number', $number)->whereIn('state', ['Add', 'Active'])->exists()) {
            throw new ProviderError("ACL item with number {$number} already exists in this list.");
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_network_acl_rules')->insert(['id' => $id, 'list_id' => $listId, 'number' => $number, 'protocol' => $protocol, 'start_port' => $startPort, 'end_port' => $endPort ?? $startPort,
            'cidrs' => implode(',', $cidrs), 'action' => $action, 'direction' => $direction, 'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_acl', null, $id);
    }

    public function deleteNetworkAclRule(string $ruleId): AsyncJob
    {
        if (! in_array($this->db->table('sim_network_acl_rules')->where('id', $ruleId)->value('state'), ['Add', 'Active'], true)) {
            throw new ProviderError('Unknown network ACL rule.');
        }

        return $this->startJob('delete_acl', null, $ruleId);
    }

    public function createVpnGateway(string $vpcId): AsyncJob
    {
        return $this->db->transaction(function () use ($vpcId): AsyncJob {
            $vpc = $this->db->table('sim_vpcs')->where('id', $vpcId)->lockForUpdate()->first();
            if ($vpc === null || $vpc->state !== 'Enabled') {
                throw new ProviderError('The VPC is not enabled.');
            }
            if ($this->db->table('sim_vpn_gateways')->where('vpc_id', $vpcId)->whereIn('state', ['Add', 'Active'])->exists()) {
                throw new ProviderError('The VPC already has a VPN gateway.');
            }
            $id = (string) Str::uuid7();
            // The gateway uses the VPC's source NAT address, as CloudStack does.
            $this->db->table('sim_vpn_gateways')->insert(['id' => $id, 'vpc_id' => $vpcId, 'public_ip' => (string) ($vpc->source_nat_ip ?? $this->freePublicIp($vpc->zone_id)),
                'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('add_gw_vpn', null, $id);
        });
    }

    public function vpnGatewayAddress(string $gatewayId): ?string
    {
        $this->settle($this->pendingJobIds($gatewayId, 'resource_id'));
        $g = $this->db->table('sim_vpn_gateways')->where('id', $gatewayId)->first();

        return $g === null || $g->state === 'Removed' ? null : $g->public_ip;
    }

    public function deleteVpnGateway(string $gatewayId): AsyncJob
    {
        if ($this->db->table('sim_vpn_gateways')->where('id', $gatewayId)->value('state') !== 'Active') {
            throw new ProviderError('Unknown VPN gateway.');
        }
        if ($this->db->table('sim_vpn_connections')->where('gateway_id', $gatewayId)->where('state', '!=', 'Removed')->exists()) {
            throw new ProviderError('The gateway has VPN connections: delete them first.');
        }

        return $this->startJob('delete_gw_vpn', null, $gatewayId);
    }

    public function createVpnCustomerGateway(VpnCustomerGateway $gateway): AsyncJob
    {
        if (filter_var($gateway->gateway, FILTER_VALIDATE_IP) === false || $gateway->cidrs === [] || mb_strlen($gateway->presharedKey) < 8) {
            throw new ProviderError('A customer gateway needs a public IP, its networks and a pre-shared key.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_vpn_customer_gateways')->insert(['account' => $this->account, 'id' => $id, 'name' => $gateway->name, 'gateway' => $gateway->gateway, 'cidrs' => implode(',', $gateway->cidrs),
            'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_cgw_vpn', null, $id);
    }

    public function updateVpnCustomerGateway(string $customerGatewayId, VpnCustomerGateway $gateway): AsyncJob
    {
        if ($this->db->table('sim_vpn_customer_gateways')->where('id', $customerGatewayId)->value('state') !== 'Active') {
            throw new ProviderError('Unknown customer gateway.');
        }
        $this->db->table('sim_vpn_customer_gateways')->where('id', $customerGatewayId)->update(['name' => $gateway->name, 'gateway' => $gateway->gateway, 'cidrs' => implode(',', $gateway->cidrs),
            'updated_at' => $this->now()]);

        return $this->startJob('update_cgw_vpn', null, $customerGatewayId);
    }

    public function deleteVpnCustomerGateway(string $customerGatewayId): AsyncJob
    {
        if ($this->db->table('sim_vpn_customer_gateways')->where('id', $customerGatewayId)->value('state') !== 'Active') {
            throw new ProviderError('Unknown customer gateway.');
        }
        if ($this->db->table('sim_vpn_connections')->where('customer_gateway_id', $customerGatewayId)->where('state', '!=', 'Removed')->exists()) {
            throw new ProviderError('The customer gateway has VPN connections: delete them first.');
        }

        return $this->startJob('delete_cgw_vpn', null, $customerGatewayId);
    }

    public function createVpnConnection(string $gatewayId, string $customerGatewayId, bool $passive): AsyncJob
    {
        if ($this->db->table('sim_vpn_gateways')->where('id', $gatewayId)->value('state') !== 'Active'
            || $this->db->table('sim_vpn_customer_gateways')->where('id', $customerGatewayId)->value('state') !== 'Active') {
            throw new ProviderError('The VPN gateway and the customer gateway must be ready.');
        }
        if ($this->db->table('sim_vpn_connections')->where('gateway_id', $gatewayId)->where('customer_gateway_id', $customerGatewayId)->where('state', '!=', 'Removed')->exists()) {
            throw new ProviderError('These gateways are already connected.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_vpn_connections')->insert(['id' => $id, 'gateway_id' => $gatewayId, 'customer_gateway_id' => $customerGatewayId, 'passive' => $passive,
            'state' => 'Pending', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_conn_vpn', null, $id);
    }

    public function vpnConnectionState(string $connectionId): ?string
    {
        $this->settle($this->pendingJobIds($connectionId, 'resource_id'));
        $state = $this->db->table('sim_vpn_connections')->where('id', $connectionId)->value('state');

        return $state === null || $state === 'Removed' ? null : (string) $state;
    }

    public function resetVpnConnection(string $connectionId): AsyncJob
    {
        if (in_array($this->db->table('sim_vpn_connections')->where('id', $connectionId)->value('state'), [null, 'Removed'], true)) {
            throw new ProviderError('Unknown VPN connection.');
        }

        return $this->startJob('reset_conn_vpn', null, $connectionId);
    }

    public function deleteVpnConnection(string $connectionId): AsyncJob
    {
        if (in_array($this->db->table('sim_vpn_connections')->where('id', $connectionId)->value('state'), [null, 'Removed'], true)) {
            throw new ProviderError('Unknown VPN connection.');
        }

        return $this->startJob('delete_conn_vpn', null, $connectionId);
    }

    public function createPrivateGateway(string $vpcId, string $networkId, string $ipAddress, string $gateway, string $netmask, bool $sourceNat, ?string $aclListId): AsyncJob
    {
        return $this->db->transaction(function () use ($vpcId, $networkId, $ipAddress, $gateway, $netmask, $sourceNat, $aclListId): AsyncJob {
            $vpc = $this->db->table('sim_vpcs')->where('id', $vpcId)->lockForUpdate()->first();
            $network = $this->db->table('sim_networks')->where('id', $networkId)->first();
            if ($vpc === null || $vpc->state !== 'Enabled') {
                throw new ProviderError('The VPC is not enabled.');
            }
            if ($network === null || $network->state === 'Destroyed' || $network->vpc_id !== null || $network->zone_id !== $vpc->zone_id || $network->guest_type === 'Shared') {
                throw new ProviderError('A private gateway goes on one of your networks in the VPC\'s zone, outside any VPC.');
            }
            if ($this->db->table('sim_private_gateways')->where('network_id', $networkId)->whereIn('state', ['Add', 'Ready'])->exists()) {
                throw new ProviderError('The network already has a private gateway.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_private_gateways')->insert(['id' => $id, 'vpc_id' => $vpcId, 'network_id' => $networkId, 'ip_address' => $ipAddress, 'gateway' => $gateway, 'netmask' => $netmask,
                'source_nat' => $sourceNat, 'acl_list_id' => $aclListId, 'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('add_pgw', null, $id);
        });
    }

    public function deletePrivateGateway(string $gatewayId): AsyncJob
    {
        if ($this->db->table('sim_private_gateways')->where('id', $gatewayId)->value('state') !== 'Ready') {
            throw new ProviderError('Unknown private gateway.');
        }
        if ($this->db->table('sim_static_routes')->where('gateway_id', $gatewayId)->whereIn('state', ['Add', 'Active'])->exists()) {
            throw new ProviderError('The private gateway has static routes: delete them first.');
        }

        return $this->startJob('delete_pgw', null, $gatewayId);
    }

    public function createStaticRoute(string $gatewayId, string $cidr): AsyncJob
    {
        if ($this->db->table('sim_private_gateways')->where('id', $gatewayId)->value('state') !== 'Ready') {
            throw new ProviderError('The private gateway is not ready.');
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_static_routes')->insert(['id' => $id, 'gateway_id' => $gatewayId, 'cidr' => $cidr, 'state' => 'Add', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_route_pgw', null, $id);
    }

    public function deleteStaticRoute(string $routeId): AsyncJob
    {
        if ($this->db->table('sim_static_routes')->where('id', $routeId)->value('state') !== 'Active') {
            throw new ProviderError('Unknown static route.');
        }

        return $this->startJob('delete_route_pgw', null, $routeId);
    }

    public function deleteNetworkAclList(string $listId): AsyncJob
    {
        if ($this->db->table('sim_network_acl_lists')->where('id', $listId)->value('state') !== 'Ready') {
            throw new ProviderError('Unknown ACL list.');
        }
        if ($this->db->table('sim_networks')->where('acl_list_id', $listId)->where('state', '!=', 'Destroyed')->exists()) {
            throw new ProviderError('A tier uses this ACL list.');
        }

        return $this->startJob('delete_acl_list', null, $listId);
    }

    /** The built-in lists have fixed ids here: default_allow (a tier's acl_list_id null) and default_deny. */
    public function defaultNetworkAclList(string $name): string
    {
        return match ($name) {
            'default_allow' => 'default_allow',
            'default_deny' => self::DEFAULT_DENY_ACL,
            default => throw new ProviderError("No {$name} ACL list."),
        };
    }

    public function replaceNetworkAcl(string $networkId, string $listId): AsyncJob
    {
        $network = $this->db->table('sim_networks')->where('id', $networkId)->first();
        if ($network !== null && in_array($listId, ['default_allow', self::DEFAULT_DENY_ACL], true)) {
            return $this->startJob('replace_acl', null, $networkId, ['list' => $listId === 'default_allow' ? null : $listId]);
        }
        $list = $this->db->table('sim_network_acl_lists')->where('id', $listId)->first();
        if ($network === null || $list === null || $network->vpc_id !== $list->vpc_id) {
            throw new ProviderError('The ACL list must be in the tier\'s VPC.');
        }

        return $this->startJob('replace_acl', null, $networkId, ['list' => $listId]);
    }

    public function deletePortForwardingRule(string $ruleId): AsyncJob
    {
        if (! in_array($this->db->table('sim_port_forwarding_rules')->where('id', $ruleId)->value('state'), ['Add', 'Active'], true)) {
            throw new ProviderError('Unknown port forwarding rule.');
        }

        return $this->startJob('delete_forward', null, $ruleId);
    }

    public function deleteFirewallRule(string $ruleId): AsyncJob
    {
        if (! in_array($this->db->table('sim_firewall_rules')->where('id', $ruleId)->value('state'), ['Add', 'Active'], true)) {
            throw new ProviderError('Unknown firewall rule.');
        }

        return $this->startJob('delete_firewall', null, $ruleId);
    }

    public function vpc(string $vpcId): ?Vpc
    {
        $this->settle($this->pendingJobIds($vpcId, 'resource_id'));
        $v = $this->db->table('sim_vpcs')->where('id', $vpcId)->first();

        return $v === null ? null : new Vpc($v->id, $v->name, $v->zone_id, $v->cidr, $v->state, $v->source_nat_ip);
    }

    public function deleteVpc(string $vpcId): AsyncJob
    {
        if ($this->db->table('sim_networks')->where('vpc_id', $vpcId)->where('state', '!=', 'Destroyed')->exists()) {
            throw new ProviderError('The VPC still has tiers. Delete them first.');
        }

        return $this->startJob('delete_vpc', null, $vpcId);
    }

    public function createVpcTier(string $name, string $zoneId, string $offeringId, string $vpcId, string $cidr, ?string $gateway = null, ?string $aclListId = null): Network
    {
        $vpc = $this->db->table('sim_vpcs')->where('id', $vpcId)->where('state', 'Enabled')->first() ?? throw new ProviderError('The VPC is not ready.');
        if (! $this->db->table('sim_network_offerings')->where('id', $offeringId)->exists()) {
            throw new ProviderError('Unknown tier network offering.');
        }
        $range = Cidr::parse($cidr) ?? throw new ProviderError('The tier range must be a private network from /16 to /28.');
        $outer = Cidr::parse($vpc->cidr);
        if ($outer === null || $range[1] < $outer[1] || ($range[0] & (-1 << (32 - $outer[1]))) !== $outer[0]) {
            throw new ProviderError("The tier range must be inside the VPC's {$vpc->cidr}.");
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_networks')->insert(['account' => $this->account, 'project_id' => $this->project, 'id' => $id, 'zone_id' => $zoneId, 'offering_id' => $offeringId, 'vpc_id' => $vpcId, 'name' => $name, 'cidr' => long2ip($range[0]).'/'.$range[1],
            'gateway' => $gateway ?? long2ip($range[0] + 1), 'state' => 'Implemented', 'source_nat_ip' => $vpc->source_nat_ip,
            'acl_list_id' => $aclListId === null || $aclListId === 'default_allow' ? null : $aclListId, 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->network($id) ?? throw new ProviderError('The tier could not be created.');
    }

    public function deleteNetwork(string $networkId): AsyncJob
    {
        return $this->db->transaction(function () use ($networkId): AsyncJob {
            $this->settle($this->pendingJobIds($networkId, 'resource_id'));
            $network = $this->db->table('sim_networks')->where('id', $networkId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown network.');
            if ($network->state === 'Destroyed') {
                throw new ProviderError('The network is already deleted.');
            }
            $this->settle(array_values(array_map(strval(...), $this->db->table('sim_async_jobs')->where('status', 'pending')->whereIn('virtual_machine_id',
                $this->db->table('sim_virtual_machines')->where('network_id', $networkId)->select('id'))->pluck('id')->all())));
            if ($this->db->table('sim_virtual_machines')->where('network_id', $networkId)->where('state', '!=', 'Destroyed')->exists()) {
                throw new ProviderError('The network still has machines. Destroy or move them first.');
            }

            return $this->startJob('delete_network', null, $networkId);
        });
    }

    public function createVolume(string $name, string $zoneId, int $sizeGb, ?string $diskOfferingId = null, bool $fixedSize = false, ?string $snapshotId = null): AsyncJob
    {
        if ($snapshotId !== null) {
            $snapshot = $this->db->table('sim_snapshots')->where('id', $snapshotId)->where('state', 'BackedUp')->first() ?? throw new ProviderError('Unknown or unfinished snapshot.');
            $sizeGb = (int) $snapshot->size_gb;
        }
        if ($fixedSize) {
            $sizeGb = self::FIXED_DISKS[$diskOfferingId] ?? throw new ProviderError('Unknown fixed-size disk offering.');
        }

        return $this->db->transaction(function () use ($name, $zoneId, $sizeGb): AsyncJob {
            if (! $this->db->table('sim_zones')->where('id', $zoneId)->exists()) {
                throw new ProviderError('Unknown zone.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_volumes')->insert(['account' => $this->account, 'project_id' => $this->project, 'id' => $id, 'name' => $name, 'state' => 'Allocated', 'zone_id' => $zoneId, 'size_gb' => $sizeGb,
                'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('create_volume', null, $id);
        });
    }

    public function attachVolume(string $volumeId, string $virtualMachineId): AsyncJob
    {
        return $this->db->transaction(function () use ($volumeId, $virtualMachineId): AsyncJob {
            $volume = $this->lockVolume($volumeId);
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first() ?? throw new ProviderError('Unknown virtual machine.');
            if ($volume->state !== 'Ready' || $volume->virtual_machine_id !== null) {
                throw new ProviderError('The volume is not ready to attach.');
            }
            if ($vm->zone_id !== $volume->zone_id || ! in_array($vm->state, ['Running', 'Stopped'], true)) {
                throw new ProviderError('The machine must be running or stopped, in the same zone as the volume.');
            }

            return $this->startJob('attach_volume', $virtualMachineId, $volumeId);
        });
    }

    public function detachVolume(string $volumeId): AsyncJob
    {
        return $this->db->transaction(function () use ($volumeId): AsyncJob {
            $volume = $this->lockVolume($volumeId);
            if ($volume->virtual_machine_id === null) {
                throw new ProviderError('The volume is not attached.');
            }
            if ($volume->type === 'ROOT') {
                throw new ProviderError('A ROOT volume cannot be detached from its virtual machine.');
            }

            return $this->startJob('detach_volume', $volume->virtual_machine_id, $volumeId);
        });
    }

    public function deleteVolume(string $volumeId): AsyncJob
    {
        return $this->db->transaction(function () use ($volumeId): AsyncJob {
            $volume = $this->lockVolume($volumeId);
            if ($volume->virtual_machine_id !== null || ! in_array($volume->state, ['Ready', 'Error'], true)) {
                throw new ProviderError('Only a detached volume can be deleted.');
            }

            return $this->startJob('delete_volume', null, $volumeId);
        });
    }

    public function volume(string $volumeId): ?Volume
    {
        $this->settle($this->pendingJobIds($volumeId, 'resource_id'));
        $v = $this->db->table('sim_volumes')->where('id', $volumeId)->first();

        return $v === null ? null : new Volume($v->id, $v->name, $v->state, $v->zone_id, (int) $v->size_gb, $v->virtual_machine_id, $v->device_id === null ? null : (int) $v->device_id);
    }

    private function lockVolume(string $volumeId): stdClass
    {
        $this->settle($this->pendingJobIds($volumeId, 'resource_id'));
        if ($this->pendingJobIds($volumeId, 'resource_id') !== []) {
            throw new ProviderError('The volume is busy; try again when the current operation finishes.');
        }

        return $this->db->table('sim_volumes')->where('id', $volumeId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown volume.');
    }

    public function changeVolumeOffering(string $volumeId, string $diskOfferingId, ?int $sizeGb = null): AsyncJob
    {
        $size = $sizeGb ?? self::FIXED_DISKS[$diskOfferingId] ?? throw new ProviderError('A custom-size offering needs a size.');

        return $this->resizeVolume($volumeId, $size);
    }

    public function resizeVolume(string $volumeId, int $sizeGb): AsyncJob
    {
        return $this->db->transaction(function () use ($volumeId, $sizeGb): AsyncJob {
            $volume = $this->lockVolume($volumeId);
            if ($volume->state !== 'Ready') {
                throw new ProviderError('Only a ready volume can be resized.');
            }
            if ($sizeGb <= (int) $volume->size_gb) {
                throw new ProviderError("A volume can only grow: it is {$volume->size_gb} GB.");
            }

            return $this->startJob('resize_volume', $volume->virtual_machine_id, $volumeId, ['size_gb' => $sizeGb]);
        });
    }

    public function scaleVirtualMachine(string $virtualMachineId, string $computeOfferingId, ?int $cpu = null, ?int $memoryMb = null): AsyncJob
    {
        $offering = $this->db->table('sim_compute_offerings')->where('id', $computeOfferingId)->first() ?? throw new ProviderError('Unknown compute offering.');
        // The boot disk is the ROOT volume's business: a machine with one moves only between offerings without a disk.
        $hasRoot = $this->db->table('sim_volumes')->where('virtual_machine_id', $virtualMachineId)->where('type', 'ROOT')->exists();
        if ($hasRoot !== ((int) $offering->disk_gb === 0)) {
            throw new ProviderError('This compute offering does not match how the machine keeps its boot disk.');
        }

        return $this->db->transaction(function () use ($virtualMachineId, $computeOfferingId): AsyncJob {
            $this->settle($this->pendingJobIds($virtualMachineId));
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown virtual machine.');
            if ($vm->state !== 'Stopped') {
                throw new ProviderError('Stop the machine to change its compute offering.');
            }

            return $this->startJob('scale', $virtualMachineId, null, ['compute_offering_id' => $computeOfferingId]);
        });
    }

    public function createSnapshot(string $volumeId, string $name): AsyncJob
    {
        return $this->db->transaction(function () use ($volumeId, $name): AsyncJob {
            $volume = $this->lockVolume($volumeId);
            if ($volume->state !== 'Ready') {
                throw new ProviderError('Only a ready volume can be snapshotted.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_snapshots')->insert(['id' => $id, 'volume_id' => $volumeId, 'name' => $name, 'state' => 'Creating', 'size_gb' => $volume->size_gb,
                'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('create_snapshot', null, $id);
        });
    }

    public function deleteSnapshot(string $snapshotId): AsyncJob
    {
        return $this->db->transaction(function () use ($snapshotId): AsyncJob {
            $snapshot = $this->lockSnapshot($snapshotId);
            if (! in_array($snapshot->state, ['BackedUp', 'Error'], true)) {
                throw new ProviderError('This snapshot is busy.');
            }

            return $this->startJob('delete_snapshot', null, $snapshotId);
        });
    }

    public function revertSnapshot(string $snapshotId): AsyncJob
    {
        return $this->db->transaction(function () use ($snapshotId): AsyncJob {
            $snapshot = $this->lockSnapshot($snapshotId);
            $volume = $this->lockVolume($snapshot->volume_id);
            $vm = $volume->virtual_machine_id === null ? null : $this->db->table('sim_virtual_machines')->where('id', $volume->virtual_machine_id)->first();
            if ($snapshot->state !== 'BackedUp' || $volume->state !== 'Ready' || ($vm !== null && $vm->state !== 'Stopped')) {
                throw new ProviderError('Detach the volume or stop its machine to revert it.');
            }

            return $this->startJob('revert_snapshot', null, $snapshotId);
        });
    }

    public function snapshot(string $snapshotId): ?Snapshot
    {
        $this->settle($this->pendingJobIds($snapshotId, 'resource_id'));
        $s = $this->db->table('sim_snapshots')->where('id', $snapshotId)->first();

        return $s === null ? null : new Snapshot($s->id, $s->volume_id, $s->state, (int) $s->size_gb);
    }

    public function createSnapshotPolicy(string $volumeId, string $interval, string $schedule, string $timezone, int $keep): string
    {
        if ($this->db->table('sim_snapshot_policies')->where('volume_id', $volumeId)->where('interval', $interval)->exists()) {
            throw new ProviderError("The volume already has a {$interval} snapshot policy.");
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_snapshot_policies')->insert(['id' => $id, 'volume_id' => $volumeId, 'interval' => $interval, 'max_snaps' => $keep,
            'next_run_at' => $this->now()->add(self::period($interval)), 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $id;
    }

    public function deleteSnapshotPolicy(string $policyId): void
    {
        $this->db->table('sim_snapshot_policies')->where('id', $policyId)->delete();
    }

    /** Takes the snapshots that came due (as CloudStack's scheduler would), keeping each policy's newest max_snaps. */
    public function recurringSnapshots(string $volumeId): array
    {
        $volume = $this->db->table('sim_volumes')->where('id', $volumeId)->first();
        foreach ($this->db->table('sim_snapshot_policies')->where('volume_id', $volumeId)->get() as $policy) {
            $next = CarbonImmutable::parse($policy->next_run_at);
            for ($n = 0; $volume !== null && $next->lte($this->now()) && $n < 50; $n++) {
                $this->db->table('sim_snapshots')->insert(['id' => (string) Str::uuid7(), 'volume_id' => $volumeId, 'name' => "{$volume->name}_{$policy->interval}_".$next->format('YmdHis'),
                    'state' => 'BackedUp', 'size_gb' => $volume->size_gb, 'interval' => $policy->interval, 'created_at' => $next, 'updated_at' => $next]);
                $next = $next->add(self::period($policy->interval));
            }
            $this->db->table('sim_snapshot_policies')->where('id', $policy->id)->update(['next_run_at' => $next]);
            $keep = $this->db->table('sim_snapshots')->where('volume_id', $volumeId)->where('interval', $policy->interval)->where('state', 'BackedUp')->orderByDesc('created_at')->limit((int) $policy->max_snaps)->pluck('id');
            $this->db->table('sim_snapshots')->where('volume_id', $volumeId)->where('interval', $policy->interval)->where('state', 'BackedUp')->whereNotIn('id', $keep)->update(['state' => 'Destroyed']);
        }

        return array_values($this->db->table('sim_snapshots')->where('volume_id', $volumeId)->whereNotNull('interval')->where('state', 'BackedUp')->orderBy('created_at')->get()
            ->map(fn (object $s): Snapshot => new Snapshot($s->id, $volumeId, 'BackedUp', (int) $s->size_gb, $s->name, CarbonImmutable::parse($s->created_at)->toIso8601ZuluString()))->all());
    }

    private static function period(string $interval): \DateInterval
    {
        return new \DateInterval(match ($interval) {
            'hourly' => 'PT1H', 'daily' => 'P1D', 'weekly' => 'P7D', default => 'P1M'
        });
    }

    public function createVmSnapshot(string $virtualMachineId, string $name, bool $withMemory = false): AsyncJob
    {
        return $this->db->transaction(function () use ($virtualMachineId, $name): AsyncJob {
            $this->settle($this->pendingJobIds($virtualMachineId));
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown virtual machine.');
            if (! in_array($vm->state, ['Running', 'Stopped'], true) || $this->pendingJobIds($virtualMachineId) !== []) {
                throw new ProviderError('Take a snapshot when the machine is running or stopped.');
            }
            $id = (string) Str::uuid7();
            $this->db->table('sim_vm_snapshots')->insert(['id' => $id, 'virtual_machine_id' => $virtualMachineId, 'name' => $name, 'state' => 'Creating',
                'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('create_vm_snapshot', null, $id);
        });
    }

    public function revertToVmSnapshot(string $vmSnapshotId): AsyncJob
    {
        return $this->db->transaction(function () use ($vmSnapshotId): AsyncJob {
            $snapshot = $this->lockVmSnapshot($vmSnapshotId);
            $vm = $this->db->table('sim_virtual_machines')->where('id', $snapshot->virtual_machine_id)->first();
            if ($snapshot->state !== 'Ready' || $vm?->state !== 'Stopped' || $this->pendingJobIds($snapshot->virtual_machine_id) !== []) {
                throw new ProviderError('Stop the machine to revert it to a snapshot.');
            }

            return $this->startJob('revert_vm_snapshot', null, $vmSnapshotId);
        });
    }

    public function deleteVmSnapshot(string $vmSnapshotId): AsyncJob
    {
        return $this->db->transaction(function () use ($vmSnapshotId): AsyncJob {
            $snapshot = $this->lockVmSnapshot($vmSnapshotId);
            if (! in_array($snapshot->state, ['Ready', 'Error'], true)) {
                throw new ProviderError('This snapshot is busy.');
            }

            return $this->startJob('delete_vm_snapshot', null, $vmSnapshotId);
        });
    }

    private function lockVmSnapshot(string $id): stdClass
    {
        $this->settle($this->pendingJobIds($id, 'resource_id'));
        if ($this->pendingJobIds($id, 'resource_id') !== []) {
            throw new ProviderError('The snapshot is busy; try again when the current operation finishes.');
        }

        return $this->db->table('sim_vm_snapshots')->where('id', $id)->lockForUpdate()->first() ?? throw new ProviderError('Unknown VM snapshot.');
    }

    private function lockSnapshot(string $snapshotId): stdClass
    {
        $this->settle($this->pendingJobIds($snapshotId, 'resource_id'));
        if ($this->pendingJobIds($snapshotId, 'resource_id') !== []) {
            throw new ProviderError('The snapshot is busy; try again when the current operation finishes.');
        }

        return $this->db->table('sim_snapshots')->where('id', $snapshotId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown snapshot.');
    }

    public function createSecurityGroup(string $name, ?string $description): string
    {
        if ($this->db->table('sim_security_groups')->where('name', $name)->where('account', $this->account)->where('project_id', $this->project)->exists()) {
            throw new ProviderError("A security group named {$name} already exists.");
        }
        $id = (string) Str::uuid7();
        $this->db->table('sim_security_groups')->insert(['id' => $id, 'name' => $name, 'account' => $this->account, 'project_id' => $this->project, 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $id;
    }

    public function deleteSecurityGroup(string $groupId): void
    {
        if ($this->db->table('sim_vm_security_groups')->where('security_group_id', $groupId)->exists()) {
            throw new ProviderError('The security group is in use by machines.');
        }
        $this->db->table('sim_security_group_rules')->where('security_group_id', $groupId)->delete();
        $this->db->table('sim_security_groups')->where('id', $groupId)->delete();
    }

    public function addSecurityGroupRule(string $groupId, string $direction, string $protocol, ?int $startPort, ?int $endPort, string $cidr): AsyncJob
    {
        $id = (string) Str::uuid7();
        $this->db->table('sim_security_group_rules')->insert(['id' => $id, 'security_group_id' => $groupId, 'direction' => $direction, 'protocol' => $protocol, 'start_port' => $startPort,
            'end_port' => $endPort ?? $startPort, 'cidr' => $cidr, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        $job = $this->startJob('add_sg_rule', null, $id);

        return new AsyncJob($job->id, $job->operation, $job->status, null, null, null);   // as CloudStack: the job doesn't name the rule
    }

    public function removeSecurityGroupRule(string $direction, string $ruleId): AsyncJob
    {
        return $this->startJob('remove_sg_rule', null, $ruleId);
    }

    public function securityGroupRuleId(string $groupId, string $direction, string $protocol, ?int $startPort, ?int $endPort, string $cidr): ?string
    {
        $id = $this->db->table('sim_security_group_rules')->where('security_group_id', $groupId)->where('direction', $direction)->where('protocol', $protocol)->where('cidr', $cidr)
            ->when(! in_array($protocol, ['icmp', 'all'], true), fn ($q) => $q->where('start_port', $startPort)->where('end_port', $endPort ?? $startPort))->value('id');

        return is_string($id) ? $id : null;
    }

    public function setVmSecurityGroups(string $virtualMachineId, array $groupIds): void
    {
        if ($this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->value('state') !== 'Stopped') {
            throw new ProviderError('Stop the machine to change its security groups.');
        }
        $this->db->table('sim_vm_security_groups')->where('virtual_machine_id', $virtualMachineId)->delete();
        foreach ($groupIds as $groupId) {
            $this->db->table('sim_vm_security_groups')->insert(['virtual_machine_id' => $virtualMachineId, 'security_group_id' => $groupId]);
        }
    }

    public function createEgressRule(string $networkId, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, array $destCidrs): AsyncJob
    {
        if (! $this->db->table('sim_networks')->where('id', $networkId)->exists()) {
            throw new ProviderError('Unknown network.');
        }

        return $this->startJob('add_egress', null, (string) Str::uuid7());   // the rule itself isn't kept: the portal is the record
    }

    public function deleteEgressRule(string $ruleId): AsyncJob
    {
        return $this->startJob('del_egress', null, $ruleId);
    }

    public function updateNetwork(string $networkId, string $name, ?string $description): AsyncJob
    {
        return $this->startJob('update_net', null, $networkId, ['name' => $name]);
    }

    public function restartNetwork(string $networkId, bool $cleanup): AsyncJob
    {
        return $this->startJob('restart_net', null, $networkId);
    }

    public function updateVpc(string $vpcId, string $name, ?string $description): AsyncJob
    {
        return $this->startJob('update_vpc_name', null, $vpcId, ['name' => $name]);
    }

    public function restartVpc(string $vpcId, bool $cleanup): AsyncJob
    {
        return $this->startJob('restart_vpc_router', null, $vpcId);
    }

    public function createAffinityGroup(string $name, string $type, ?string $description): AsyncJob
    {
        $id = (string) Str::uuid7();
        $this->db->table('sim_affinity_groups')->insert(['id' => $id, 'name' => $name, 'type' => $type, 'account' => $this->account, 'project_id' => $this->project,
            'state' => 'Creating', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $this->startJob('add_affinity', null, $id);
    }

    public function deleteAffinityGroup(string $groupId): AsyncJob
    {
        if ($this->db->table('sim_vm_affinity_groups')->where('affinity_group_id', $groupId)->exists()) {
            throw new ProviderError('The affinity group still has machines.');
        }

        return $this->startJob('delete_affinity', null, $groupId);
    }

    /** @param  list<string>  $groupIds */
    public function setAffinityGroups(string $virtualMachineId, array $groupIds): AsyncJob
    {
        return $this->db->transaction(function () use ($virtualMachineId, $groupIds): AsyncJob {
            $this->settle($this->pendingJobIds($virtualMachineId));
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown virtual machine.');
            if ($vm->state !== 'Stopped') {
                throw new ProviderError('Stop the machine to change its affinity groups.');
            }
            $this->db->table('sim_vm_affinity_groups')->where('virtual_machine_id', $virtualMachineId)->delete();
            foreach ($groupIds as $groupId) {
                $this->db->table('sim_vm_affinity_groups')->insert(['virtual_machine_id' => $virtualMachineId, 'affinity_group_id' => $groupId]);
            }

            return $this->startJob('set_affinity', $virtualMachineId, null, []);
        });
    }

    /** CloudStack's usual VM detail options, as the simulator offers them. */
    private const array DETAIL_OPTIONS = ['cpuOvercommitRatio' => [], 'keyboard' => ['uk', 'us', 'jp', 'fr'], 'nicAdapter' => ['e1000', 'virtio', 'rtl8139', 'vmxnet3'],
        'rootDiskController' => ['osdefault', 'ide', 'scsi', 'virtio'], 'video.hardware' => ['cirrus', 'vga', 'qxl', 'virtio']];

    public function createVmSchedule(string $virtualMachineId, string $action, string $cron, string $timezone, ?string $start, ?string $end, bool $enabled, ?string $description): string
    {
        $id = (string) Str::uuid7();
        $this->db->table('sim_vm_schedules')->insert(['id' => $id, 'virtual_machine_id' => $virtualMachineId, 'action' => $action, 'schedule' => $cron, 'timezone' => $timezone,
            'start_date' => $start, 'end_date' => $end, 'enabled' => $enabled, 'description' => $description, 'created_at' => $this->now(), 'updated_at' => $this->now()]);

        return $id;
    }

    public function updateVmSchedule(string $virtualMachineId, string $scheduleId, string $action, string $cron, string $timezone, ?string $start, ?string $end, bool $enabled, ?string $description): void
    {
        $this->db->table('sim_vm_schedules')->where('id', $scheduleId)->update(['schedule' => $cron, 'timezone' => $timezone, 'start_date' => $start, 'end_date' => $end,
            'enabled' => $enabled, 'description' => $description, 'updated_at' => $this->now()]) === 1 || throw new ProviderError('Unknown schedule.');
    }

    public function deleteVmSchedule(string $virtualMachineId, string $scheduleId): void
    {
        $this->db->table('sim_vm_schedules')->where('id', $scheduleId)->delete();
    }

    public function vmSettings(string $virtualMachineId): array
    {
        $details = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->value('details');

        return is_string($details) ? (array) json_decode($details, true) : [];
    }

    public function vmSettingOptions(string $virtualMachineId): array
    {
        return self::DETAIL_OPTIONS;
    }

    public function updateVmSettings(string $virtualMachineId, array $settings): void
    {
        if ($this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->value('state') !== 'Stopped') {
            throw new ProviderError('Stop the machine to change its settings.');
        }
        $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->update(['details' => json_encode($settings), 'updated_at' => $this->now()]);
    }

    public function nics(string $virtualMachineId): array
    {
        $this->settle(array_values(array_map(strval(...), $this->db->table('sim_async_jobs')->where('status', 'pending')
            ->whereIn('resource_id', $this->db->table('sim_vm_nics')->where('virtual_machine_id', $virtualMachineId)->select('id'))->pluck('id')->all())));

        return array_values(array_map(static fn (stdClass $n): VmNic => new VmNic($n->id, $n->network_id, $n->ip_address, $n->mac_address, (bool) $n->is_default),
            $this->primaryNic($virtualMachineId)->orderByDesc('is_default')->orderBy('created_at')->get()->all()));
    }

    public function addNic(string $virtualMachineId, string $networkId, ?string $ipAddress = null): AsyncJob
    {
        return $this->db->transaction(function () use ($virtualMachineId, $networkId, $ipAddress): AsyncJob {
            $network = $this->db->table('sim_networks')->where('id', $networkId)->first() ?? throw new ProviderError('Unknown network.');
            if ($this->primaryNic($virtualMachineId)->where('network_id', $networkId)->exists()) {
                throw new ProviderError('The machine already has a NIC on this network.');
            }
            $id = (string) Str::uuid7();
            $base = $network->cidr ? ip2long(explode('/', (string) $network->cidr)[0]) : false;
            $this->db->table('sim_vm_nics')->insert(['id' => $id, 'virtual_machine_id' => $virtualMachineId, 'network_id' => $networkId,
                'ip_address' => $ipAddress ?? ($base === false ? null : long2ip($base + random_int(20, 200))), 'mac_address' => implode(':', str_split(substr(md5($id), 0, 12), 2)),
                'is_default' => false, 'state' => 'Adding', 'created_at' => $this->now(), 'updated_at' => $this->now()]);

            return $this->startJob('add_nic', null, $id);
        });
    }

    public function removeNic(string $virtualMachineId, string $nicId): AsyncJob
    {
        $nic = $this->primaryNic($virtualMachineId)->where('id', $nicId)->first() ?? throw new ProviderError('Unknown NIC.');
        if ($nic->is_default) {
            throw new ProviderError('The default NIC can\'t be removed: make another one the default first.');
        }
        $this->db->table('sim_vm_nics')->where('id', $nicId)->update(['state' => 'Removing', 'updated_at' => $this->now()]);

        return $this->startJob('remove_nic', null, $nicId);
    }

    public function setDefaultNic(string $virtualMachineId, string $nicId): AsyncJob
    {
        $this->primaryNic($virtualMachineId)->where('id', $nicId)->firstOrFail();

        return $this->startJob('default_nic', null, $nicId);
    }

    /** The machine's NICs, its first one (its own network) made on first look. */
    private function primaryNic(string $virtualMachineId): Builder
    {
        if (! $this->db->table('sim_vm_nics')->where('virtual_machine_id', $virtualMachineId)->exists()
            && ($vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first()) !== null && $vm->network_id !== null) {
            $id = (string) Str::uuid7();
            $this->db->table('sim_vm_nics')->insert(['id' => $id, 'virtual_machine_id' => $virtualMachineId, 'network_id' => $vm->network_id, 'ip_address' => $vm->private_ip,
                'mac_address' => implode(':', str_split(substr(md5($id), 0, 12), 2)), 'is_default' => true, 'state' => 'Active', 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        }

        return $this->db->table('sim_vm_nics')->where('virtual_machine_id', $virtualMachineId);
    }

    public function reinstallVirtualMachine(string $virtualMachineId, string $templateId): AsyncJob
    {
        return $this->db->transaction(function () use ($virtualMachineId, $templateId): AsyncJob {
            $this->settle($this->pendingJobIds($virtualMachineId));
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown virtual machine.');
            if (! in_array($vm->state, ['Running', 'Stopped'], true)) {
                throw new ProviderError("The machine is {$vm->state}.");
            }

            // It keeps its state: a running machine comes back running.
            return $this->startJob($vm->state === 'Running' ? 'reinstall_running' : 'reinstall_stopped', $virtualMachineId, null, ['template_id' => $templateId]);
        });
    }

    public function resetSshKey(string $virtualMachineId, string $publicKey): AsyncJob
    {
        return $this->db->transaction(function () use ($virtualMachineId, $publicKey): AsyncJob {
            $this->settle($this->pendingJobIds($virtualMachineId));
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown virtual machine.');
            if ($vm->state !== 'Stopped') {
                throw new ProviderError('Stop the machine to reset its SSH key.');
            }
            $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->update(['ssh_public_key' => $publicKey, 'updated_at' => $this->now()]);

            return $this->startJob('reset_ssh_key', $virtualMachineId, null, []);
        });
    }

    public function renameVirtualMachine(string $virtualMachineId, ?string $hostname, ?string $displayName): void
    {
        $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->first() ?? throw new ProviderError('Unknown machine.');
        if ($hostname !== null && $vm->state !== 'Stopped') {
            throw new ProviderError('The hostname can only change while the machine is stopped.');
        }
        $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->update(array_filter(['name' => $hostname, 'updated_at' => $this->now()], static fn ($v): bool => $v !== null));
    }

    public function consoleUrl(string $virtualMachineId, ?string $clientAddress = null): string
    {
        $state = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->value('state');
        if ($state !== 'Running') {
            throw new ProviderError('The machine is not running.');
        }

        return 'https://console.simulated.invalid/resource/?token='.Str::random(32);
    }

    public function resetPassword(string $virtualMachineId, #[\SensitiveParameter] string $password): AsyncJob
    {
        return $this->db->transaction(function () use ($virtualMachineId): AsyncJob {   // the simulator never keeps the password
            $this->settle($this->pendingJobIds($virtualMachineId));
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown virtual machine.');
            if ($vm->state !== 'Stopped') {
                throw new ProviderError('Stop the machine to reset its password.');
            }

            return $this->startJob('reset_password', $virtualMachineId, null, []);
        });
    }

    /** @param  list<string>  $allowedFrom */
    private function transition(string $virtualMachineId, string $operation, array $allowedFrom, ?string $during): AsyncJob
    {
        return $this->db->transaction(function () use ($virtualMachineId, $operation, $allowedFrom, $during): AsyncJob {
            $this->settle($this->pendingJobIds($virtualMachineId));
            $vm = $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->lockForUpdate()->first() ?? throw new ProviderError('Unknown virtual machine.');
            if (! in_array($vm->state, $allowedFrom, true)) {
                throw new ProviderError("Cannot {$operation} a machine that is {$vm->state}.");
            }
            if ($during !== null) {
                $this->db->table('sim_virtual_machines')->where('id', $virtualMachineId)->update(['state' => $during, 'updated_at' => $this->now()]);
            }

            return $this->startJob($operation, $virtualMachineId);
        });
    }

    /** @param  array<string, mixed>|null  $payload */
    private function startJob(string $operation, ?string $virtualMachineId, ?string $resourceId = null, ?array $payload = null): AsyncJob
    {
        $failure = $this->cache->pull(self::FAIL_KEY.$operation);
        $id = (string) Str::uuid7();
        $this->db->table('sim_async_jobs')->insert([
            'id' => $id, 'operation' => $operation, 'status' => 'pending', 'virtual_machine_id' => $virtualMachineId, 'resource_id' => $resourceId,
            'payload' => $payload === null ? null : json_encode($payload),
            'will_fail' => is_string($failure), 'error' => is_string($failure) ? mb_substr($failure, 0, 500) : null,
            'completes_at' => $this->now()->addSeconds($this->jobSeconds), 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ]);

        return new AsyncJob($id, $operation, 'pending', $virtualMachineId, null, $resourceId);
    }

    /**
     * Finishes the given jobs whose time has come, applying their effect on the machine.
     *
     * @param  list<string>  $jobIds
     */
    private function settle(array $jobIds): void
    {
        if ($jobIds === []) {
            return;
        }
        $this->db->transaction(function () use ($jobIds): void {
            $due = $this->db->table('sim_async_jobs')->whereIn('id', $jobIds)->where('status', 'pending')->where('completes_at', '<=', $this->now())->orderBy('created_at')->lockForUpdate()->get();
            foreach ($due as $job) {
                $failed = (bool) $job->will_fail;
                if ($job->resource_id !== null) {
                    $this->settleResource($job, $failed);
                    $this->db->table('sim_async_jobs')->where('id', $job->id)->update(['status' => $failed ? 'failed' : 'succeeded', 'updated_at' => $this->now()]);

                    continue;
                }
                [$success, $failure] = match ($job->operation) {
                    'deploy' => ['Running', 'Error'],
                    'start' => ['Running', 'Stopped'],
                    'stop' => ['Stopped', 'Running'],
                    'reboot' => ['Running', 'Running'],
                    'scale', 'reset_password', 'reset_ssh_key', 'reinstall_stopped', 'set_affinity' => ['Stopped', 'Stopped'],
                    'reinstall_running' => ['Running', 'Running'],
                    default => ['Destroyed', null],
                };
                if (str_starts_with($job->operation, 'reinstall_') && ! $failed) {
                    $this->db->table('sim_virtual_machines')->where('id', $job->virtual_machine_id)
                        ->update(['template_id' => json_decode((string) $job->payload, true)['template_id'], 'updated_at' => $this->now()]);
                }
                if ($job->operation === 'scale' && ! $failed) {
                    $this->db->table('sim_virtual_machines')->where('id', $job->virtual_machine_id)
                        ->update(['compute_offering_id' => json_decode((string) $job->payload, true)['compute_offering_id'], 'updated_at' => $this->now()]);
                }
                $state = $failed ? $failure : $success;
                if ($state !== null) {
                    $this->db->table('sim_virtual_machines')->where('id', $job->virtual_machine_id)
                        ->update(['state' => $state, 'updated_at' => $this->now(), ...($state === 'Destroyed' ? ['public_ip' => null] : [])]);
                }
                if ($state === 'Destroyed') {
                    // Its port forwarding rules go (CloudStack).
                    $this->db->table('sim_port_forwarding_rules')->where('virtual_machine_id', $job->virtual_machine_id)->update(['state' => 'Revoked', 'updated_at' => $this->now()]);
                    $this->db->table('sim_load_balancer_members')->where('virtual_machine_id', $job->virtual_machine_id)->delete();
                    // Its static NAT ends; the IP stays on the network until released (CloudStack).
                    $this->db->table('sim_public_ips')->where('virtual_machine_id', $job->virtual_machine_id)->update(['virtual_machine_id' => null, 'updated_at' => $this->now()]);
                    // A destroyed machine's VM snapshots go with it (CloudStack).
                    $this->db->table('sim_vm_snapshots')->where('virtual_machine_id', $job->virtual_machine_id)->update(['state' => 'Removed', 'updated_at' => $this->now()]);
                    // The boot disk goes with the machine; data disks are kept, detached (CloudStack).
                    $this->db->table('sim_volumes')->where('virtual_machine_id', $job->virtual_machine_id)->where('type', 'ROOT')
                        ->update(['state' => 'Destroy', 'virtual_machine_id' => null, 'device_id' => null, 'updated_at' => $this->now()]);
                    $this->db->table('sim_volumes')->where('virtual_machine_id', $job->virtual_machine_id)->update(['virtual_machine_id' => null, 'device_id' => null, 'updated_at' => $this->now()]);
                }
                $this->db->table('sim_async_jobs')->where('id', $job->id)->update(['status' => $failed ? 'failed' : 'succeeded', 'updated_at' => $this->now()]);
            }
        });
    }

    /** Applies a finished volume or network job. */
    private function settleResource(stdClass $job, bool $failed): void
    {
        $now = $this->now();
        if (str_ends_with((string) $job->operation, '_kubernetes')) {
            $this->settleKubernetes($job, $failed);

            return;
        }
        if ($job->operation === 'create_bucket') {
            $this->db->table('sim_buckets')->where('id', $job->resource_id)->update(['state' => $failed ? 'Deleted' : 'Created', 'updated_at' => $now]);

            return;
        }
        if ($job->operation === 'create_template') {
            $failed && $this->db->table('sim_images')->where('id', $job->resource_id)->update(['state' => 'Removed', 'updated_at' => $this->now()]);   // never made

            return;
        }
        if ($job->operation === 'restore_bk_vol') {
            if (! $failed) {   // the disk comes back as a new volume, attached to the machine
                $p = (array) json_decode((string) $job->payload, true);
                $vm = $this->db->table('sim_virtual_machines')->where('id', $p['vm'])->first();
                $device = 1 + (int) $this->db->table('sim_volumes')->where('virtual_machine_id', $p['vm'])->max('device_id');
                $this->db->table('sim_volumes')->insert(['id' => (string) Str::uuid7(), 'account' => $vm?->account, 'project_id' => $vm?->project_id, 'name' => ($p['volume']['name'] ?? 'volume').'-restored',
                    'state' => 'Ready', 'zone_id' => $vm?->zone_id, 'size_gb' => (int) $p['volume']['size_gb'], 'virtual_machine_id' => $p['vm'], 'device_id' => $device,
                    'created_at' => $this->now(), 'updated_at' => $this->now()]);
            }

            return;
        }
        if ($job->operation === 'remove_sg_rule') {
            $failed || $this->db->table('sim_security_group_rules')->where('id', $job->resource_id)->delete();

            return;
        }
        if ($job->operation === 'add_sg_rule') {
            $failed && $this->db->table('sim_security_group_rules')->where('id', $job->resource_id)->delete();

            return;
        }
        if (in_array($job->operation, ['add_egress', 'del_egress'], true)) {
            return;
        }
        if (in_array($job->operation, ['update_net', 'restart_net', 'update_vpc_name', 'restart_vpc_router'], true)) {
            $name = json_decode((string) $job->payload, true)['name'] ?? null;
            if (! $failed && is_string($name)) {
                $this->db->table($job->operation === 'update_net' ? 'sim_networks' : 'sim_vpcs')->where('id', $job->resource_id)->update(['name' => $name, 'updated_at' => $now]);
            }

            return;
        }
        if (str_ends_with($job->operation, '_affinity')) {
            $group = $this->db->table('sim_affinity_groups')->where('id', $job->resource_id);
            $job->operation === 'add_affinity' ? $group->update(['state' => $failed ? 'Error' : 'Ready', 'updated_at' => $now]) : ($failed ? null : $group->delete());

            return;
        }
        if (str_ends_with($job->operation, '_nic')) {
            $nic = $this->db->table('sim_vm_nics')->where('id', $job->resource_id);
            match ($job->operation) {
                'add_nic' => $failed ? $nic->delete() : $nic->update(['state' => 'Active', 'updated_at' => $now]),
                'remove_nic' => $failed ? $nic->update(['state' => 'Active', 'updated_at' => $now]) : $nic->delete(),
                default => $failed ? null : $this->db->table('sim_vm_nics')->where('virtual_machine_id', $nic->value('virtual_machine_id'))->update(['is_default' => false, 'updated_at' => $now])
                    + $this->db->table('sim_vm_nics')->where('id', $job->resource_id)->update(['is_default' => true]),
            };

            return;
        }
        if (str_ends_with($job->operation, '_backup')) {
            match ($job->operation) {
                'assign_backup' => $failed ? null : $this->db->table('sim_virtual_machines')->where('id', $job->resource_id)
                    ->update(['backup_offering_id' => json_decode((string) $job->payload, true)['offering'], 'updated_at' => $now]),
                'remove_backup' => $failed ? null : $this->db->table('sim_virtual_machines')->where('id', $job->resource_id)->update(['backup_offering_id' => null, 'backup_interval' => null, 'updated_at' => $now])
                    + $this->db->table('sim_backups')->where('virtual_machine_id', $job->resource_id)->update(['state' => 'Removed', 'updated_at' => $now]),
                'create_backup' => $this->db->table('sim_backups')->where('id', $job->resource_id)->update(['state' => $failed ? 'Error' : 'BackedUp', 'updated_at' => $now]),
                'delete_backup' => $failed ? null : $this->db->table('sim_backups')->where('id', $job->resource_id)->update(['state' => 'Removed', 'updated_at' => $now]),
                default => null,   // restore: the disks are as they were
            };

            return;
        }
        if (str_ends_with($job->operation, '_iso')) {
            if (! $failed) {
                $this->db->table('sim_virtual_machines')->where('id', $job->resource_id)
                    ->update(['iso_id' => $job->operation === 'attach_iso' ? json_decode((string) $job->payload, true)['iso'] : null, 'updated_at' => $now]);
            }

            return;
        }
        if (str_ends_with($job->operation, '_ip')) {
            $ip = $this->db->table('sim_public_ips')->where('id', $job->resource_id)->first();
            if ($job->operation === 'acquire_ip') {
                $this->db->table('sim_public_ips')->where('id', $job->resource_id)->update(['state' => $failed ? 'Released' : 'Allocated', 'updated_at' => $now]);
            } elseif ($job->operation === 'disable_nat_ip') {
                if (! $failed && $ip !== null) {
                    $this->db->table('sim_public_ips')->where('id', $ip->id)->update(['virtual_machine_id' => null, 'updated_at' => $now]);
                    $this->db->table('sim_virtual_machines')->where('public_ip', $ip->address)->update(['public_ip' => null, 'updated_at' => $now]);
                }
            } elseif (! $failed && $ip !== null) {
                // Released: its static NAT and firewall rules go with it.
                $this->db->table('sim_public_ips')->where('id', $ip->id)->update(['state' => 'Released', 'virtual_machine_id' => null, 'updated_at' => $now]);
                $this->db->table('sim_virtual_machines')->where('public_ip', $ip->address)->update(['public_ip' => null, 'updated_at' => $now]);
                $this->db->table('sim_firewall_rules')->where('public_ip_id', $ip->id)->update(['state' => 'Revoked', 'updated_at' => $now]);
                $this->db->table('sim_port_forwarding_rules')->where('public_ip_id', $ip->id)->update(['state' => 'Revoked', 'updated_at' => $now]);
                $this->db->table('sim_load_balancers')->where('public_ip_id', $ip->id)->update(['state' => 'Revoked', 'updated_at' => $now]);
            }

            return;
        }
        if (in_array($job->operation, ['add_acl_list', 'delete_acl_list', 'add_acl', 'delete_acl', 'replace_acl'], true)) {
            match ($job->operation) {
                'add_acl_list' => $this->db->table('sim_network_acl_lists')->where('id', $job->resource_id)->update(['state' => $failed ? 'Error' : 'Ready', 'updated_at' => $now]),
                'delete_acl_list' => $failed ? null : $this->db->table('sim_network_acl_lists')->where('id', $job->resource_id)->update(['state' => 'Revoked', 'updated_at' => $now]),
                'add_acl' => $this->db->table('sim_network_acl_rules')->where('id', $job->resource_id)->update(['state' => $failed ? 'Revoked' : 'Active', 'updated_at' => $now]),
                'delete_acl' => $failed ? null : $this->db->table('sim_network_acl_rules')->where('id', $job->resource_id)->update(['state' => 'Revoked', 'updated_at' => $now]),
                default => $failed ? null : $this->db->table('sim_networks')->where('id', $job->resource_id)->update(['acl_list_id' => json_decode((string) $job->payload, true)['list'], 'updated_at' => $now]),
            };

            return;
        }
        if (str_ends_with($job->operation, '_ravpn')) {
            $users = str_contains($job->operation, '_user_');
            $rows = $users ? $this->db->table('sim_vpn_users')->where('id', $job->resource_id) : $this->db->table('sim_remote_access_vpns')->where('public_ip_id', $job->resource_id);
            if (str_starts_with($job->operation, 'add_')) {
                $rows->update(['state' => $failed ? 'Removed' : ($users ? 'Active' : 'Running'), 'updated_at' => $now]);
            } elseif (! $failed) {
                $rows->update(['state' => 'Removed', 'updated_at' => $now]);
            }

            return;
        }
        if (str_ends_with($job->operation, '_pgw')) {
            $routes = str_contains($job->operation, 'route');
            $rows = $this->db->table($routes ? 'sim_static_routes' : 'sim_private_gateways')->where('id', $job->resource_id);
            if (str_starts_with($job->operation, 'add_')) {
                $rows->update(['state' => $failed ? 'Removed' : ($routes ? 'Active' : 'Ready'), 'updated_at' => $now]);
            } elseif (! $failed) {
                $rows->update(['state' => 'Removed', 'updated_at' => $now]);
            }

            return;
        }
        if (str_ends_with($job->operation, '_vpn')) {
            [$table, $done] = match ($job->operation) {
                'add_gw_vpn', 'delete_gw_vpn' => ['sim_vpn_gateways', 'Active'],
                'add_cgw_vpn', 'delete_cgw_vpn', 'update_cgw_vpn' => ['sim_vpn_customer_gateways', 'Active'],
                default => ['sim_vpn_connections', 'Connected'],   // a passive one waits for the other side; here it connects
            };
            $rows = $this->db->table($table)->where('id', $job->resource_id);
            match (true) {
                str_starts_with($job->operation, 'add_') => $rows->update(['state' => $failed ? ($table === 'sim_vpn_connections' ? 'Error' : 'Removed') : $done, 'updated_at' => $now]),
                str_starts_with($job->operation, 'reset_') => $failed ? null : $rows->update(['state' => 'Connected', 'updated_at' => $now]),
                str_starts_with($job->operation, 'update_') => null,
                default => $failed ? null : $rows->update(['state' => 'Removed', 'updated_at' => $now]),
            };

            return;
        }
        if (str_ends_with($job->operation, '_stickiness')) {
            $policies = $this->db->table('sim_lb_stickiness_policies')->where('id', $job->resource_id);
            match ($job->operation) {
                'add_stickiness' => $policies->update(['state' => $failed ? 'Revoked' : 'Active', 'updated_at' => $now]),
                default => $failed ? null : $policies->update(['state' => 'Revoked', 'updated_at' => $now]),
            };

            return;
        }
        if (str_ends_with($job->operation, '_lb')) {
            $lbs = $this->db->table('sim_load_balancers')->where('id', $job->resource_id);
            $vms = json_decode((string) $job->payload, true)['vms'] ?? [];
            match ($job->operation) {
                'add_lb' => $lbs->update(['state' => $failed ? 'Revoked' : 'Active', 'updated_at' => $now]),
                'delete_lb' => $failed ? null : $lbs->update(['state' => 'Revoked', 'updated_at' => $now]),
                'assign_lb' => $failed ? null : $this->db->table('sim_load_balancer_members')->insertOrIgnore(array_map(fn (string $vm): array => ['load_balancer_id' => $job->resource_id, 'virtual_machine_id' => $vm], $vms)),
                default => $failed ? null : $this->db->table('sim_load_balancer_members')->where('load_balancer_id', $job->resource_id)->whereIn('virtual_machine_id', $vms)->delete(),
            };

            return;
        }
        if (str_ends_with($job->operation, '_forward')) {
            $rules = $this->db->table('sim_port_forwarding_rules')->where('id', $job->resource_id);
            match ($job->operation) {
                'add_forward' => $rules->update(['state' => $failed ? 'Revoked' : 'Active', 'updated_at' => $now]),
                default => $failed ? null : $rules->update(['state' => 'Revoked', 'updated_at' => $now]),
            };

            return;
        }
        if (str_ends_with($job->operation, '_firewall')) {
            $rules = $this->db->table('sim_firewall_rules')->where('id', $job->resource_id);
            match ($job->operation) {
                'add_firewall' => $rules->update(['state' => $failed ? 'Revoked' : 'Active', 'updated_at' => $now]),
                default => $failed ? null : $rules->update(['state' => 'Revoked', 'updated_at' => $now]),
            };

            return;
        }
        if (str_ends_with($job->operation, '_vpc')) {
            $vpcs = $this->db->table('sim_vpcs')->where('id', $job->resource_id);
            match ($job->operation) {
                'create_vpc' => $vpcs->update($failed ? ['state' => 'Inactive', 'updated_at' => $now]
                    : ['state' => 'Enabled', 'source_nat_ip' => $this->freePublicIp((string) $vpcs->value('zone_id')), 'updated_at' => $now]),
                'delete_vpc' => $failed ? null : $vpcs->update(['state' => 'Inactive', 'source_nat_ip' => null, 'updated_at' => $now]),
                default => null,
            };

            return;
        }
        if ($job->operation === 'delete_network') {
            if (! $failed) {
                $this->db->table('sim_networks')->where('id', $job->resource_id)->update(['state' => 'Destroyed', 'source_nat_ip' => null, 'updated_at' => $now]);
            }

            return;
        }
        if (str_ends_with($job->operation, '_vm_snapshot')) {
            $snapshots = $this->db->table('sim_vm_snapshots')->where('id', $job->resource_id);
            match ($job->operation) {
                'create_vm_snapshot' => $snapshots->update(['state' => $failed ? 'Error' : 'Ready', 'updated_at' => $now]),
                'delete_vm_snapshot' => $failed ? null : $snapshots->update(['state' => 'Removed', 'updated_at' => $now]),
                default => null,   // revert: the machine's disks are as they were; it stays stopped
            };

            return;
        }
        if (str_ends_with($job->operation, '_snapshot')) {
            $snapshots = $this->db->table('sim_snapshots')->where('id', $job->resource_id);
            match ($job->operation) {
                'create_snapshot' => $snapshots->update(['state' => $failed ? 'Error' : 'BackedUp', 'updated_at' => $now]),
                'delete_snapshot' => $failed ? null : $snapshots->update(['state' => 'Destroyed', 'updated_at' => $now]),
                default => null,   // revert: the volume's data is as it was; nothing to record here
            };

            return;
        }
        $volumes = $this->db->table('sim_volumes')->where('id', $job->resource_id);
        match ($job->operation) {
            'create_volume' => $volumes->update(['state' => $failed ? 'Error' : 'Ready', 'updated_at' => $now]),
            'attach_volume' => $failed ? null : $volumes->update(['virtual_machine_id' => $job->virtual_machine_id, 'updated_at' => $now,
                'device_id' => 1 + (int) $this->db->table('sim_volumes')->where('virtual_machine_id', $job->virtual_machine_id)->max('device_id')]),
            'detach_volume' => $failed ? null : $volumes->update(['virtual_machine_id' => null, 'device_id' => null, 'updated_at' => $now]),
            'delete_volume' => $failed ? null : $volumes->update(['state' => 'Destroy', 'updated_at' => $now]),
            'resize_volume' => $failed ? null : $volumes->update(['size_gb' => json_decode((string) $job->payload, true)['size_gb'], 'updated_at' => $now]),
            default => null,
        };
    }

    /** @return list<string> */
    private function pendingJobIds(string $id, string $column = 'virtual_machine_id'): array
    {
        return array_values(array_map(strval(...), $this->db->table('sim_async_jobs')->where($column, $id)->where('status', 'pending')->pluck('id')->all()));
    }

    /** Applies a finished Kubernetes job: the cluster's network, IP and node VMs, as CloudStack's Kubernetes Service. */
    private function settleKubernetes(stdClass $job, bool $failed): void
    {
        $now = $this->now();
        $clusters = $this->db->table('sim_kubernetes_clusters')->where('id', $job->resource_id);
        $cluster = $clusters->first();
        if ($cluster === null) {
            return;
        }
        $payload = $job->payload === null ? [] : (array) json_decode((string) $job->payload, true);
        $nodes = $this->db->table('sim_virtual_machines')->where('kubernetes_cluster_id', $cluster->id)->where('state', '!=', 'Destroyed');
        if ($failed) {
            $clusters->update(['state' => in_array($job->operation, ['create_kubernetes', 'delete_kubernetes'], true) ? 'Error' : ($payload['restore'] ?? ($job->operation === 'stop_kubernetes' ? 'Running' : 'Stopped')),
                'updated_at' => $now]);

            return;
        }
        switch ($job->operation) {
            case 'create_kubernetes':
                $networkId = $cluster->network_id;
                if ($networkId === null) {   // CloudStack makes an isolated network for it
                    $networkId = (string) Str::uuid7();
                    $offering = $this->db->table('sim_network_offerings')->where('guest_type', 'Isolated')->value('id');
                    $this->db->table('sim_networks')->insert(['account' => $cluster->account, 'project_id' => $cluster->project_id, 'id' => $networkId, 'zone_id' => $cluster->zone_id,
                        'offering_id' => $offering, 'name' => "{$cluster->name}-network", 'cidr' => '10.1.1.0/24', 'gateway' => '10.1.1.1', 'state' => 'Implemented',
                        'source_nat_ip' => $this->freePublicIp($cluster->zone_id), 'created_at' => $now, 'updated_at' => $now]);
                }
                $network = $this->db->table('sim_networks')->where('id', $networkId)->first();
                if ($network !== null && $network->source_nat_ip === null) {
                    $this->db->table('sim_networks')->where('id', $networkId)->update(['state' => 'Implemented', 'source_nat_ip' => $this->freePublicIp($cluster->zone_id), 'updated_at' => $now]);
                }
                $ipId = $this->sourceNatIpId($networkId);
                foreach ([['control', (int) $cluster->control_nodes], ['worker', (int) $cluster->workers]] as [$role, $count]) {
                    for ($n = 1; $n <= $count; $n++) {
                        $this->kubernetesNode($cluster, $networkId, $role);
                    }
                }
                $clusters->update(['state' => 'Running', 'network_id' => $networkId, 'own_network' => $cluster->network_id === null, 'public_ip_id' => $ipId, 'updated_at' => $now]);
                $this->kubernetesRules($cluster->id);
                break;
            case 'start_kubernetes':
            case 'stop_kubernetes':
                $running = $job->operation === 'start_kubernetes';
                $nodes->update(['state' => $running ? 'Running' : 'Stopped', 'updated_at' => $now]);
                $clusters->update(['state' => $running ? 'Running' : 'Stopped', 'updated_at' => $now]);
                break;
            case 'scale_kubernetes':
                $workers = $this->db->table('sim_virtual_machines')->where('kubernetes_cluster_id', $cluster->id)->where('kubernetes_role', 'worker')->where('state', '!=', 'Destroyed');
                foreach ((array) ($payload['remove'] ?? []) as $nodeId) {
                    (clone $workers)->where('id', $nodeId)->update(['state' => 'Destroyed', 'updated_at' => $now]);
                }
                if (isset($payload['offering'])) {
                    (clone $workers)->update(['compute_offering_id' => $payload['offering'], 'updated_at' => $now]);
                    $clusters->update(['compute_offering_id' => $payload['offering']]);
                }
                $target = isset($payload['workers']) ? (int) $payload['workers'] : (clone $workers)->count();
                $have = (clone $workers)->count();
                for (; $have < $target; $have++) {
                    $this->kubernetesNode((object) [...(array) $cluster, 'compute_offering_id' => $payload['offering'] ?? $cluster->compute_offering_id], (string) $cluster->network_id, 'worker');
                }
                foreach ((clone $workers)->orderByDesc('created_at')->limit(max(0, $have - $target))->pluck('id') as $extra) {
                    $this->db->table('sim_virtual_machines')->where('id', $extra)->update(['state' => 'Destroyed', 'updated_at' => $now]);
                }
                $clusters->update(['workers' => $target, 'state' => 'Running', 'updated_at' => $now,
                    ...(array_key_exists('autoscaling', $payload) ? ['autoscaling' => (bool) $payload['autoscaling'], 'min_size' => $payload['min'] ?? null, 'max_size' => $payload['max'] ?? null] : [])]);
                $this->kubernetesRules($cluster->id);
                break;
            case 'upgrade_kubernetes':
                $clusters->update(['version_id' => $payload['version'], 'state' => 'Running', 'updated_at' => $now]);
                break;
            case 'delete_kubernetes':
                $nodes->update(['state' => 'Destroyed', 'updated_at' => $now]);
                if ((bool) $cluster->own_network && $cluster->network_id !== null) {
                    $this->db->table('sim_networks')->where('id', $cluster->network_id)->update(['state' => 'Destroyed', 'updated_at' => $now]);
                    $this->db->table('sim_public_ips')->where('network_id', $cluster->network_id)->update(['state' => 'Released', 'updated_at' => $now]);
                }
                $clusters->update(['state' => 'Destroyed', 'updated_at' => $now]);
                break;
        }
    }

    private function kubernetesNode(stdClass $cluster, string $networkId, string $role): void
    {
        $network = $this->db->table('sim_networks')->where('id', $networkId)->first();
        $suffix = substr((string) Str::uuid7(), -6);
        $this->db->table('sim_virtual_machines')->insert(['account' => $cluster->account, 'project_id' => $cluster->project_id, 'id' => (string) Str::uuid7(),
            'name' => "{$cluster->name}-".($role === 'control' ? 'control' : 'node')."-{$suffix}", 'state' => 'Running', 'zone_id' => $cluster->zone_id,
            'template_id' => $this->db->table('sim_templates')->orderBy('created_at')->value('id'),   // CloudStack's own node template
            'compute_offering_id' => $cluster->compute_offering_id, 'network_id' => $networkId, 'public_ip' => null,
            'private_ip' => $network === null ? $this->nextPrivateIp() : $this->freeAddressIn($networkId, $network->cidr, $network->gateway),
            'kubernetes_cluster_id' => $cluster->id, 'kubernetes_role' => $role, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    private function freePublicIp(string $zoneId): string
    {
        $prefix = (string) $this->db->table('sim_zones')->where('id', $zoneId)->value('public_ip_prefix');
        $used = [...$this->db->table('sim_virtual_machines')->whereNotNull('public_ip')->where('public_ip', 'like', $prefix.'%')->pluck('public_ip')->all(),
            ...$this->db->table('sim_networks')->whereNotNull('source_nat_ip')->where('source_nat_ip', 'like', $prefix.'%')->pluck('source_nat_ip')->all(),
            ...$this->db->table('sim_vpcs')->whereNotNull('source_nat_ip')->where('source_nat_ip', 'like', $prefix.'%')->pluck('source_nat_ip')->all(),
            ...$this->db->table('sim_public_ips')->where('state', '!=', 'Released')->where('address', 'like', $prefix.'%')->pluck('address')->all()];
        for ($octet = 10; $octet <= 254; $octet++) {
            if (! in_array($prefix.$octet, $used, true)) {
                return $prefix.$octet;
            }
        }
        throw new ProviderError('No public IPv4 addresses left in this zone.');
    }

    /** The next free host address in a network's range (the gateway, network and broadcast addresses excluded). */
    private function freeAddressIn(string $networkId, string $cidr, string $gateway): string
    {
        // Any range (a shared network's may be public or carrier-grade), not only the private ones customers choose.
        if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $cidr, $m) !== 1 || ($start = ip2long($m[1])) === false) {
            throw new ProviderError('The network has an invalid range.');
        }
        [$base, $bits] = [$start, (int) $m[2]];
        $used = $this->db->table('sim_virtual_machines')->where('network_id', $networkId)->where('state', '!=', 'Destroyed')->pluck('private_ip')->all();
        $used[] = $gateway;
        for ($host = $base + 2, $last = $base + (1 << (32 - $bits)) - 2; $host <= $last; $host++) {
            if (! in_array(long2ip($host), $used, true)) {
                return long2ip($host);
            }
        }
        throw new ProviderError('The network has no free addresses left.');
    }

    private function nextPrivateIp(): string
    {
        $n = $this->db->table('sim_virtual_machines')->count() + 10;

        return '10.20.'.intdiv($n, 250).'.'.($n % 250 + 2);
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now();
    }
}
