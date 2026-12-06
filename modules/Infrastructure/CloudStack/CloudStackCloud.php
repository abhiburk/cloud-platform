<?php

declare(strict_types=1);

namespace Modules\Infrastructure\CloudStack;

use DateTimeImmutable;
use Illuminate\Support\Str;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\AutoscaleGroup;
use Modules\Infrastructure\Contracts\AutoscaleMember;
use Modules\Infrastructure\Contracts\AutoscaleRule;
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
use Throwable;

/**
 * A real Apache CloudStack (4.18+) behind a connection (docs/ADMIN_PLAN.md §3). Everything is listed in the
 * connection's parent domain; long operations return CloudStack's async job, read back with queryAsyncJobResult.
 * Settings come from the connection (template filter, expunge on delete, timeouts); choices per zone (e.g. the disk
 * offering for volumes) come from the region's services. The template decides the hypervisor; user data goes by POST.
 *
 * A machine's public IPv4 is an IP acquired on its network and pointed at it by static NAT (docs/NETWORKING.md).
 */
final readonly class CloudStackCloud implements CloudProvider
{
    /** @param  array<string, mixed>  $settings  the connection's typed settings (with defaults) */
    public function __construct(private CloudStackClient $api, private string $domainId, private array $settings) {}

    public function ensureAccount(string $name): string
    {
        if ($this->hasAccount($name)) {
            return $name;
        }
        // A plain user account; its user can't sign in (random password, never kept) and carries no personal details.
        try {
            $this->api->call('createAccount', ['account' => $name, 'accounttype' => 0, 'domainid' => $this->domainId, 'username' => $name, 'firstname' => 'Organization',
                'lastname' => $name, 'email' => "{$name}@accounts.invalid", 'password' => bin2hex(random_bytes(24))], post: true);
        } catch (ProviderError $error) {
            // CloudStack can take longer than the timeout and still make it (seen on QA, over 30 s): look a few times before failing.
            for ($try = 0; ! $this->hasAccount($name); $try++) {
                if ($try === 5) {
                    throw $error;
                }
                sleep(3);
            }
        }

        return $name;
    }

    public function ensureProject(string $name, string $displayText): string
    {
        $found = $this->api->list('listProjects', 'project', ['name' => $name, 'domainid' => $this->domainId, 'listall' => true])[0] ?? null;
        if (is_array($found) && isset($found['id'])) {
            return (string) $found['id'];
        }
        // The account (forAccount) owns it; createProject is a job, waited for here: it runs once per portal project.
        $r = $this->api->call('createProject', ['name' => $name, 'displaytext' => $displayText]);
        for ($try = 0; $try < 60 && isset($r['jobid']); $try++) {
            $job = $this->job((string) $r['jobid']);
            if ($job->status === 'failed') {
                throw new ProviderError('CloudStack could not create the project: '.$job->error);
            }
            if ($job->isFinished()) {
                break;
            }
            usleep(500_000);
        }
        $made = $this->api->list('listProjects', 'project', ['name' => $name, 'domainid' => $this->domainId, 'listall' => true])[0] ?? null;

        return is_array($made) && isset($made['id']) ? (string) $made['id'] : throw new ProviderError("CloudStack has not finished creating the project {$name} yet. Try again.");
    }

    public function joinProject(string $projectId): void
    {
        // The keys' own account: a domain admin lists just its own without listall.
        $own = $this->api->call('listAccounts', [])['account'][0]['name'] ?? null;
        if (! is_string($own)) {
            throw new ProviderError('CloudStack did not say which account these keys belong to.');
        }
        try {
            $r = $this->api->call('addAccountToProject', ['projectid' => $projectId, 'account' => $own, 'roletype' => 'Admin']);
            if (isset($r['jobid'])) {
                for ($try = 0; $try < 30 && ! ($job = $this->job((string) $r['jobid']))->isFinished(); $try++) {
                    usleep(500_000);
                }
            }
        } catch (ProviderError $error) {
            if (! str_contains(strtolower($error->getMessage()), 'already')) {   // already a member: nothing to do
                throw $error;
            }
        }
    }

    public function deleteProject(string $projectId): void
    {
        $this->api->call('deleteProject', ['id' => $projectId, 'cleanup' => false]);   // a job: no need to wait for it
    }

    public function renameProject(string $projectId, string $name, string $displayText): void
    {
        $this->api->call('updateProject', ['id' => $projectId, 'name' => $name, 'displaytext' => $displayText]);   // a job: no need to wait for it
    }

    public function forProject(string $projectId): CloudProvider
    {
        return new self($this->api->inProject($projectId), $this->domainId, $this->settings);
    }

    /** @phpstan-impure asks the cloud each time */
    public function hasAccount(string $name): bool
    {
        return $this->api->list('listAccounts', 'account', ['name' => $name, 'domainid' => $this->domainId, 'listall' => true]) !== [];
    }

    /** @phpstan-impure asks the cloud each time */
    public function hasProject(string $projectId): bool
    {
        return $this->api->list('listProjects', 'project', ['id' => $projectId, 'listall' => true]) !== [];
    }

    public function forAccount(string $account): CloudProvider
    {
        return new self($this->api->withOwner($account, $this->domainId), $this->domainId, $this->settings);
    }

    public function sourceNatIpId(?string $networkId, ?string $vpcId = null): ?string
    {
        $ip = $this->api->list('listPublicIpAddresses', 'publicipaddress', array_filter(['associatednetworkid' => $vpcId === null ? $networkId : null, 'vpcid' => $vpcId,
            'issourcenat' => true, 'listall' => true]))[0] ?? null;

        return is_array($ip) && isset($ip['id']) ? (string) $ip['id'] : null;
    }

    public function createRemoteAccessVpn(string $publicIpId, ?string $ipRange): AsyncJob
    {
        $r = $this->api->call('createRemoteAccessVpn', ['publicipid' => $publicIpId, 'iprange' => $ipRange, 'openfirewall' => true]);

        return new AsyncJob((string) $r['jobid'], 'add_ravpn', 'pending', null, null, (string) ($r['id'] ?? $publicIpId));
    }

    public function remoteAccessVpn(string $publicIpId): ?array
    {
        $v = $this->api->list('listRemoteAccessVpns', 'remoteaccessvpn', ['publicipid' => $publicIpId, 'listall' => true])[0] ?? null;

        return is_array($v) ? ['preshared_key' => isset($v['presharedkey']) ? (string) $v['presharedkey'] : null, 'ip_range' => isset($v['iprange']) ? (string) $v['iprange'] : null,
            'public_ip' => isset($v['publicip']) ? (string) $v['publicip'] : null, 'state' => (string) ($v['state'] ?? 'Running')] : null;
    }

    public function deleteRemoteAccessVpn(string $publicIpId): AsyncJob
    {
        $r = $this->api->call('deleteRemoteAccessVpn', ['publicipid' => $publicIpId]);

        return new AsyncJob((string) $r['jobid'], 'delete_ravpn', 'pending', null, null, $publicIpId);
    }

    public function addVpnUser(string $username, #[\SensitiveParameter] string $password): AsyncJob
    {
        $r = $this->api->call('addVpnUser', ['username' => $username, 'password' => $password], post: true);   // POST: the password stays out of URLs and logs

        return new AsyncJob((string) $r['jobid'], 'add_user_ravpn', 'pending', null, null, (string) ($r['id'] ?? $username));
    }

    public function removeVpnUser(string $username): AsyncJob
    {
        $r = $this->api->call('removeVpnUser', ['username' => $username]);

        return new AsyncJob((string) $r['jobid'], 'remove_user_ravpn', 'pending', null, null, $username);
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities('offerings', 'disk_offerings', true, ['isolated', 'vpc'], true, false);
    }

    public function zones(): array
    {
        return array_map(static fn (array $z): Zone => new Zone((string) $z['id'], Str::slug((string) $z['name']), (string) $z['name']),
            $this->api->list('listZones', 'zone', ['available' => true]));
    }

    public function templates(string $zoneId): array
    {
        $seen = [];
        $templates = [];
        foreach ($this->api->list('listTemplates', 'template', ['templatefilter' => $this->setting('template_filter', 'executable'), 'zoneid' => $zoneId]) as $t) {
            if (isset($seen[$t['id']]) || ($t['isready'] ?? true) === false) {
                continue;
            }
            $seen[$t['id']] = true;
            $templates[] = new Template((string) $t['id'], (string) $t['name'], self::osFamily((string) ($t['ostypename'] ?? '')), self::gb($t['size'] ?? 0));
        }

        return $templates;
    }

    public function computeOfferings(): array
    {
        $offerings = [];
        foreach ($this->api->list('listServiceOfferings', 'serviceoffering') as $o) {
            if (! isset($o['cpunumber'], $o['memory'])) {
                continue;   // custom offerings (CPU and memory chosen per machine) arrive with plans (A5)
            }
            $offerings[] = new ComputeOffering((string) $o['id'], Str::slug((string) $o['name']), (string) $o['name'], (int) $o['cpunumber'], (int) $o['memory'], (int) ($o['rootdisksize'] ?? 0));
        }

        return $offerings;
    }

    public function networkOfferings(): array
    {
        $offerings = [];
        foreach ($this->api->list('listNetworkOfferings', 'networkoffering', ['state' => 'Enabled', 'guestiptype' => 'Isolated', 'forvpc' => false]) as $o) {
            $offerings[] = new NetworkOffering((string) $o['id'], Str::slug((string) $o['name']), (string) $o['name'], (string) ($o['displaytext'] ?? ''),
                array_values(array_map(static fn (array $s): string => (string) $s['name'], array_filter((array) ($o['service'] ?? []), 'is_array'))),
                ($o['egressdefaultpolicy'] ?? false) === true);
        }

        return $offerings;
    }

    public function inventory(InventoryKind $kind, ?string $domainId = null): array
    {
        $domain = $domainId ?? $this->domainId;
        $item = static fn (array $r, array $details): InventoryItem => new InventoryItem((string) $r['id'], (string) ($r['name'] ?? $r['displaytext'] ?? $r['id']),
            array_filter(array_map(static fn (mixed $v): string => is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v, $details), static fn (string $v): bool => $v !== ''));

        return match ($kind) {
            InventoryKind::Zones => array_map(fn (array $z): InventoryItem => $item($z, ['Network' => $z['networktype'] ?? '', 'Security groups' => $z['securitygroupsenabled'] ?? false,
                'Type' => $z['type'] ?? '', 'Allocation' => $z['allocationstate'] ?? '']), $this->api->list('listZones', 'zone', ['available' => true])),
            InventoryKind::PrimaryStorage => array_map(fn (array $p): InventoryItem => $item($p, ['Zone' => $p['zonename'] ?? '', 'Type' => $p['type'] ?? '', 'Tags' => $p['tags'] ?? '',
                'Capacity' => self::gb($p['disksizetotal'] ?? 0).' GB', 'State' => $p['state'] ?? '']), $this->api->list('listStoragePools', 'storagepool')),
            InventoryKind::ObjectStorage => array_map(fn (array $o): InventoryItem => $item($o, ['Provider' => $o['providername'] ?? '', 'URL' => $o['url'] ?? '']),
                $this->api->list('listObjectStoragePools', 'objectstore')),
            InventoryKind::Domains => array_map(fn (array $d): InventoryItem => $item($d, ['Path' => $d['path'] ?? '', 'Level' => $d['level'] ?? '']),
                [...$this->api->list('listDomains', 'domain', ['id' => $domain, 'listall' => true]), ...$this->api->list('listDomainChildren', 'domain', ['id' => $domain, 'isrecursive' => true])]),
            InventoryKind::ComputeOfferings => array_map(fn (array $o): InventoryItem => $item($o, ['CPU' => $o['cpunumber'] ?? 'custom', 'Speed' => isset($o['cpuspeed']) ? $o['cpuspeed'].' MHz' : '',
                'Memory' => isset($o['memory']) ? ($o['memory'] / 1024).' GB' : 'custom', 'Root disk' => isset($o['rootdisksize']) ? $o['rootdisksize'].' GB' : '',
                'Storage tags' => $o['storagetags'] ?? '', 'Host tags' => $o['hosttags'] ?? '', 'Domain' => $o['domain'] ?? 'public']), $this->api->list('listServiceOfferings', 'serviceoffering')),
            InventoryKind::DiskOfferings => array_map(fn (array $o): InventoryItem => $item($o, ['Size' => ($o['iscustomized'] ?? false) ? 'custom' : ($o['disksize'] ?? '?').' GB',
                'Storage tags' => $o['tags'] ?? '', 'IOPS' => isset($o['miniops']) ? $o['miniops'].'–'.($o['maxiops'] ?? '') : '', 'Domain' => $o['domain'] ?? 'public']),
                $this->api->list('listDiskOfferings', 'diskoffering')),
            InventoryKind::NetworkOfferings => array_map(fn (array $o): InventoryItem => $item($o, ['Type' => $o['guestiptype'] ?? '', 'For VPC' => $o['forvpc'] ?? false,
                'Services' => implode(', ', array_map(static fn (array $s): string => (string) $s['name'], array_filter((array) ($o['service'] ?? []), 'is_array')))]),
                $this->api->list('listNetworkOfferings', 'networkoffering', ['state' => 'Enabled'])),
            InventoryKind::VpcOfferings => array_map(fn (array $o): InventoryItem => $item($o, ['Services' => implode(', ', array_map(static fn (array $s): string => (string) $s['name'], array_filter((array) ($o['service'] ?? []), 'is_array')))]),
                $this->api->list('listVPCOfferings', 'vpcoffering', ['state' => 'Enabled'])),
            InventoryKind::Templates => array_map(fn (array $t): InventoryItem => $item($t, ['Zone' => $t['zonename'] ?? '', 'OS' => $t['ostypename'] ?? '', 'Size' => self::gb($t['size'] ?? 0).' GB',
                'Hypervisor' => $t['hypervisor'] ?? '', 'Arch' => $t['arch'] ?? '', 'Ready' => $t['isready'] ?? false]),
                $this->api->list('listTemplates', 'template', ['templatefilter' => $this->setting('template_filter', 'executable')])),
            // CloudStack lists an ISO once per zone: one item per ISO, its ready zones joined. Not-ready copies can't be attached.
            // shortcut: an ISO ready in any zone is offered in every region; filter by the region's zone if that confuses customers.
            InventoryKind::Isos => array_values(array_map(fn (array $copies): InventoryItem => $item($copies[0], ['Zone' => implode(', ', array_filter(array_column($copies, 'zonename'))),
                'OS' => $copies[0]['ostypename'] ?? '', 'Bootable' => $copies[0]['bootable'] ?? false]),
                collect($this->api->list('listIsos', 'iso', ['isofilter' => 'executable', 'isready' => true]))->groupBy('id')->map(static fn ($c): array => $c->values()->all())->all())),
            InventoryKind::SharedNetworks => array_map(fn (array $n): InventoryItem => $item($n, ['Zone' => $n['zonename'] ?? '', 'CIDR' => $n['cidr'] ?? '', 'Offering' => $n['networkofferingname'] ?? '']),
                $this->api->list('listNetworks', 'network', ['type' => 'Shared', 'listall' => true])),
            InventoryKind::BackupOfferings => array_map(fn (array $b): InventoryItem => $item($b, ['Zone' => $b['zonename'] ?? '', 'Provider' => $b['provider'] ?? '', 'Description' => $b['description'] ?? '']),
                $this->api->list('listBackupOfferings', 'backupoffering')),
            InventoryKind::VmSettings => array_map(static fn (string $key, array $values): InventoryItem => new InventoryItem($key, $key, ['Values' => implode(', ', $values) ?: 'free text']),
                array_keys($options = $this->detailOptions(null)), array_values($options)),
        };
    }

    public function deployVirtualMachine(DeployVirtualMachine $request): AsyncJob
    {
        $r = $this->api->call('deployVirtualMachine', [
            'zoneid' => $request->zoneId, 'templateid' => $request->templateId, 'serviceofferingid' => $request->computeOfferingId,
            'name' => Str::slug($request->name), 'displayname' => $request->name, 'networkids' => $request->networkId,
            'rootdisksize' => $request->isoDiskOfferingId === null ? $request->rootDiskGb : null, 'password' => $request->password,
            'diskofferingid' => $request->isoDiskOfferingId, 'size' => $request->isoDiskOfferingId === null ? null : $request->rootDiskGb, 'hypervisor' => $request->hypervisor,
            'keypairs' => $request->sshPublicKey === null ? null : $this->keyPair($request->sshPublicKey),
            'securitygroupids' => $request->securityGroupIds === [] ? null : implode(',', $request->securityGroupIds),
            'userdata' => $request->userData === null ? null : base64_encode($request->userData),
            ...$this->customSize($request->computeOfferingId, $request->cpu, $request->memoryMb),
        ], post: true);   // POST: user data can be larger than a URL allows

        return new AsyncJob((string) $r['jobid'], 'deploy', 'pending', (string) $r['id']);
    }

    public function startVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->vmJob('startVirtualMachine', 'start', $virtualMachineId);
    }

    public function stopVirtualMachine(string $virtualMachineId, bool $forced = false): AsyncJob
    {
        return $this->vmJob('stopVirtualMachine', 'stop', $virtualMachineId, ['forced' => $forced]);
    }

    public function rebootVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->vmJob('rebootVirtualMachine', 'reboot', $virtualMachineId);
    }

    public function destroyVirtualMachine(string $virtualMachineId): AsyncJob
    {
        return $this->vmJob('destroyVirtualMachine', 'destroy', $virtualMachineId, ['expunge' => (bool) $this->setting('expunge_on_delete', true)]);
    }

    public function virtualMachine(string $virtualMachineId): ?VirtualMachine
    {
        $vm = $this->api->list('listVirtualMachines', 'virtualmachine', ['id' => $virtualMachineId, 'listall' => true])[0] ?? null;
        if ($vm === null) {
            return null;
        }
        $nic = array_values(array_filter((array) ($vm['nic'] ?? []), 'is_array'))[0] ?? [];
        $root = $this->api->list('listVolumes', 'volume', ['virtualmachineid' => $virtualMachineId, 'type' => 'ROOT', 'listall' => true])[0] ?? null;

        return new VirtualMachine((string) $vm['id'], (string) ($vm['displayname'] ?? $vm['name']), self::vmState((string) $vm['state']), (string) $vm['zoneid'],
            (string) ($vm['templateid'] ?? ''), (string) ($vm['serviceofferingid'] ?? ''), isset($vm['publicip']) ? (string) $vm['publicip'] : null,
            isset($nic['ipaddress']) ? (string) $nic['ipaddress'] : null, isset($nic['networkid']) ? (string) $nic['networkid'] : null, $root === null ? null : (string) $root['id']);
    }

    public function createNetwork(string $name, string $zoneId, string $offeringId, string $cidr): Network
    {
        [$address, $bits] = explode('/', $cidr);
        $base = ip2long($address) & (-1 << (32 - (int) $bits));
        $netmask = long2ip(-1 << (32 - (int) $bits));
        $n = $this->api->call('createNetwork', ['name' => $name, 'displaytext' => $name, 'zoneid' => $zoneId, 'networkofferingid' => $offeringId,
            'gateway' => long2ip($base + 1), 'netmask' => $netmask])['network'] ?? throw new ProviderError('CloudStack did not return the network.');

        return self::toNetwork($n);
    }

    public function createL2Network(string $name, string $zoneId, string $offeringId): Network
    {
        $n = $this->api->call('createNetwork', ['name' => $name, 'displaytext' => $name, 'zoneid' => $zoneId, 'networkofferingid' => $offeringId])['network']
            ?? throw new ProviderError('CloudStack did not return the network.');

        return self::toNetwork($n);
    }

    public function network(string $networkId): ?Network
    {
        $n = $this->api->list('listNetworks', 'network', ['id' => $networkId, 'listall' => true])[0] ?? null;
        if ($n === null) {
            return null;
        }
        $network = self::toNetwork($n);
        // Its outbound (source NAT) address: an isolated network's, once implemented (CloudStack lists it with its IPs).
        if (($n['type'] ?? '') === 'Isolated' && ($n['state'] ?? '') === 'Implemented' && empty($n['vpcid'])) {
            $nat = $this->api->list('listPublicIpAddresses', 'publicipaddress', ['associatednetworkid' => $networkId, 'issourcenat' => true, 'listall' => true])[0]['ipaddress'] ?? null;
            $network = new Network($network->id, $network->name, $network->zoneId, $network->offeringId, $network->cidr, $network->gateway, $network->state, is_string($nat) ? $nat : null);
        }

        return $network;
    }

    public function createVpc(string $name, string $zoneId, string $offeringId, string $cidr): AsyncJob
    {
        // start=false: no router until the first tier is used (an empty VPC doesn't hold a router, nor fail for lack of room for one).
        $r = $this->api->call('createVPC', ['name' => $name, 'displaytext' => $name, 'zoneid' => $zoneId, 'vpcofferingid' => $offeringId, 'cidr' => $cidr, 'start' => false]);

        return new AsyncJob((string) $r['jobid'], 'create_vpc', 'pending', null, null, (string) $r['id']);
    }

    public function assignBackupOffering(string $virtualMachineId, string $backupOfferingId): AsyncJob
    {
        $r = $this->api->call('assignVirtualMachineToBackupOffering', ['virtualmachineid' => $virtualMachineId, 'backupofferingid' => $backupOfferingId]);

        return new AsyncJob((string) $r['jobid'], 'assign_backup', 'pending', null, null, $virtualMachineId);
    }

    public function removeBackupOffering(string $virtualMachineId): AsyncJob
    {
        $r = $this->api->call('removeVirtualMachineFromBackupOffering', ['virtualmachineid' => $virtualMachineId, 'forced' => 'true']);

        return new AsyncJob((string) $r['jobid'], 'remove_backup', 'pending', null, null, $virtualMachineId);
    }

    public function createBackupSchedule(string $virtualMachineId, string $interval): void
    {
        // A quiet hour for the provider: 02:00 UTC daily, Sundays weekly, the 1st monthly; hourly on the hour.
        $schedule = match ($interval) {
            'HOURLY' => '00', 'DAILY' => '00:02', 'WEEKLY' => '00:02:1', default => '00:02:1'
        };
        $this->api->call('createBackupSchedule', ['virtualmachineid' => $virtualMachineId, 'intervaltype' => $interval, 'schedule' => $schedule, 'timezone' => 'UTC']);
    }

    public function createBackup(string $virtualMachineId): AsyncJob
    {
        $r = $this->api->call('createBackup', ['virtualmachineid' => $virtualMachineId]);

        return new AsyncJob((string) $r['jobid'], 'create_backup', 'pending', null, null, $virtualMachineId);
    }

    public function backups(string $virtualMachineId): array
    {
        return array_map(static fn (array $b): Backup => new Backup((string) $b['id'], $virtualMachineId, (string) ($b['status'] ?? 'BackedUp'),
            self::gb($b['size'] ?? $b['virtualsize'] ?? 0), new DateTimeImmutable((string) ($b['date'] ?? $b['created'] ?? 'now')), self::backupVolumes($b['volumes'] ?? [])),
            $this->api->list('listBackups', 'backup', ['virtualmachineid' => $virtualMachineId, 'listall' => true]));
    }

    /**
     * A backup's disks, as listBackups gives them (a JSON string or a list of {uuid, type, size}).
     *
     * @return list<array{id: string, type: string, size_gb: int}>
     */
    private static function backupVolumes(mixed $volumes): array
    {
        $list = is_string($volumes) ? json_decode($volumes, true) : $volumes;
        $found = [];
        foreach (is_array($list) ? $list : [] as $v) {
            if (is_array($v) && isset($v['uuid'])) {
                $found[] = ['id' => (string) $v['uuid'], 'type' => strtoupper((string) ($v['type'] ?? 'DATADISK')), 'size_gb' => self::gb($v['size'] ?? 0)];
            }
        }

        return $found;
    }

    public function restoreBackupVolume(string $backupId, string $volumeId, string $virtualMachineId): AsyncJob
    {
        return $this->startJob('restoreVolumeFromBackupAndAttachToVM', 'restore_backup_volume', ['backupid' => $backupId, 'volumeid' => $volumeId, 'virtualmachineid' => $virtualMachineId], $virtualMachineId, $backupId);
    }

    public function machineDataVolumes(string $virtualMachineId): array
    {
        return array_map(fn (array $v): Volume => new Volume((string) $v['id'], (string) $v['name'], (string) $v['state'], (string) $v['zoneid'], self::gb($v['size'] ?? 0),
            $virtualMachineId, isset($v['deviceid']) ? (int) $v['deviceid'] : null), $this->api->list('listVolumes', 'volume', ['virtualmachineid' => $virtualMachineId, 'type' => 'DATADISK', 'listall' => true]));
    }

    public function restoreBackup(string $backupId): AsyncJob
    {
        $r = $this->api->call('restoreBackup', ['id' => $backupId]);

        return new AsyncJob((string) $r['jobid'], 'restore_backup', 'pending', null, null, $backupId);
    }

    public function deleteBackup(string $backupId): AsyncJob
    {
        $r = $this->api->call('deleteBackup', ['id' => $backupId]);

        return new AsyncJob((string) $r['jobid'], 'delete_backup', 'pending', null, null, $backupId);
    }

    public function registerImage(RegisterImage $request): string
    {
        $iso = $request->kind === 'iso';
        $r = $this->api->call($iso ? 'registerIso' : 'registerTemplate', [...self::imageParams($request), 'url' => $request->url, 'checksum' => $request->checksum]);
        $made = $r[$iso ? 'iso' : 'template'] ?? [];
        $made = isset($made[0]) ? $made[0] : $made;

        return (string) ($made['id'] ?? throw new ProviderError('CloudStack did not return the '.($iso ? 'ISO' : 'template').'.'));
    }

    public function imageUpload(RegisterImage $request): ImageUpload
    {
        $iso = $request->kind === 'iso';
        $r = $this->api->call($iso ? 'getUploadParamsForIso' : 'getUploadParamsForTemplate', [...self::imageParams($request), 'checksum' => $request->checksum]);
        $p = $r['getuploadparams'] ?? throw new ProviderError('CloudStack did not give upload details.');

        return new ImageUpload((string) $p['id'], (string) $p['postURL'], (string) $p['metadata'], (string) $p['signature'], (string) $p['expires']);
    }

    /** @return array<string, scalar|null> */
    private static function imageParams(RegisterImage $r): array
    {
        $common = ['name' => $r->name, 'displaytext' => $r->description ?? $r->name, 'zoneid' => $r->zoneId, 'ostypeid' => $r->osTypeId, 'ispublic' => false, 'isextractable' => false];

        return $r->kind === 'iso' ? [...$common, 'bootable' => $r->bootable, 'format' => 'ISO']
            : [...$common, 'format' => $r->format, 'hypervisor' => $r->hypervisor, 'passwordenabled' => $r->passwordEnabled, 'sshkeyenabled' => $r->sshKeyEnabled];
    }

    public function imageStatus(string $kind, string $imageId): ?ImageStatus
    {
        try {
            $found = $kind === 'iso' ? $this->api->list('listIsos', 'iso', ['id' => $imageId, 'isofilter' => 'self', 'listall' => true])
                : $this->api->list('listTemplates', 'template', ['id' => $imageId, 'templatefilter' => 'self', 'listall' => true]);
        } catch (ProviderError $error) {
            // CloudStack refuses an id it has no template for (one whose create job failed): gone.
            if (str_contains($error->getMessage(), 'entity does not exist') || str_contains($error->getMessage(), 'invalid value')) {
                return null;
            }
            throw $error;
        }
        $i = $found[0] ?? null;
        if ($i === null) {
            return null;
        }
        $status = (string) ($i['status'] ?? '');

        return new ImageStatus((string) $i['id'], (bool) ($i['isready'] ?? false), $status, self::gb($i['physicalsize'] ?? $i['size'] ?? 0),
            (bool) preg_match('/error|fail|abandon|not found|invalid/i', $status));
    }

    public function updateImage(string $kind, string $imageId, string $name, ?string $description, string $osTypeId): void
    {
        $this->api->call($kind === 'iso' ? 'updateIso' : 'updateTemplate', ['id' => $imageId, 'name' => $name, 'displaytext' => $description ?? $name, 'ostypeid' => $osTypeId]);
    }

    public function createTemplateFrom(string $from, string $sourceId, string $name, ?string $description, string $osTypeId, bool $passwordEnabled, bool $sshKeyEnabled): AsyncJob
    {
        $r = $this->api->call('createTemplate', [$from === 'snapshot' ? 'snapshotid' : 'volumeid' => $sourceId, 'name' => $name, 'displaytext' => $description ?? $name,
            'ostypeid' => $osTypeId, 'passwordenabled' => $passwordEnabled, 'sshkeyenabled' => $sshKeyEnabled, 'ispublic' => false, 'isextractable' => false]);

        return new AsyncJob((string) ($r['jobid'] ?? throw new ProviderError('CloudStack gave no job for the template.')), 'create_template', 'pending', null, null, (string) ($r['id'] ?? ''));
    }

    public function deleteImage(string $kind, string $imageId): AsyncJob
    {
        return $this->startJob($kind === 'iso' ? 'deleteIso' : 'deleteTemplate', 'delete_image', ['id' => $imageId], resourceId: $imageId);
    }

    public function osTypes(): array
    {
        return array_map(static fn (array $t): array => ['id' => (string) $t['id'], 'name' => (string) ($t['description'] ?? $t['name'] ?? $t['id'])],
            $this->api->list('listOsTypes', 'ostype', []));
    }

    public function zoneHypervisor(string $zoneId): ?string
    {
        $h = $this->api->list('listHypervisors', 'hypervisor', ['zoneid' => $zoneId])[0]['name'] ?? null;

        return is_string($h) ? $h : null;
    }

    public function attachIso(string $isoId, string $virtualMachineId): AsyncJob
    {
        $r = $this->api->call('attachIso', ['id' => $isoId, 'virtualmachineid' => $virtualMachineId]);

        return new AsyncJob((string) $r['jobid'], 'attach_iso', 'pending', null, null, $virtualMachineId);
    }

    public function detachIso(string $virtualMachineId): AsyncJob
    {
        $r = $this->api->call('detachIso', ['virtualmachineid' => $virtualMachineId]);

        return new AsyncJob((string) $r['jobid'], 'detach_iso', 'pending', null, null, $virtualMachineId);
    }

    public function acquirePublicIp(string $networkId): AsyncJob
    {
        $r = $this->api->call('associateIpAddress', ['networkid' => $networkId]);

        return new AsyncJob((string) $r['jobid'], 'acquire_ip', 'pending', null, null, (string) $r['id']);
    }

    public function publicIp(string $publicIpId): ?PublicIp
    {
        $ip = $this->api->list('listPublicIpAddresses', 'publicipaddress', ['id' => $publicIpId, 'listall' => true])[0] ?? null;

        return $ip === null ? null : new PublicIp((string) $ip['id'], isset($ip['ipaddress']) ? (string) $ip['ipaddress'] : null, (string) ($ip['state'] ?? 'Allocating'),
            ($ip['isstaticnat'] ?? false) && isset($ip['virtualmachineid']) ? (string) $ip['virtualmachineid'] : null);
    }

    public function enableStaticNat(string $publicIpId, string $virtualMachineId, string $networkId): void
    {
        $this->api->call('enableStaticNat', ['ipaddressid' => $publicIpId, 'virtualmachineid' => $virtualMachineId, 'networkid' => $networkId]);
    }

    public function acquireVpcPublicIp(string $vpcId): AsyncJob
    {
        $r = $this->api->call('associateIpAddress', ['vpcid' => $vpcId]);

        return new AsyncJob((string) $r['jobid'], 'acquire_ip', 'pending', null, null, (string) $r['id']);
    }

    public function disableStaticNat(string $publicIpId): AsyncJob
    {
        $r = $this->api->call('disableStaticNat', ['ipaddressid' => $publicIpId]);

        return new AsyncJob((string) $r['jobid'], 'disable_nat_ip', 'pending', null, null, $publicIpId);
    }

    public function releasePublicIp(string $publicIpId): AsyncJob
    {
        $r = $this->api->call('disassociateIpAddress', ['id' => $publicIpId]);

        return new AsyncJob((string) $r['jobid'], 'release_ip', 'pending', null, null, $publicIpId);
    }

    public function createFirewallRule(string $publicIpId, string $protocol, ?int $startPort, ?int $endPort, array $cidrs): AsyncJob
    {
        $r = $this->api->call('createFirewallRule', ['ipaddressid' => $publicIpId, 'protocol' => $protocol, 'cidrlist' => implode(',', $cidrs),
            ...($protocol === 'icmp' ? ['icmptype' => -1, 'icmpcode' => -1] : ['startport' => $startPort, 'endport' => $endPort ?? $startPort])]);

        return new AsyncJob((string) $r['jobid'], 'add_firewall', 'pending', null, null, (string) $r['id']);
    }

    public function deleteFirewallRule(string $ruleId): AsyncJob
    {
        $r = $this->api->call('deleteFirewallRule', ['id' => $ruleId]);

        return new AsyncJob((string) $r['jobid'], 'delete_firewall', 'pending', null, null, $ruleId);
    }

    public function createPortForwardingRule(string $publicIpId, string $protocol, int $publicStart, int $publicEnd, string $virtualMachineId, int $privateStart, int $privateEnd, ?string $networkId = null): AsyncJob
    {
        // openfirewall=false: the customer's firewall rules decide what gets through (docs/NETWORKING.md).
        $r = $this->api->call('createPortForwardingRule', ['ipaddressid' => $publicIpId, 'protocol' => $protocol, 'publicport' => $publicStart, 'publicendport' => $publicEnd,
            'virtualmachineid' => $virtualMachineId, 'privateport' => $privateStart, 'privateendport' => $privateEnd, 'openfirewall' => 'false', 'networkid' => $networkId]);

        return new AsyncJob((string) $r['jobid'], 'add_forward', 'pending', null, null, (string) $r['id']);
    }

    public function createLoadBalancer(string $publicIpId, string $name, string $algorithm, string $protocol, int $publicPort, int $privatePort, ?string $networkId = null): AsyncJob
    {
        $r = $this->api->call('createLoadBalancerRule', ['publicipid' => $publicIpId, 'name' => $name, 'algorithm' => $algorithm, 'protocol' => $protocol,
            'publicport' => $publicPort, 'privateport' => $privatePort, 'openfirewall' => 'false', 'networkid' => $networkId]);

        return new AsyncJob((string) $r['jobid'], 'add_lb', 'pending', null, null, (string) $r['id']);
    }

    public function createStickinessPolicy(string $loadBalancerId, string $method, string $name, array $params): AsyncJob
    {
        $list = [];
        $i = 0;
        foreach ($params as $key => $value) {
            $list["param[{$i}].name"] = $key;
            $list["param[{$i}].value"] = $value;
            $i++;
        }
        $r = $this->api->call('createLBStickinessPolicy', ['lbruleid' => $loadBalancerId, 'methodname' => $method, 'name' => $name, ...$list]);

        return new AsyncJob((string) $r['jobid'], 'add_stickiness', 'pending', null, null, (string) ($r['id'] ?? ''));
    }

    public function deleteStickinessPolicy(string $policyId): AsyncJob
    {
        $r = $this->api->call('deleteLBStickinessPolicy', ['id' => $policyId]);

        return new AsyncJob((string) $r['jobid'], 'delete_stickiness', 'pending', null, null, $policyId);
    }

    public function deleteLoadBalancer(string $loadBalancerId): AsyncJob
    {
        $r = $this->api->call('deleteLoadBalancerRule', ['id' => $loadBalancerId]);

        return new AsyncJob((string) $r['jobid'], 'delete_lb', 'pending', null, null, $loadBalancerId);
    }

    public function assignToLoadBalancer(string $loadBalancerId, array $virtualMachineIds): AsyncJob
    {
        $r = $this->api->call('assignToLoadBalancerRule', ['id' => $loadBalancerId, 'virtualmachineids' => implode(',', $virtualMachineIds)]);

        return new AsyncJob((string) $r['jobid'], 'assign_lb', 'pending', null, null, $loadBalancerId);
    }

    public function removeFromLoadBalancer(string $loadBalancerId, array $virtualMachineIds): AsyncJob
    {
        $r = $this->api->call('removeFromLoadBalancerRule', ['id' => $loadBalancerId, 'virtualmachineids' => implode(',', $virtualMachineIds)]);

        return new AsyncJob((string) $r['jobid'], 'remove_lb', 'pending', null, null, $loadBalancerId);
    }

    public function createNetworkAclList(string $vpcId, string $name): AsyncJob
    {
        $r = $this->api->call('createNetworkACLList', ['vpcid' => $vpcId, 'name' => $name, 'description' => $name]);

        return new AsyncJob((string) $r['jobid'], 'add_acl_list', 'pending', null, null, (string) $r['id']);
    }

    public function createNetworkAclRule(string $listId, int $number, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, string $action, string $direction, ?int $icmpType = null, ?int $icmpCode = null, ?string $reason = null): AsyncJob
    {
        $r = $this->api->call('createNetworkACL', ['aclid' => $listId, 'number' => $number, 'protocol' => $protocol, 'cidrlist' => implode(',', $cidrs),
            'action' => ucfirst($action), 'traffictype' => ucfirst($direction), 'reason' => $reason,
            ...match ($protocol) {
                'icmp' => ['icmptype' => $icmpType ?? -1, 'icmpcode' => $icmpCode ?? -1], 'all' => [], default => ['startport' => $startPort, 'endport' => $endPort ?? $startPort]
            }]);

        return new AsyncJob((string) $r['jobid'], 'add_acl', 'pending', null, null, (string) $r['id']);
    }

    public function deleteNetworkAclRule(string $ruleId): AsyncJob
    {
        $r = $this->api->call('deleteNetworkACL', ['id' => $ruleId]);

        return new AsyncJob((string) $r['jobid'], 'delete_acl', 'pending', null, null, $ruleId);
    }

    public function createVpnGateway(string $vpcId): AsyncJob
    {
        $r = $this->api->call('createVpnGateway', ['vpcid' => $vpcId]);

        return new AsyncJob((string) $r['jobid'], 'add_gw_vpn', 'pending', null, null, (string) ($r['id'] ?? ''));
    }

    public function vpnGatewayAddress(string $gatewayId): ?string
    {
        $g = $this->api->list('listVpnGateways', 'vpngateway', ['id' => $gatewayId, 'listall' => true])[0] ?? null;

        return is_array($g) && isset($g['publicip']) ? (string) $g['publicip'] : null;
    }

    public function deleteVpnGateway(string $gatewayId): AsyncJob
    {
        $r = $this->api->call('deleteVpnGateway', ['id' => $gatewayId]);

        return new AsyncJob((string) $r['jobid'], 'delete_gw_vpn', 'pending', null, null, $gatewayId);
    }

    public function createVpnCustomerGateway(VpnCustomerGateway $gateway): AsyncJob
    {
        $r = $this->api->call('createVpnCustomerGateway', self::customerGatewayParams($gateway), post: true);

        return new AsyncJob((string) $r['jobid'], 'add_cgw_vpn', 'pending', null, null, (string) ($r['id'] ?? ''));
    }

    public function updateVpnCustomerGateway(string $customerGatewayId, VpnCustomerGateway $gateway): AsyncJob
    {
        $r = $this->api->call('updateVpnCustomerGateway', ['id' => $customerGatewayId, ...self::customerGatewayParams($gateway)], post: true);

        return new AsyncJob((string) $r['jobid'], 'update_cgw_vpn', 'pending', null, null, $customerGatewayId);
    }

    /** @return array<string, scalar> createVpnCustomerGateway / updateVpnCustomerGateway (the key goes in the POST body) */
    private static function customerGatewayParams(VpnCustomerGateway $gateway): array
    {
        return ['name' => $gateway->name, 'gateway' => $gateway->gateway, 'cidrlist' => implode(',', $gateway->cidrs), 'ipsecpsk' => $gateway->presharedKey,
            'ikepolicy' => $gateway->ikePolicy, 'esppolicy' => $gateway->espPolicy, 'ikelifetime' => $gateway->ikeLifetime, 'esplifetime' => $gateway->espLifetime,
            'dpd' => $gateway->deadPeerDetection, 'ikeversion' => $gateway->ikeVersion, 'forceencap' => $gateway->forceEncapsulation, 'splitconnections' => $gateway->splitConnections];
    }

    public function deleteVpnCustomerGateway(string $customerGatewayId): AsyncJob
    {
        $r = $this->api->call('deleteVpnCustomerGateway', ['id' => $customerGatewayId]);

        return new AsyncJob((string) $r['jobid'], 'delete_cgw_vpn', 'pending', null, null, $customerGatewayId);
    }

    public function createVpnConnection(string $gatewayId, string $customerGatewayId, bool $passive): AsyncJob
    {
        $r = $this->api->call('createVpnConnection', ['s2svpngatewayid' => $gatewayId, 's2scustomergatewayid' => $customerGatewayId, 'passive' => $passive]);

        return new AsyncJob((string) $r['jobid'], 'add_conn_vpn', 'pending', null, null, (string) ($r['id'] ?? ''));
    }

    public function vpnConnectionState(string $connectionId): ?string
    {
        $c = $this->api->list('listVpnConnections', 'vpnconnection', ['id' => $connectionId, 'listall' => true])[0] ?? null;

        return is_array($c) && isset($c['state']) ? (string) $c['state'] : null;
    }

    public function resetVpnConnection(string $connectionId): AsyncJob
    {
        $r = $this->api->call('resetVpnConnection', ['id' => $connectionId]);

        return new AsyncJob((string) $r['jobid'], 'reset_conn_vpn', 'pending', null, null, $connectionId);
    }

    public function deleteVpnConnection(string $connectionId): AsyncJob
    {
        $r = $this->api->call('deleteVpnConnection', ['id' => $connectionId]);

        return new AsyncJob((string) $r['jobid'], 'delete_conn_vpn', 'pending', null, null, $connectionId);
    }

    public function createPrivateGateway(string $vpcId, string $networkId, string $ipAddress, string $gateway, string $netmask, bool $sourceNat, ?string $aclListId): AsyncJob
    {
        $r = $this->api->call('createPrivateGateway', ['vpcid' => $vpcId, 'associatednetworkid' => $networkId, 'ipaddress' => $ipAddress, 'gateway' => $gateway, 'netmask' => $netmask,
            'sourcenatsupported' => $sourceNat, 'aclid' => $aclListId]);

        return new AsyncJob((string) $r['jobid'], 'add_pgw', 'pending', null, null, (string) ($r['id'] ?? ''));
    }

    public function deletePrivateGateway(string $gatewayId): AsyncJob
    {
        $r = $this->api->call('deletePrivateGateway', ['id' => $gatewayId]);

        return new AsyncJob((string) $r['jobid'], 'delete_pgw', 'pending', null, null, $gatewayId);
    }

    public function createStaticRoute(string $gatewayId, string $cidr): AsyncJob
    {
        $r = $this->api->call('createStaticRoute', ['gatewayid' => $gatewayId, 'cidr' => $cidr]);

        return new AsyncJob((string) $r['jobid'], 'add_route_pgw', 'pending', null, null, (string) ($r['id'] ?? ''));
    }

    public function deleteStaticRoute(string $routeId): AsyncJob
    {
        $r = $this->api->call('deleteStaticRoute', ['id' => $routeId]);

        return new AsyncJob((string) $r['jobid'], 'delete_route_pgw', 'pending', null, null, $routeId);
    }

    public function deleteNetworkAclList(string $listId): AsyncJob
    {
        $r = $this->api->call('deleteNetworkACLList', ['id' => $listId]);

        return new AsyncJob((string) $r['jobid'], 'delete_acl_list', 'pending', null, null, $listId);
    }

    public function defaultNetworkAclList(string $name): string
    {
        return (string) (collect($this->api->list('listNetworkACLLists', 'networkacllist', ['name' => $name]))->first()['id'] ?? throw new ProviderError("CloudStack has no {$name} ACL list."));
    }

    public function replaceNetworkAcl(string $networkId, string $listId): AsyncJob
    {
        $r = $this->api->call('replaceNetworkACLList', ['networkid' => $networkId, 'aclid' => $listId]);

        return new AsyncJob((string) $r['jobid'], 'replace_acl', 'pending', null, null, $networkId);
    }

    public function deletePortForwardingRule(string $ruleId): AsyncJob
    {
        $r = $this->api->call('deletePortForwardingRule', ['id' => $ruleId]);

        return new AsyncJob((string) $r['jobid'], 'delete_forward', 'pending', null, null, $ruleId);
    }

    public function vpc(string $vpcId): ?Vpc
    {
        $v = $this->api->list('listVPCs', 'vpc', ['id' => $vpcId, 'listall' => true])[0] ?? null;
        if ($v === null) {
            return null;
        }
        $nat = $this->api->list('listPublicIpAddresses', 'publicipaddress', ['vpcid' => $vpcId, 'issourcenat' => true, 'listall' => true])[0]['ipaddress'] ?? null;

        return new Vpc((string) $v['id'], (string) $v['name'], (string) $v['zoneid'], (string) $v['cidr'], (string) ($v['state'] ?? 'Enabled'), is_string($nat) ? $nat : null);
    }

    public function deleteVpc(string $vpcId): AsyncJob
    {
        return $this->startJob('deleteVPC', 'delete_vpc', ['id' => $vpcId], resourceId: $vpcId);
    }

    public function createVpcTier(string $name, string $zoneId, string $offeringId, string $vpcId, string $cidr, ?string $gateway = null, ?string $aclListId = null): Network
    {
        [$address, $bits] = explode('/', $cidr);
        $base = ip2long($address) & (-1 << (32 - (int) $bits));
        // Tiers start with the VPC's "default_allow" ACL; customers narrow it with network ACLs later.
        $acl = $aclListId ?? collect($this->api->list('listNetworkACLLists', 'networkacllist', ['name' => 'default_allow']))->first()['id'] ?? null;
        $n = $this->api->call('createNetwork', array_filter(['name' => $name, 'displaytext' => $name, 'zoneid' => $zoneId, 'networkofferingid' => $offeringId, 'vpcid' => $vpcId,
            'gateway' => $gateway ?? long2ip($base + 1), 'netmask' => long2ip(-1 << (32 - (int) $bits)), 'aclid' => $acl]))['network'] ?? throw new ProviderError('CloudStack did not return the tier.');

        return self::toNetwork($n);
    }

    public function deleteNetwork(string $networkId): AsyncJob
    {
        return $this->startJob('deleteNetwork', 'delete_network', ['id' => $networkId], resourceId: $networkId);
    }

    public function createVolume(string $name, string $zoneId, int $sizeGb, ?string $diskOfferingId = null, bool $fixedSize = false, ?string $snapshotId = null): AsyncJob
    {
        if ($snapshotId !== null) {
            $r = $this->api->call('createVolume', ['name' => $name, 'zoneid' => $zoneId, 'snapshotid' => $snapshotId]);

            return new AsyncJob((string) $r['jobid'], 'create_volume', 'pending', null, null, (string) $r['id']);
        }
        $offering = $diskOfferingId ?? throw new ProviderError('Choose the disk offering for volumes in the region\'s Volumes service first.');
        $r = $this->api->call('createVolume', ['name' => $name, 'zoneid' => $zoneId, 'diskofferingid' => $offering, 'size' => $fixedSize ? null : $sizeGb]);

        return new AsyncJob((string) $r['jobid'], 'create_volume', 'pending', null, null, (string) $r['id']);
    }

    public function attachVolume(string $volumeId, string $virtualMachineId): AsyncJob
    {
        return $this->startJob('attachVolume', 'attach', ['id' => $volumeId, 'virtualmachineid' => $virtualMachineId], $virtualMachineId, $volumeId);
    }

    public function detachVolume(string $volumeId): AsyncJob
    {
        return $this->startJob('detachVolume', 'detach', ['id' => $volumeId], resourceId: $volumeId);
    }

    public function deleteVolume(string $volumeId): AsyncJob
    {
        // deleteVolume answers at once (no job): reported as a finished job so callers settle it the same way.
        $this->api->call('deleteVolume', ['id' => $volumeId]);

        return new AsyncJob('sync-'.Str::uuid7(), 'delete_volume', 'succeeded', null, null, $volumeId);
    }

    public function volume(string $volumeId): ?Volume
    {
        $v = $this->api->list('listVolumes', 'volume', ['id' => $volumeId, 'listall' => true])[0] ?? null;

        return $v === null ? null : new Volume((string) $v['id'], (string) $v['name'], (string) $v['state'], (string) $v['zoneid'], self::gb($v['size'] ?? 0),
            isset($v['virtualmachineid']) ? (string) $v['virtualmachineid'] : null, isset($v['deviceid']) ? (int) $v['deviceid'] : null);
    }

    public function changeVolumeOffering(string $volumeId, string $diskOfferingId, ?int $sizeGb = null): AsyncJob
    {
        return $this->startJob('changeOfferingForVolume', 'resize', ['id' => $volumeId, 'diskofferingid' => $diskOfferingId, 'size' => $sizeGb, 'shrinkok' => false], resourceId: $volumeId);
    }

    public function resizeVolume(string $volumeId, int $sizeGb): AsyncJob
    {
        return $this->startJob('resizeVolume', 'resize', ['id' => $volumeId, 'size' => $sizeGb], resourceId: $volumeId);
    }

    public function createSnapshot(string $volumeId, string $name): AsyncJob
    {
        $r = $this->api->call('createSnapshot', ['volumeid' => $volumeId, 'name' => $name]);

        return new AsyncJob((string) $r['jobid'], 'create_snapshot', 'pending', null, null, (string) $r['id']);
    }

    public function deleteSnapshot(string $snapshotId): AsyncJob
    {
        return $this->startJob('deleteSnapshot', 'delete_snapshot', ['id' => $snapshotId], resourceId: $snapshotId);
    }

    public function revertSnapshot(string $snapshotId): AsyncJob
    {
        return $this->startJob('revertSnapshot', 'revert_snapshot', ['id' => $snapshotId], resourceId: $snapshotId);
    }

    public function snapshot(string $snapshotId): ?Snapshot
    {
        $s = $this->api->list('listSnapshots', 'snapshot', ['id' => $snapshotId, 'listall' => true])[0] ?? null;
        if ($s !== null) {
            return new Snapshot((string) $s['id'], (string) ($s['volumeid'] ?? ''), (string) $s['state'], self::gb($s['virtualsize'] ?? $s['physicalsize'] ?? 0));
        }
        $vm = $this->api->list('listVMSnapshot', 'vmSnapshot', ['vmsnapshotid' => $snapshotId, 'listall' => true])[0] ?? null;

        return $vm === null ? null : new Snapshot((string) $vm['id'], '', (string) $vm['state'], 0);
    }

    public function createSnapshotPolicy(string $volumeId, string $interval, string $schedule, string $timezone, int $keep): string
    {
        $r = $this->api->call('createSnapshotPolicy', ['volumeid' => $volumeId, 'intervaltype' => strtoupper($interval), 'schedule' => $schedule, 'timezone' => $timezone, 'maxsnaps' => $keep]);

        return (string) ($r['snapshotpolicy']['id'] ?? throw new ProviderError('CloudStack did not return the snapshot policy.'));
    }

    public function deleteSnapshotPolicy(string $policyId): void
    {
        $this->api->call('deleteSnapshotPolicies', ['id' => $policyId]);
    }

    public function recurringSnapshots(string $volumeId): array
    {
        $found = [];
        foreach ($this->api->list('listSnapshots', 'snapshot', ['volumeid' => $volumeId, 'listall' => true]) as $s) {
            if (strtoupper((string) ($s['snapshottype'] ?? 'MANUAL')) !== 'MANUAL' && ($s['state'] ?? '') === 'BackedUp') {
                $found[] = new Snapshot((string) $s['id'], $volumeId, 'BackedUp', self::gb($s['virtualsize'] ?? $s['physicalsize'] ?? 0), (string) ($s['name'] ?? ''), isset($s['created']) ? (string) $s['created'] : null);
            }
        }

        return $found;
    }

    public function createVmSnapshot(string $virtualMachineId, string $name, bool $withMemory = false): AsyncJob
    {
        $r = $this->api->call('createVMSnapshot', ['virtualmachineid' => $virtualMachineId, 'name' => $name, 'snapshotmemory' => $withMemory]);

        return new AsyncJob((string) $r['jobid'], 'create_vm_snapshot', 'pending', $virtualMachineId, null, isset($r['id']) ? (string) $r['id'] : null);
    }

    public function revertToVmSnapshot(string $vmSnapshotId): AsyncJob
    {
        return $this->startJob('revertToVMSnapshot', 'revert_vm_snapshot', ['vmsnapshotid' => $vmSnapshotId], resourceId: $vmSnapshotId);
    }

    public function deleteVmSnapshot(string $vmSnapshotId): AsyncJob
    {
        return $this->startJob('deleteVMSnapshot', 'delete_vm_snapshot', ['vmsnapshotid' => $vmSnapshotId], resourceId: $vmSnapshotId);
    }

    public function renameVirtualMachine(string $virtualMachineId, ?string $hostname, ?string $displayName): void
    {
        $this->api->call('updateVirtualMachine', array_filter(['id' => $virtualMachineId, 'name' => $hostname, 'displayname' => $displayName], static fn ($v): bool => $v !== null));
    }

    public function createSecurityGroup(string $name, ?string $description): string
    {
        $r = $this->api->call('createSecurityGroup', ['name' => $name, 'description' => $description]);

        return (string) ($r['securitygroup']['id'] ?? throw new ProviderError('CloudStack did not return the security group.'));
    }

    public function deleteSecurityGroup(string $groupId): void
    {
        $this->api->call('deleteSecurityGroup', ['id' => $groupId]);
    }

    public function addSecurityGroupRule(string $groupId, string $direction, string $protocol, ?int $startPort, ?int $endPort, string $cidr): AsyncJob
    {
        $r = $this->api->call($direction === 'egress' ? 'authorizeSecurityGroupEgress' : 'authorizeSecurityGroupIngress', ['securitygroupid' => $groupId, 'protocol' => $protocol, 'cidrlist' => $cidr,
            ...match ($protocol) {
                'icmp' => ['icmptype' => -1, 'icmpcode' => -1], 'all' => [], default => ['startport' => $startPort, 'endport' => $endPort ?? $startPort]
            }]);

        return new AsyncJob((string) $r['jobid'], 'add_sg_rule', 'pending', null, null, null);
    }

    public function removeSecurityGroupRule(string $direction, string $ruleId): AsyncJob
    {
        return $this->startJob($direction === 'egress' ? 'revokeSecurityGroupEgress' : 'revokeSecurityGroupIngress', 'remove_sg_rule', ['id' => $ruleId], null, $ruleId);
    }

    /** The cloud's id of a security group rule just added (its job doesn't give it): the one matching it. */
    public function securityGroupRuleId(string $groupId, string $direction, string $protocol, ?int $startPort, ?int $endPort, string $cidr): ?string
    {
        $group = $this->api->list('listSecurityGroups', 'securitygroup', ['id' => $groupId, 'listall' => true])[0] ?? [];
        foreach ((array) ($group[$direction.'rule'] ?? []) as $rule) {
            if (is_array($rule) && strtolower((string) ($rule['protocol'] ?? '')) === $protocol && ($rule['cidr'] ?? null) === $cidr
                && ($protocol === 'icmp' || $protocol === 'all' || ((int) ($rule['startport'] ?? 0) === $startPort && (int) ($rule['endport'] ?? 0) === ($endPort ?? $startPort)))) {
                return (string) $rule['ruleid'];
            }
        }

        return null;
    }

    public function setVmSecurityGroups(string $virtualMachineId, array $groupIds): void
    {
        $this->api->call('updateVirtualMachine', ['id' => $virtualMachineId, 'securitygroupids' => implode(',', $groupIds)]);
    }

    public function createEgressRule(string $networkId, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, array $destCidrs): AsyncJob
    {
        $r = $this->api->call('createEgressFirewallRule', ['networkid' => $networkId, 'protocol' => $protocol, 'cidrlist' => implode(',', $cidrs),
            'destcidrlist' => $destCidrs === [] ? null : implode(',', $destCidrs),
            ...match ($protocol) {
                'icmp' => ['icmptype' => -1, 'icmpcode' => -1], 'all' => [], default => ['startport' => $startPort, 'endport' => $endPort ?? $startPort]
            }]);

        return new AsyncJob((string) $r['jobid'], 'add_egress', 'pending', null, null, (string) ($r['id'] ?? ''));
    }

    public function deleteEgressRule(string $ruleId): AsyncJob
    {
        return $this->startJob('deleteEgressFirewallRule', 'delete_egress', ['id' => $ruleId], null, $ruleId);
    }

    public function updateNetwork(string $networkId, string $name, ?string $description): AsyncJob
    {
        return $this->startJob('updateNetwork', 'update_network', ['id' => $networkId, 'name' => $name, 'displaytext' => $description ?? $name], null, $networkId);
    }

    public function restartNetwork(string $networkId, bool $cleanup): AsyncJob
    {
        return $this->startJob('restartNetwork', 'restart_network', ['id' => $networkId, 'cleanup' => $cleanup], null, $networkId);
    }

    public function updateVpc(string $vpcId, string $name, ?string $description): AsyncJob
    {
        return $this->startJob('updateVPC', 'update_vpc', ['id' => $vpcId, 'name' => $name, 'displaytext' => $description ?? $name], null, $vpcId);
    }

    public function restartVpc(string $vpcId, bool $cleanup): AsyncJob
    {
        return $this->startJob('restartVPC', 'restart_vpc', ['id' => $vpcId, 'cleanup' => $cleanup], null, $vpcId);
    }

    public function createAffinityGroup(string $name, string $type, ?string $description): AsyncJob
    {
        $r = $this->api->call('createAffinityGroup', ['name' => $name, 'type' => $type, 'description' => $description]);

        return new AsyncJob((string) $r['jobid'], 'create_affinity_group', 'pending', null, null, isset($r['id']) ? (string) $r['id'] : null);
    }

    public function deleteAffinityGroup(string $groupId): AsyncJob
    {
        return $this->startJob('deleteAffinityGroup', 'delete_affinity_group', ['id' => $groupId], null, $groupId);
    }

    /** @param  list<string>  $groupIds */
    public function setAffinityGroups(string $virtualMachineId, array $groupIds): AsyncJob
    {
        // An empty list clears them: CloudStack takes the parameter given empty.
        return $this->startJob('updateVMAffinityGroup', 'set_affinity', ['id' => $virtualMachineId, 'affinitygroupids' => $groupIds === [] ? ' ' : implode(',', $groupIds)], $virtualMachineId);
    }

    public function createVmSchedule(string $virtualMachineId, string $action, string $cron, string $timezone, ?string $start, ?string $end, bool $enabled, ?string $description): string
    {
        $r = $this->api->call('createVMSchedule', self::schedule($virtualMachineId, $action, $cron, $timezone, $start, $end, $enabled, $description), post: true);

        return (string) ($r['vmschedule']['id'] ?? throw new ProviderError('CloudStack did not return the schedule.'));
    }

    public function updateVmSchedule(string $virtualMachineId, string $scheduleId, string $action, string $cron, string $timezone, ?string $start, ?string $end, bool $enabled, ?string $description): void
    {
        $params = self::schedule($virtualMachineId, $action, $cron, $timezone, $start, $end, $enabled, $description);
        unset($params['virtualmachineid'], $params['action']);   // a schedule keeps its machine and action in CloudStack
        $this->api->call('updateVMSchedule', ['id' => $scheduleId, ...$params], post: true);
    }

    public function deleteVmSchedule(string $virtualMachineId, string $scheduleId): void
    {
        $this->api->call('deleteVMSchedule', ['virtualmachineid' => $virtualMachineId, 'id' => $scheduleId]);
    }

    /** @return array<string, scalar|null> */
    private static function schedule(string $virtualMachineId, string $action, string $cron, string $timezone, ?string $start, ?string $end, bool $enabled, ?string $description): array
    {
        return ['virtualmachineid' => $virtualMachineId, 'action' => $action, 'schedule' => $cron, 'timezone' => $timezone, 'startdate' => $start, 'enddate' => $end,
            'enabled' => $enabled, 'description' => $description ?? strtolower($action).' '.$cron];
    }

    public function vmSettings(string $virtualMachineId): array
    {
        $vm = $this->api->list('listVirtualMachines', 'virtualmachine', ['id' => $virtualMachineId, 'listall' => true])[0] ?? [];

        return array_map('strval', array_filter((array) ($vm['details'] ?? []), 'is_scalar'));
    }

    public function vmSettingOptions(string $virtualMachineId): array
    {
        return $this->detailOptions($virtualMachineId);
    }

    public function updateVmSettings(string $virtualMachineId, array $settings): void
    {
        $params = ['id' => $virtualMachineId];
        foreach ($settings as $key => $value) {
            $params["details[0].{$key}"] = $value;
        }
        $this->api->call('updateVirtualMachine', $params, post: true);
    }

    /** @return array<string, list<string>> CloudStack's VM detail keys and their suggested values (none: free text) */
    private function detailOptions(?string $virtualMachineId): array
    {
        $r = $this->api->call('listDetailOptions', array_filter(['resourcetype' => 'UserVm', 'resourceid' => $virtualMachineId]));
        $details = (array) ($r['detailoptions']['details'] ?? []);
        ksort($details);

        return array_map(static fn (mixed $values): array => array_values(array_map('strval', array_filter((array) $values, 'is_scalar'))), $details);
    }

    public function nics(string $virtualMachineId): array
    {
        $vm = $this->api->list('listVirtualMachines', 'virtualmachine', ['id' => $virtualMachineId, 'listall' => true])[0] ?? [];
        $nics = array_map(static fn (array $n): VmNic => new VmNic((string) $n['id'], (string) ($n['networkid'] ?? ''), isset($n['ipaddress']) ? (string) $n['ipaddress'] : null,
            isset($n['macaddress']) ? (string) $n['macaddress'] : null, (bool) ($n['isdefault'] ?? false)), array_values(array_filter((array) ($vm['nic'] ?? []), 'is_array')));
        usort($nics, static fn (VmNic $a, VmNic $b): int => (int) $b->isDefault <=> (int) $a->isDefault);

        return $nics;
    }

    public function addNic(string $virtualMachineId, string $networkId, ?string $ipAddress = null): AsyncJob
    {
        return $this->startJob('addNicToVirtualMachine', 'add_nic', ['virtualmachineid' => $virtualMachineId, 'networkid' => $networkId, 'ipaddress' => $ipAddress], $virtualMachineId);
    }

    public function removeNic(string $virtualMachineId, string $nicId): AsyncJob
    {
        return $this->startJob('removeNicFromVirtualMachine', 'remove_nic', ['virtualmachineid' => $virtualMachineId, 'nicid' => $nicId], $virtualMachineId);
    }

    public function setDefaultNic(string $virtualMachineId, string $nicId): AsyncJob
    {
        return $this->startJob('updateDefaultNicForVirtualMachine', 'default_nic', ['virtualmachineid' => $virtualMachineId, 'nicid' => $nicId], $virtualMachineId);
    }

    public function reinstallVirtualMachine(string $virtualMachineId, string $templateId): AsyncJob
    {
        return $this->startJob('restoreVirtualMachine', 'reinstall', ['virtualmachineid' => $virtualMachineId, 'templateid' => $templateId], $virtualMachineId);
    }

    public function resetSshKey(string $virtualMachineId, string $publicKey): AsyncJob
    {
        return $this->vmJob('resetSSHKeyForVirtualMachine', 'reset_ssh_key', $virtualMachineId, ['keypairs' => $this->keyPair($publicKey)]);
    }

    /**
     * The key pair holding a public key, in the account (or project) the cloud acts for: registered once, under a name
     * from the key itself, so the same key is found again (also when it was registered under another name).
     */
    private function keyPair(string $publicKey): string
    {
        $name = 'portal-'.substr(hash('sha256', trim($publicKey)), 0, 20);
        if ($this->api->list('listSSHKeyPairs', 'sshkeypair', ['name' => $name, 'listall' => true]) !== []) {
            return $name;
        }
        try {
            $this->api->call('registerSSHKeyPair', ['name' => $name, 'publickey' => trim($publicKey)], post: true);

            return $name;
        } catch (ProviderError $error) {
            // Already there under another name: CloudStack finds it by its MD5 fingerprint.
            $parts = preg_split('/\s+/', trim($publicKey)) ?: [];
            $body = base64_decode((string) ($parts[1] ?? ''), true);
            $fingerprint = $body === false ? null : implode(':', str_split(md5($body), 2));
            $found = $fingerprint === null ? null : ($this->api->list('listSSHKeyPairs', 'sshkeypair', ['fingerprint' => $fingerprint, 'listall' => true])[0]['name'] ?? null);

            return is_string($found) ? $found : throw $error;
        }
    }

    public function consoleUrl(string $virtualMachineId, ?string $clientAddress = null): string
    {
        $r = $this->api->call('createConsoleEndpoint', ['virtualmachineid' => $virtualMachineId, 'clientaddress' => $clientAddress]);
        $endpoint = is_array($r['consoleendpoint'] ?? null) ? $r['consoleendpoint'] : $r;
        if (($endpoint['success'] ?? true) === false || ! is_string($endpoint['url'] ?? null) || $endpoint['url'] === '') {
            throw new ProviderError((string) ($endpoint['details'] ?? 'CloudStack did not open a console for this machine.'));
        }

        return (string) $endpoint['url'];
    }

    public function resetPassword(string $virtualMachineId, #[\SensitiveParameter] string $password): AsyncJob
    {
        return $this->vmJob('resetPasswordForVirtualMachine', 'reset_password', $virtualMachineId, ['password' => $password]);
    }

    public function scaleVirtualMachine(string $virtualMachineId, string $computeOfferingId, ?int $cpu = null, ?int $memoryMb = null): AsyncJob
    {
        return $this->vmJob('scaleVirtualMachine', 'scale', $virtualMachineId, ['serviceofferingid' => $computeOfferingId, ...$this->customSize($computeOfferingId, $cpu, $memoryMb)]);
    }

    /**
     * A custom compute offering takes the plan's CPU and memory, and a CPU speed when the offering leaves it open
     * (CloudStack refuses a speed on an offering that fixes one).
     *
     * @return array<string, int|null>
     */
    private function customSize(string $computeOfferingId, ?int $cpu, ?int $memoryMb): array
    {
        if ($cpu === null) {
            return [];
        }
        $offering = $this->api->list('listServiceOfferings', 'serviceoffering', ['id' => $computeOfferingId])[0] ?? [];

        return ['details[0].cpuNumber' => $cpu, 'details[0].memory' => $memoryMb]
            + (empty($offering['cpuspeed']) ? ['details[0].cpuSpeed' => (int) $this->setting('custom_cpu_speed_mhz', 2000)] : []);
    }

    public function virtualMachineMetrics(string $virtualMachineId): ?VirtualMachineMetrics
    {
        $m = $this->api->list('listVirtualMachinesMetrics', 'virtualmachine', ['id' => $virtualMachineId, 'listall' => true])[0] ?? null;
        if ($m === null) {
            return null;
        }
        $root = $this->api->list('listVolumes', 'volume', ['virtualmachineid' => $virtualMachineId, 'type' => 'ROOT', 'listall' => true])[0] ?? null;

        return new VirtualMachineMetrics((float) rtrim((string) ($m['cpuused'] ?? '0'), '%'), (int) ($m['memorykbs'] ?? 0), (int) ($m['memoryintfreekbs'] ?? 0),
            (int) ($m['diskkbsread'] ?? 0), (int) ($m['diskkbswrite'] ?? 0), (int) ($m['networkkbsread'] ?? 0), (int) ($m['networkkbswrite'] ?? 0),
            isset($root['physicalsize']) ? (int) $root['physicalsize'] : null);
    }

    public function kubernetesVersions(?string $zoneId = null): array
    {
        return array_map(static fn (array $v): KubernetesVersion => new KubernetesVersion((string) $v['id'], (string) ($v['name'] ?? $v['semanticversion']),
            (string) ($v['semanticversion'] ?? ''), (int) ($v['mincpunumber'] ?? 2), (int) ($v['minmemory'] ?? 2048), (bool) ($v['supportsha'] ?? false),
            (bool) ($v['supportsautoscaling'] ?? false), ($v['state'] ?? 'Enabled') === 'Enabled', ($v['isostate'] ?? 'Ready') === 'Ready', isset($v['zoneid']) ? (string) $v['zoneid'] : null),
            $this->api->list('listKubernetesSupportedVersions', 'kubernetessupportedversion', array_filter(['zoneid' => $zoneId])));
    }

    public function kubernetesClusters(): array
    {
        return array_map(fn (array $c): KubernetesCluster => self::kubernetesClusterFrom($c), $this->api->list('listKubernetesClusters', 'kubernetescluster', []));
    }

    public function kubernetesCluster(string $clusterId): ?KubernetesCluster
    {
        $found = $this->api->list('listKubernetesClusters', 'kubernetescluster', ['id' => $clusterId]);

        return $found === [] ? null : self::kubernetesClusterFrom($found[0]);
    }

    public function createKubernetesCluster(CreateKubernetesCluster $request): AsyncJob
    {
        $r = $this->api->call('createKubernetesCluster', array_filter([
            'name' => $request->name, 'description' => $request->description ?? $request->name, 'zoneid' => $request->zoneId, 'kubernetesversionid' => $request->versionId,
            'serviceofferingid' => $request->computeOfferingId, 'size' => $request->workers, 'controlnodes' => $request->controlNodes, 'keypair' => $request->sshPublicKey === null ? null : $this->keyPair($request->sshPublicKey),
            'networkid' => $request->networkId, 'noderootdisksize' => $request->rootDiskGb, 'clustertype' => 'CloudManaged',
        ], static fn (mixed $v): bool => $v !== null && $v !== ''));

        return new AsyncJob((string) ($r['jobid'] ?? throw new ProviderError('CloudStack gave no job for createKubernetesCluster.')), 'create_kubernetes', 'pending', null, null,
            isset($r['id']) ? (string) $r['id'] : null);
    }

    public function startKubernetesCluster(string $clusterId): AsyncJob
    {
        return $this->startJob('startKubernetesCluster', 'start_kubernetes', ['id' => $clusterId], null, $clusterId);
    }

    public function stopKubernetesCluster(string $clusterId): AsyncJob
    {
        return $this->startJob('stopKubernetesCluster', 'stop_kubernetes', ['id' => $clusterId], null, $clusterId);
    }

    public function deleteKubernetesCluster(string $clusterId): AsyncJob
    {
        return $this->startJob('deleteKubernetesCluster', 'delete_kubernetes', ['id' => $clusterId], null, $clusterId);
    }

    public function scaleKubernetesCluster(string $clusterId, ?int $workers = null, ?string $computeOfferingId = null, array $removeNodeIds = [],
        ?bool $autoscaling = null, ?int $minSize = null, ?int $maxSize = null): AsyncJob
    {
        return $this->startJob('scaleKubernetesCluster', 'scale_kubernetes', array_filter([
            'id' => $clusterId, 'size' => $workers, 'serviceofferingid' => $computeOfferingId, 'nodeids' => $removeNodeIds === [] ? null : implode(',', $removeNodeIds),
            'autoscalingenabled' => $autoscaling === null ? null : ($autoscaling ? 'true' : 'false'), 'minsize' => $minSize, 'maxsize' => $maxSize,
        ], static fn (mixed $v): bool => $v !== null), null, $clusterId);
    }

    public function upgradeKubernetesCluster(string $clusterId, string $versionId): AsyncJob
    {
        return $this->startJob('upgradeKubernetesCluster', 'upgrade_kubernetes', ['id' => $clusterId, 'kubernetesversionid' => $versionId], null, $clusterId);
    }

    public function buckets(): array
    {
        return array_map(fn (array $b): Bucket => $this->toBucket($b), $this->api->list('listBuckets', 'bucket', []));
    }

    public function bucket(string $bucketId): ?Bucket
    {
        $found = $this->api->list('listBuckets', 'bucket', ['id' => $bucketId])[0] ?? null;

        return $found === null ? null : $this->toBucket($found);
    }

    public function createBucket(CreateBucket $request): AsyncJob
    {
        $r = $this->api->call('createBucket', array_filter(['name' => $request->name, 'objectstorageid' => $request->objectStoreId, 'quota' => $request->quotaGb,
            'policy' => $request->policy, 'versioning' => $request->versioning ? 'true' : null], static fn (mixed $v): bool => $v !== null), post: true);

        return new AsyncJob((string) $r['jobid'], 'create_bucket', 'pending', null, null, isset($r['id']) ? (string) $r['id'] : null);
    }

    public function updateBucket(string $bucketId, ?int $quotaGb = null, ?string $policy = null, ?bool $versioning = null): void
    {
        $this->api->call('updateBucket', array_filter(['id' => $bucketId, 'quota' => $quotaGb, 'policy' => $policy,
            'versioning' => $versioning === null ? null : ($versioning ? 'true' : 'false')], static fn (mixed $v): bool => $v !== null), post: true);
    }

    public function deleteBucket(string $bucketId): void
    {
        $this->api->call('deleteBucket', ['id' => $bucketId], post: true);
    }

    public function bucketCredentials(string $bucketId): ?array
    {
        $found = $this->api->list('listBuckets', 'bucket', ['id' => $bucketId])[0] ?? null;
        $access = $found['accesskey'] ?? null;
        $secret = $found['usersecretkey'] ?? null;

        return is_string($access) && is_string($secret) ? ['access_key' => $access, 'secret_key' => $secret] : null;
    }

    /** @param  array<string, mixed>  $b */
    private function toBucket(array $b): Bucket
    {
        return new Bucket((string) $b['id'], (string) ($b['name'] ?? ''), (string) ($b['state'] ?? ''), (int) ($b['size'] ?? 0),
            isset($b['quota']) && is_numeric($b['quota']) && (int) $b['quota'] > 0 ? (int) $b['quota'] : null, (string) ($b['policy'] ?? 'private'),
            (bool) ($b['versioning'] ?? false), (bool) ($b['encryption'] ?? false), (bool) ($b['objectlocking'] ?? false),
            isset($b['url']) ? (string) $b['url'] : null, isset($b['objectstorageid']) ? (string) $b['objectstorageid'] : null);
    }

    public function autoscaleGroup(string $groupId): ?AutoscaleGroup
    {
        $g = $this->api->list('listAutoScaleVmGroups', 'autoscalevmgroup', ['id' => $groupId])[0] ?? null;
        if ($g === null) {
            return null;
        }
        $counters = array_flip($this->autoscaleCounters());   // counter id => metric
        $rule = function (array $policies, string $operator) use ($counters): ?AutoscaleRule {
            $policy = $policies[0] ?? null;
            $condition = is_array($policy) ? ($policy['conditions'][0] ?? null) : null;
            if (! is_array($policy) || ! is_array($condition)) {
                return null;
            }
            $metric = $counters[(string) ($condition['counterid'] ?? '')] ?? (str_contains(strtolower((string) ($condition['countername'] ?? '')), 'memory') ? 'memory' : 'cpu');

            return new AutoscaleRule($metric, strtoupper((string) ($condition['relationaloperator'] ?? $operator)), (int) ($condition['threshold'] ?? 0), (int) ($policy['duration'] ?? 0));
        };
        $members = array_map(static fn (array $vm): AutoscaleMember => new AutoscaleMember((string) $vm['id'], (string) ($vm['name'] ?? ''), (string) ($vm['state'] ?? ''),
            isset($vm['nic'][0]['ipaddress']) ? (string) $vm['nic'][0]['ipaddress'] : null), $this->api->list('listVirtualMachines', 'virtualmachine', ['autoscalevmgroupid' => $groupId, 'listall' => true]));

        return new AutoscaleGroup((string) $g['id'], (string) ($g['name'] ?? ''), strtolower((string) ($g['state'] ?? '')), (int) ($g['minmembers'] ?? 0), (int) ($g['maxmembers'] ?? 0),
            isset($g['lbruleid']) ? (string) $g['lbruleid'] : null, $rule((array) ($g['scaleuppolicies'] ?? []), 'GT'), $rule((array) ($g['scaledownpolicies'] ?? []), 'LT'), $members);
    }

    public function createAutoscaleGroup(CreateAutoscaleGroup $request): string
    {
        $counters = $this->autoscaleCounters();
        $made = ['condition' => [], 'policy' => [], 'profile' => null];
        try {
            $policy = function (AutoscaleRule $rule, string $action) use ($counters, &$made, $request): string {
                $counter = $counters[$rule->metric] ?? throw new ProviderError("This cloud can't scale on {$rule->metric}.");
                $condition = (string) ($this->runJob('createCondition', ['counterid' => $counter, 'relationaloperator' => $rule->operator, 'threshold' => $rule->threshold])['condition']['id'] ?? '');
                $made['condition'][] = $condition;
                $id = (string) ($this->runJob('createAutoScalePolicy', ['action' => $action, 'conditionids' => $condition, 'duration' => $rule->durationSeconds,
                    'quiettime' => $request->quietSeconds, 'name' => "{$request->name}-".strtolower($action)])['autoscalepolicy']['id'] ?? '');
                $made['policy'][] = $id;

                return $id;
            };
            $up = $policy($request->scaleUp, 'ScaleUp');
            $down = $policy($request->scaleDown, 'ScaleDown');
            $deploy = array_filter(['networkids' => $request->networkId, 'keypairs' => $request->sshPublicKey === null ? null : $this->keyPair($request->sshPublicKey),
                'rootdisksize' => $request->rootDiskGb], static fn (mixed $v): bool => $v !== null);
            $params = ['zoneid' => $request->zoneId, 'serviceofferingid' => $request->computeOfferingId, 'templateid' => $request->templateId, 'expungevmgraceperiod' => 30];
            $i = 0;
            foreach ($deploy as $name => $value) {   // a map: otherdeployparams[0].name / .value
                $params["otherdeployparams[{$i}].name"] = $name;
                $params["otherdeployparams[{$i}].value"] = (string) $value;
                $i++;
            }
            $made['profile'] = (string) ($this->runJob('createAutoScaleVmProfile', $params, true)['autoscalevmprofile']['id'] ?? '');
            $group = (string) ($this->runJob('createAutoScaleVmGroup', ['name' => $request->name, 'lbruleid' => $request->lbRuleId, 'minmembers' => $request->minMembers,
                'maxmembers' => $request->maxMembers, 'scaleuppolicyids' => $up, 'scaledownpolicyids' => $down, 'vmprofileid' => $made['profile'],
                'interval' => $request->intervalSeconds], true)['autoscalevmgroup']['id'] ?? '');
            if ($group === '') {
                throw new ProviderError('CloudStack did not return the autoscale group.');
            }
            if (($this->autoscaleGroup($group)->state ?? 'enabled') === 'disabled') {
                $this->runJob('enableAutoScaleVmGroup', ['id' => $group]);
            }

            return $group;
        } catch (Throwable $error) {
            // Nothing left half made: the pieces made so far are removed (best effort).
            foreach ([...array_map(static fn (string $id): array => ['deleteAutoScalePolicy', $id], $made['policy']),
                ...array_map(static fn (string $id): array => ['deleteCondition', $id], $made['condition']),
                ...($made['profile'] ? [['deleteAutoScaleVmProfile', $made['profile']]] : [])] as [$command, $id]) {
                try {
                    $this->runJob($command, ['id' => $id]);
                } catch (Throwable) {
                }
            }
            throw $error instanceof ProviderError ? $error : new ProviderError($error->getMessage());
        }
    }

    public function setAutoscaleGroupEnabled(string $groupId, bool $enabled): void
    {
        $this->runJob($enabled ? 'enableAutoScaleVmGroup' : 'disableAutoScaleVmGroup', ['id' => $groupId]);
    }

    public function updateAutoscaleGroup(string $groupId, int $minMembers, int $maxMembers, AutoscaleRule $scaleUp, AutoscaleRule $scaleDown): void
    {
        $g = $this->api->list('listAutoScaleVmGroups', 'autoscalevmgroup', ['id' => $groupId])[0] ?? throw new ProviderError('Unknown autoscale group.');
        $wasEnabled = strtolower((string) ($g['state'] ?? '')) !== 'disabled';
        if ($wasEnabled) {
            $this->runJob('disableAutoScaleVmGroup', ['id' => $groupId]);   // CloudStack changes a group only while disabled
        }
        try {
            $counters = $this->autoscaleCounters();
            foreach ([[$g['scaleuppolicies'][0] ?? null, $scaleUp], [$g['scaledownpolicies'][0] ?? null, $scaleDown]] as [$policy, $rule]) {
                if (! is_array($policy)) {
                    continue;
                }
                $condition = $policy['conditions'][0] ?? null;
                $counter = $counters[$rule->metric] ?? throw new ProviderError("This cloud can't scale on {$rule->metric}.");
                if (is_array($condition) && (string) ($condition['counterid'] ?? '') === $counter) {
                    $this->runJob('updateCondition', ['id' => (string) $condition['id'], 'relationaloperator' => $rule->operator, 'threshold' => $rule->threshold]);
                    $this->runJob('updateAutoScalePolicy', ['id' => (string) $policy['id'], 'duration' => $rule->durationSeconds]);

                    continue;
                }
                // Another metric: CloudStack can't change a condition's counter, so a new condition replaces it.
                $new = (string) ($this->runJob('createCondition', ['counterid' => $counter, 'relationaloperator' => $rule->operator, 'threshold' => $rule->threshold])['condition']['id'] ?? '');
                $this->runJob('updateAutoScalePolicy', ['id' => (string) $policy['id'], 'duration' => $rule->durationSeconds, 'conditionids' => $new]);
                if (is_array($condition)) {
                    try {
                        $this->runJob('deleteCondition', ['id' => (string) $condition['id']]);
                    } catch (ProviderError) {
                    }
                }
            }
            $this->runJob('updateAutoScaleVmGroup', ['id' => $groupId, 'minmembers' => $minMembers, 'maxmembers' => $maxMembers]);
        } finally {
            if ($wasEnabled) {
                $this->runJob('enableAutoScaleVmGroup', ['id' => $groupId]);
            }
        }
    }

    public function deleteAutoscaleGroup(string $groupId): void
    {
        $g = $this->api->list('listAutoScaleVmGroups', 'autoscalevmgroup', ['id' => $groupId])[0] ?? null;
        if ($g === null) {
            return;
        }
        $this->runJob('deleteAutoScaleVmGroup', ['id' => $groupId, 'cleanup' => 'true']);   // its machines are destroyed with it
        foreach ([...(array) ($g['scaleuppolicies'] ?? []), ...(array) ($g['scaledownpolicies'] ?? [])] as $policy) {
            try {
                $this->runJob('deleteAutoScalePolicy', ['id' => (string) $policy['id']]);
                foreach ((array) ($policy['conditions'] ?? []) as $condition) {
                    $this->runJob('deleteCondition', ['id' => (string) $condition['id']]);
                }
            } catch (ProviderError) {
            }
        }
        if (isset($g['vmprofileid'])) {
            try {
                $this->runJob('deleteAutoScaleVmProfile', ['id' => (string) $g['vmprofileid']]);
            } catch (ProviderError) {
            }
        }
    }

    /** @return array<string, string> metric (cpu, memory) => the virtual router's counter id */
    private function autoscaleCounters(): array
    {
        $out = [];
        foreach ($this->api->list('listCounters', 'counter', ['provider' => 'VirtualRouter']) as $c) {
            $source = strtoupper((string) ($c['source'] ?? ''));
            if (in_array($source, ['CPU', 'MEMORY'], true)) {
                $out[$source === 'CPU' ? 'cpu' : 'memory'] = (string) $c['id'];
            }
        }

        return $out;
    }

    /**
     * Runs an async command and waits for it (up to 3 minutes): its result, or a ProviderError with CloudStack's reason.
     *
     * @param  array<string, scalar|null>  $params
     * @return array<string, mixed>
     */
    private function runJob(string $command, array $params, bool $post = false): array
    {
        $r = $this->api->call($command, $params, post: $post);
        if (! isset($r['jobid'])) {
            return $r;
        }
        for ($try = 0; $try < 180; $try++) {
            $j = $this->api->call('queryAsyncJobResult', ['jobid' => (string) $r['jobid']]);
            $status = (int) ($j['jobstatus'] ?? 0);
            if ($status === 2) {
                throw new ProviderError((string) ($j['jobresult']['errortext'] ?? "CloudStack could not run {$command}."));
            }
            if ($status === 1) {
                return is_array($j['jobresult'] ?? null) ? $j['jobresult'] : [];
            }
            usleep(1_000_000);
        }
        throw new ProviderError("CloudStack is still running {$command}; try again in a minute.");
    }

    public function publicIpRules(string $publicIpId): array
    {
        $int = static fn (mixed $v): ?int => is_numeric($v) ? (int) $v : null;
        $firewall = array_map(static fn (array $r): array => ['protocol' => (string) ($r['protocol'] ?? ''), 'start_port' => $int($r['startport'] ?? null),
            'end_port' => $int($r['endport'] ?? null), 'cidrs' => (string) ($r['cidrlist'] ?? '')], $this->api->list('listFirewallRules', 'firewallrule', ['ipaddressid' => $publicIpId, 'listall' => true]));
        $forwarding = array_map(static fn (array $r): array => ['protocol' => (string) ($r['protocol'] ?? ''), 'public_start' => (int) ($r['publicport'] ?? 0),
            'public_end' => (int) ($r['publicendport'] ?? $r['publicport'] ?? 0), 'private_start' => (int) ($r['privateport'] ?? 0), 'private_end' => (int) ($r['privateendport'] ?? $r['privateport'] ?? 0),
            'virtual_machine_id' => (string) ($r['virtualmachineid'] ?? ''), 'virtual_machine_name' => isset($r['virtualmachinename']) ? (string) $r['virtualmachinename'] : null],
            $this->api->list('listPortForwardingRules', 'portforwardingrule', ['ipaddressid' => $publicIpId, 'listall' => true]));
        $balancing = array_map(fn (array $r): array => ['name' => (string) ($r['name'] ?? ''), 'algorithm' => (string) ($r['algorithm'] ?? ''), 'protocol' => (string) ($r['protocol'] ?? 'tcp'),
            'public_port' => (int) ($r['publicport'] ?? 0), 'private_port' => (int) ($r['privateport'] ?? 0),
            'virtual_machine_ids' => array_map(static fn (array $vm): string => (string) ($vm['id'] ?? ''),
                $this->api->list('listLoadBalancerRuleInstances', 'loadbalancerruleinstance', ['id' => (string) ($r['id'] ?? ''), 'listall' => true]))],
            $this->api->list('listLoadBalancerRules', 'loadbalancerrule', ['publicipid' => $publicIpId, 'listall' => true]));

        return ['firewall' => $firewall, 'port_forwarding' => $forwarding, 'load_balancing' => $balancing];
    }

    public function kubernetesConfig(string $clusterId): ?string
    {
        try {
            $r = $this->api->call('getKubernetesClusterConfig', ['id' => $clusterId]);
        } catch (ProviderError) {
            return null;   // not ready yet
        }
        $config = $r['clusterconfig']['configdata'] ?? $r['configdata'] ?? null;

        return is_string($config) && $config !== '' ? $config : null;
    }

    /** @param  array<string, mixed>  $c */
    private static function kubernetesClusterFrom(array $c): KubernetesCluster
    {
        $nodes = [];
        foreach (is_array($c['virtualmachines'] ?? null) ? $c['virtualmachines'] : [] as $vm) {
            $name = (string) ($vm['name'] ?? $vm['displayname'] ?? '');
            // Newer CloudStack marks the node type; older ones name it ({cluster}-control-…, {cluster}-etcd-…, {cluster}-node-…).
            $role = match (true) {
                ($vm['iscontrolnode'] ?? false) === true || str_contains($name, '-control-') => 'control',
                ($vm['isetcdnode'] ?? false) === true || str_contains($name, '-etcd-') => 'etcd',
                default => 'worker',
            };
            $nodes[] = new KubernetesNode((string) $vm['id'], $name, (string) ($vm['state'] ?? 'Unknown'), $role, isset($vm['ipaddress']) ? (string) $vm['ipaddress'] : null,
                isset($vm['serviceofferingid']) ? (string) $vm['serviceofferingid'] : null);
        }

        return new KubernetesCluster((string) $c['id'], (string) ($c['name'] ?? ''), (string) ($c['state'] ?? 'Unknown'), (string) ($c['zoneid'] ?? ''),
            isset($c['kubernetesversionid']) ? (string) $c['kubernetesversionid'] : null, isset($c['kubernetesversionname']) ? (string) $c['kubernetesversionname'] : null,
            (int) ($c['size'] ?? 0), (int) ($c['controlnodes'] ?? $c['masternodes'] ?? 1), isset($c['serviceofferingid']) ? (string) $c['serviceofferingid'] : null,
            isset($c['networkid']) ? (string) $c['networkid'] : null, isset($c['ipaddressid']) ? (string) $c['ipaddressid'] : null, isset($c['ipaddress']) ? (string) $c['ipaddress'] : null,
            isset($c['endpoint']) ? (string) $c['endpoint'] : null, (bool) ($c['autoscalingenabled'] ?? false), isset($c['minsize']) ? (int) $c['minsize'] : null,
            isset($c['maxsize']) ? (int) $c['maxsize'] : null, isset($c['keypair']) ? (string) $c['keypair'] : null, $nodes);
    }

    public function job(string $jobId): AsyncJob
    {
        if (str_starts_with($jobId, 'sync-')) {
            return new AsyncJob($jobId, 'sync', 'succeeded', null);
        }
        $j = $this->api->call('queryAsyncJobResult', ['jobid' => $jobId]);
        $status = match ((int) ($j['jobstatus'] ?? 0)) {
            1 => 'succeeded', 2 => 'failed', default => 'pending'
        };
        $result = is_array($j['jobresult'] ?? null) ? $j['jobresult'] : [];
        $instance = isset($j['jobinstanceid']) ? (string) $j['jobinstanceid'] : null;
        $isVm = ($j['jobinstancetype'] ?? '') === 'VirtualMachine';

        return new AsyncJob($jobId, self::operation((string) ($j['cmd'] ?? '')), $status, $isVm ? $instance : (isset($result['virtualmachine']['id']) ? (string) $result['virtualmachine']['id'] : null),
            $status === 'failed' ? (string) ($result['errortext'] ?? 'CloudStack reported the job failed.') : null, $isVm ? null : $instance);
    }

    /** @param  array<string, scalar|null>  $params */
    private function vmJob(string $command, string $operation, string $virtualMachineId, array $params = []): AsyncJob
    {
        return $this->startJob($command, $operation, ['id' => $virtualMachineId, ...$params], $virtualMachineId);
    }

    /**
     * Runs a short update job and waits for it (up to 15 s), so the caller can show its error at once.
     *
     * @param  array<string, mixed>  $params
     */
    private function runShortJob(string $command, array $params): void
    {
        $r = $this->api->call($command, $params);
        for ($try = 0; $try < 30 && isset($r['jobid']); $try++) {
            $job = $this->job((string) $r['jobid']);
            if ($job->status === 'failed') {
                throw new ProviderError($job->error ?? "CloudStack could not run {$command}.");
            }
            if ($job->isFinished()) {
                return;
            }
            usleep(500_000);
        }
    }

    public function updateNetworkAclList(string $listId, string $name, ?string $description): void
    {
        $this->runShortJob('updateNetworkACLList', ['id' => $listId, 'name' => $name, 'description' => $description ?? $name]);
    }

    public function updatePortForwardingRule(string $ruleId, string $virtualMachineId, int $privateStart, int $privateEnd): void
    {
        $this->runShortJob('updatePortForwardingRule', ['id' => $ruleId, 'virtualmachineid' => $virtualMachineId, 'privateport' => $privateStart, 'privateendport' => $privateEnd]);
    }

    public function updateNetworkAclRule(string $ruleId, int $number, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, string $action, string $direction, ?int $icmpType = null, ?int $icmpCode = null, ?string $reason = null): void
    {
        $this->runShortJob('updateNetworkACLItem', ['id' => $ruleId, 'number' => $number, 'protocol' => $protocol, 'cidrlist' => implode(',', $cidrs), 'action' => $action,
            'traffictype' => $direction === 'egress' ? 'Egress' : 'Ingress', 'reason' => $reason,
            ...match ($protocol) {
                'icmp' => ['icmptype' => $icmpType ?? -1, 'icmpcode' => $icmpCode ?? -1], 'all' => [], default => ['startport' => $startPort, 'endport' => $endPort ?? $startPort]
            }]);
    }

    public function updateLoadBalancer(string $loadBalancerId, string $name, string $algorithm): void
    {
        $this->runShortJob('updateLoadBalancerRule', ['id' => $loadBalancerId, 'name' => $name, 'algorithm' => $algorithm]);
    }

    /** @param  array<string, scalar|null>  $params */
    private function startJob(string $command, string $operation, array $params, ?string $virtualMachineId = null, ?string $resourceId = null): AsyncJob
    {
        $r = $this->api->call($command, $params);

        return new AsyncJob((string) ($r['jobid'] ?? throw new ProviderError("CloudStack gave no job for {$command}.")), $operation, 'pending', $virtualMachineId, null, $resourceId);
    }

    private function setting(string $key, mixed $default): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    /** @param  array<string, mixed>  $n */
    private static function toNetwork(array $n): Network
    {
        return new Network((string) $n['id'], (string) $n['name'], (string) $n['zoneid'], (string) ($n['networkofferingid'] ?? ''), (string) ($n['cidr'] ?? ''),
            (string) ($n['gateway'] ?? ''), (string) $n['state'], null);
    }

    /** CloudStack's VM states as the platform knows them (Running, Stopped, Starting, Stopping, Destroyed, Error…). */
    private static function vmState(string $state): string
    {
        return $state === 'Expunging' ? 'Destroyed' : $state;
    }

    private static function operation(string $cmd): string
    {
        // DeployVMCmd → deploy_vm, StartVMCmd → start_vm (acronyms stay one word).
        return strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', '_', Str::beforeLast(Str::afterLast($cmd, '.'), 'Cmd')));
    }

    private static function osFamily(string $osType): string
    {
        return str_contains(strtolower($osType), 'windows') ? 'windows' : 'linux';
    }

    private static function gb(mixed $bytes): int
    {
        return (int) ceil(((float) (is_numeric($bytes) ? $bytes : 0)) / 1073741824);
    }
}
