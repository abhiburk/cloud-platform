<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/**
 * What the platform needs from a cloud (design pack §3: only the Infrastructure module talks to it). Mirrors
 * CloudStack's model: zones, templates, compute offerings and virtual machines, with every change running as an
 * asynchronous job the caller polls. The simulated CloudStack implements it first; the real adapter later.
 */
interface CloudProvider
{
    /**
     * The account one organization's resources live in, in the connection's domain (created when missing, as a plain
     * user account with no personal details); returns its name. Needs domain-admin keys.
     */
    public function ensureAccount(string $name): string;

    /** Whether the cloud still has an account (e.g. after a test cloud's reset). */
    public function hasAccount(string $name): bool;

    /** Whether the cloud still has a project. */
    public function hasProject(string $projectId): bool;

    /** The same cloud acting for that account: what it creates belongs to the account. */
    public function forAccount(string $account): CloudProvider;

    /**
     * A project of the account the cloud acts for (forAccount), for connections mapping portal projects to the cloud's
     * (created when missing); returns its id. Providers without projects never get asked.
     */
    public function ensureProject(string $name, string $displayText): string;

    /**
     * Makes the connection's own account an admin of a project, so its keys may act on everything in it (CloudStack
     * checks some resources, like affinity groups, against project membership, even for a domain admin).
     */
    public function joinProject(string $projectId): void;

    /** Deletes an empty project (its portal project was deleted); refused while it holds anything. */
    public function deleteProject(string $projectId): void;

    /** Renames a project (its portal project was renamed). */
    public function renameProject(string $projectId, string $name, string $displayText): void;

    /** The same cloud creating in that project: what it creates belongs to the project, not the account itself. */
    public function forProject(string $projectId): CloudProvider;

    /** The provider id of a network's (or a VPC's) source NAT address, where remote access VPN runs; null when none. */
    public function sourceNatIpId(?string $networkId, ?string $vpcId = null): ?string;

    /** Remote access VPN (L2TP/IPsec) on that address; $ipRange: addresses given to clients. The job's resourceId is the VPN. */
    public function createRemoteAccessVpn(string $publicIpId, ?string $ipRange): AsyncJob;

    /** @return array{preshared_key: string|null, ip_range: string|null, public_ip: string|null, state: string}|null */
    public function remoteAccessVpn(string $publicIpId): ?array;

    public function deleteRemoteAccessVpn(string $publicIpId): AsyncJob;

    /** A VPN user of the account the cloud acts for (forAccount): signs in to all its remote access VPNs. */
    public function addVpnUser(string $username, #[\SensitiveParameter] string $password): AsyncJob;

    public function removeVpnUser(string $username): AsyncJob;

    /** What this cloud supports (the admin's forms follow it). */
    public function capabilities(): Capabilities;

    /**
     * What the cloud has of one kind, within a domain and its children when given (CloudStack's parent domain).
     *
     * @return list<InventoryItem>
     */
    public function inventory(InventoryKind $kind, ?string $domainId = null): array;

    /** @return list<Zone> */
    public function zones(): array;

    /** @return list<Template> */
    public function templates(string $zoneId): array;

    /** @return list<ComputeOffering> */
    public function computeOfferings(): array;

    public function deployVirtualMachine(DeployVirtualMachine $request): AsyncJob;

    public function startVirtualMachine(string $virtualMachineId): AsyncJob;

    public function stopVirtualMachine(string $virtualMachineId, bool $forced = false): AsyncJob;

    public function rebootVirtualMachine(string $virtualMachineId): AsyncJob;

    public function destroyVirtualMachine(string $virtualMachineId): AsyncJob;

    public function virtualMachine(string $virtualMachineId): ?VirtualMachine;

    /** Creates a security group in the account (or project) the cloud acts for; returns its id. */
    public function createSecurityGroup(string $name, ?string $description): string;

    public function deleteSecurityGroup(string $groupId): void;

    /** Adds a rule (direction ingress or egress; protocol tcp, udp, icmp or all; ports for tcp/udp; one CIDR). The job's resource is the rule's id. */
    public function addSecurityGroupRule(string $groupId, string $direction, string $protocol, ?int $startPort, ?int $endPort, string $cidr): AsyncJob;

    public function removeSecurityGroupRule(string $direction, string $ruleId): AsyncJob;

    /** The cloud's id of a rule just added (its job doesn't name it), found by what it is; null when not there. */
    public function securityGroupRuleId(string $groupId, string $direction, string $protocol, ?int $startPort, ?int $endPort, string $cidr): ?string;

    /**
     * Sets a stopped machine's security groups (all of them).
     *
     * @param  list<string>  $groupIds
     */
    public function setVmSecurityGroups(string $virtualMachineId, array $groupIds): void;

    /**
     * An isolated network's egress rule (CloudStack's createEgressFirewallRule): protocol tcp, udp, icmp or all, ports
     * for tcp/udp, from the network's addresses (cidrs) to destinations (destCidrs).
     *
     * @param  list<string>  $cidrs
     * @param  list<string>  $destCidrs
     */
    public function createEgressRule(string $networkId, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, array $destCidrs): AsyncJob;

    public function deleteEgressRule(string $ruleId): AsyncJob;

    /** Renames a network (name and display text). */
    public function updateNetwork(string $networkId, string $name, ?string $description): AsyncJob;

    /** Restarts a network's router; with cleanup it is made again (a short outage). */
    public function restartNetwork(string $networkId, bool $cleanup): AsyncJob;

    public function updateVpc(string $vpcId, string $name, ?string $description): AsyncJob;

    public function restartVpc(string $vpcId, bool $cleanup): AsyncJob;

    /** Creates an affinity group in the account (or project) the cloud acts for; type as CloudStack's ("host anti-affinity"…). */
    public function createAffinityGroup(string $name, string $type, ?string $description): AsyncJob;

    public function deleteAffinityGroup(string $groupId): AsyncJob;

    /**
     * Sets a stopped machine's affinity groups (all of them: an empty list leaves none).
     *
     * @param  list<string>  $groupIds
     */
    public function setAffinityGroups(string $virtualMachineId, array $groupIds): AsyncJob;

    /**
     * A machine schedule the cloud runs (CloudStack 4.19+ VM schedules): action START, STOP, FORCE_STOP or REBOOT at a
     * five-field cron expression in a time zone, from start to end ("Y-m-d H:i:s" in that zone; null: from now). Returns its id.
     */
    public function createVmSchedule(string $virtualMachineId, string $action, string $cron, string $timezone, ?string $start, ?string $end, bool $enabled, ?string $description): string;

    public function updateVmSchedule(string $virtualMachineId, string $scheduleId, string $action, string $cron, string $timezone, ?string $start, ?string $end, bool $enabled, ?string $description): void;

    public function deleteVmSchedule(string $virtualMachineId, string $scheduleId): void;

    /** @return array<string, string> a machine's settings (CloudStack's VM details) */
    public function vmSettings(string $virtualMachineId): array;

    /** @return array<string, list<string>> the settings a machine can take, each with its suggested values (none: free text) */
    public function vmSettingOptions(string $virtualMachineId): array;

    /**
     * Saves a stopped machine's settings: all of them (the cloud replaces the whole set).
     *
     * @param  array<string, string>  $settings
     */
    public function updateVmSettings(string $virtualMachineId, array $settings): void;

    /** @return list<VmNic> a machine's network interfaces, the default one first */
    public function nics(string $virtualMachineId): array;

    /** Adds a network interface on another network (an address in it, or the one given). */
    public function addNic(string $virtualMachineId, string $networkId, ?string $ipAddress = null): AsyncJob;

    /** Removes a network interface (not the default one). */
    public function removeNic(string $virtualMachineId, string $nicId): AsyncJob;

    /** Makes a network interface the default one (its network is where the machine's default route goes). */
    public function setDefaultNic(string $virtualMachineId, string $nicId): AsyncJob;

    /** Reinstalls a machine from another template (CloudStack's restoreVirtualMachine): its root disk starts over; it keeps its state. */
    public function reinstallVirtualMachine(string $virtualMachineId, string $templateId): AsyncJob;

    /** Puts a new SSH public key on a stopped machine (CloudStack's resetSSHKeyForVirtualMachine); it applies on the next start. */
    public function resetSshKey(string $virtualMachineId, string $publicKey): AsyncJob;

    /** Renames a machine: its hostname (stopped machines only) and/or its display name; null leaves one as it is. */
    public function renameVirtualMachine(string $virtualMachineId, ?string $hostname, ?string $displayName): void;

    /** A short-lived URL of a running machine's console in the browser (CloudStack 4.18+: createConsoleEndpoint). */
    public function consoleUrl(string $virtualMachineId, ?string $clientAddress = null): string;

    /** @return list<NetworkOffering> */
    public function networkOfferings(): array;

    /**
     * An isolated guest network in a zone (CloudStack createNetwork: synchronous, the network starts Allocated and is
     * implemented, with its virtual router and source NAT address, when its first machine is deployed).
     */
    public function createNetwork(string $name, string $zoneId, string $offeringId, string $cidr): Network;

    public function network(string $networkId): ?Network;

    /** Deletes a network with no machines (its router and addresses go with it); the job's resourceId is the network. */
    public function deleteNetwork(string $networkId): AsyncJob;

    /** An L2 network: no router, DHCP or addresses (customers address their machines); docs/NETWORKING.md. */
    public function createL2Network(string $name, string $zoneId, string $offeringId): Network;

    /** A public IP on an isolated network (docs/NETWORKING.md §1): a job; its resourceId is the IP. */
    public function acquirePublicIp(string $networkId): AsyncJob;

    public function publicIp(string $publicIpId): ?PublicIp;

    /** Static NAT: the IP sends everything to the machine, which must be on the IP's network (answers at once). */
    public function enableStaticNat(string $publicIpId, string $virtualMachineId, string $networkId): void;

    /** Stops sending the IP's traffic to its machine (the IP stays allocated). */
    public function disableStaticNat(string $publicIpId): AsyncJob;

    /** Gives the IP back (its static NAT and firewall rules go with it). */
    public function releasePublicIp(string $publicIpId): AsyncJob;

    /**
     * Allows inbound traffic to the IP (everything else is refused): TCP/UDP ports, or ICMP without ports.
     *
     * @param  list<string>  $cidrs  where it may come from
     */
    public function createFirewallRule(string $publicIpId, string $protocol, ?int $startPort, ?int $endPort, array $cidrs): AsyncJob;

    public function deleteFirewallRule(string $ruleId): AsyncJob;

    /** Public ports of the IP → the same number of private ports on a machine of the IP's network (TCP or UDP). */
    /** Points a port forwarding rule at another machine or private ports (public ports stay); waits for the short job. */
    public function updatePortForwardingRule(string $ruleId, string $virtualMachineId, int $privateStart, int $privateEnd): void;

    /**
     * Changes an ACL rule in place (CloudStack's updateNetworkACLItem); waits for the short job.
     *
     * @param  list<string>  $cidrs
     */
    public function updateNetworkAclRule(string $ruleId, int $number, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, string $action, string $direction, ?int $icmpType = null, ?int $icmpCode = null, ?string $reason = null): void;

    public function createPortForwardingRule(string $publicIpId, string $protocol, int $publicStart, int $publicEnd, string $virtualMachineId, int $privateStart, int $privateEnd, ?string $networkId = null): AsyncJob;

    public function deletePortForwardingRule(string $ruleId): AsyncJob;

    /** A network ACL list in a VPC (a job; resourceId: the list): rules in it apply to the tiers using it, everything else is denied. */
    public function createNetworkAclList(string $vpcId, string $name): AsyncJob;

    /** Renames an ACL list and sets its description; waits for CloudStack's short job, failing with its error. */
    public function updateNetworkAclList(string $listId, string $name, ?string $description): void;

    /**
     * A rule in an ACL list, applied in number order: protocol tcp/udp/icmp/all, action allow/deny, direction ingress/egress.
     *
     * ICMP: type and code (null: any); $reason: why the rule exists (shown in CloudStack).
     *
     * @param  list<string>  $cidrs
     */
    public function createNetworkAclRule(string $listId, int $number, string $protocol, ?int $startPort, ?int $endPort, array $cidrs, string $action, string $direction, ?int $icmpType = null, ?int $icmpCode = null, ?string $reason = null): AsyncJob;

    public function deleteNetworkAclRule(string $ruleId): AsyncJob;

    /** The tier uses this ACL list from now on. */
    public function replaceNetworkAcl(string $networkId, string $listId): AsyncJob;

    /** A VPC's site-to-site VPN gateway (one per VPC): the job's resourceId is the gateway. */
    public function createVpnGateway(string $vpcId): AsyncJob;

    /** The gateway's public address, or null when it is gone. */
    public function vpnGatewayAddress(string $gatewayId): ?string;

    public function deleteVpnGateway(string $gatewayId): AsyncJob;

    /** The customer's side of a VPN: the job's resourceId is the customer gateway. */
    public function createVpnCustomerGateway(VpnCustomerGateway $gateway): AsyncJob;

    public function deleteVpnCustomerGateway(string $customerGatewayId): AsyncJob;

    /** Changes the other side's details (CloudStack wants them all again, key included). */
    public function updateVpnCustomerGateway(string $customerGatewayId, VpnCustomerGateway $gateway): AsyncJob;

    /** Connects a VPC's VPN gateway to a customer gateway (passive: wait for the other side to start). */
    public function createVpnConnection(string $gatewayId, string $customerGatewayId, bool $passive): AsyncJob;

    /** The connection's state: Pending, Connected, Disconnected or Error; null when it is gone. */
    public function vpnConnectionState(string $connectionId): ?string;

    public function resetVpnConnection(string $connectionId): AsyncJob;

    public function deleteVpnConnection(string $connectionId): AsyncJob;

    /**
     * A VPC's private gateway (CloudStack createPrivateGateway with associatednetworkid): the VPC gets an address on
     * another network of the account, through which static routes send traffic. $aclListId: the list on the gateway
     * (null: default_allow). The job's resourceId is the gateway.
     */
    public function createPrivateGateway(string $vpcId, string $networkId, string $ipAddress, string $gateway, string $netmask, bool $sourceNat, ?string $aclListId): AsyncJob;

    public function deletePrivateGateway(string $gatewayId): AsyncJob;

    /** Sends traffic for $cidr through the private gateway. The job's resourceId is the route. */
    public function createStaticRoute(string $gatewayId, string $cidr): AsyncJob;

    public function deleteStaticRoute(string $routeId): AsyncJob;

    /** Deletes a VPC's ACL list (no tier may use it) and its rules. */
    public function deleteNetworkAclList(string $listId): AsyncJob;

    /** The id of CloudStack's built-in list default_allow or default_deny, for replaceNetworkAcl. */
    public function defaultNetworkAclList(string $name): string;

    /** A load balancer on an IP: public port → the same private port on its machines; algorithm roundrobin, leastconn or source. */
    /** Renames a load balancer and sets its algorithm; waits for CloudStack's short job, failing with its error. */
    public function updateLoadBalancer(string $loadBalancerId, string $name, string $algorithm): void;

    public function createLoadBalancer(string $publicIpId, string $name, string $algorithm, string $protocol, int $publicPort, int $privatePort, ?string $networkId = null): AsyncJob;

    /**
     * A public IP of a VPC (associateIpAddress with vpcid): it joins one tier with its first rule or static NAT, whose
     * calls then name the tier ($networkId). The job's resourceId is the IP.
     */
    public function acquireVpcPublicIp(string $vpcId): AsyncJob;

    public function deleteLoadBalancer(string $loadBalancerId): AsyncJob;

    /** @param  list<string>  $virtualMachineIds  machines of the IP's network */
    public function assignToLoadBalancer(string $loadBalancerId, array $virtualMachineIds): AsyncJob;

    /** @param  list<string>  $virtualMachineIds */
    public function removeFromLoadBalancer(string $loadBalancerId, array $virtualMachineIds): AsyncJob;

    /**
     * A load balancer's sticky sessions (one policy per balancer): LbCookie, AppCookie or SourceBased. The job's
     * resourceId is the policy.
     *
     * @param  array<string, string>  $params  e.g. cookie-name, holdtime, tablesize, expire
     */
    public function createStickinessPolicy(string $loadBalancerId, string $method, string $name, array $params): AsyncJob;

    public function deleteStickinessPolicy(string $policyId): AsyncJob;

    /** Backups (CloudStack Backup and Recovery): the machine follows a backup offering; the job's resourceId is the machine. */
    public function assignBackupOffering(string $virtualMachineId, string $backupOfferingId): AsyncJob;

    /** Stops backing the machine up; its backups go with it. */
    public function removeBackupOffering(string $virtualMachineId): AsyncJob;

    /** @param  'HOURLY'|'DAILY'|'WEEKLY'|'MONTHLY'  $interval */
    public function createBackupSchedule(string $virtualMachineId, string $interval): void;

    public function createBackup(string $virtualMachineId): AsyncJob;

    /** @return list<Backup> */
    public function backups(string $virtualMachineId): array;

    /** Restores the machine's disks from the backup (the machine stopped). */
    public function restoreBackup(string $backupId): AsyncJob;

    public function deleteBackup(string $backupId): AsyncJob;

    /** CloudStack restoreVolumeFromBackupAndAttachToVM: one disk of a backup becomes a new volume attached to the machine. */
    public function restoreBackupVolume(string $backupId, string $volumeId, string $virtualMachineId): AsyncJob;

    /**
     * The data disks attached to a machine (not its boot disk).
     *
     * @return list<Volume>
     */
    public function machineDataVolumes(string $virtualMachineId): array;

    /** Puts an ISO in the machine's CD drive (running or stopped); one at a time. */
    public function attachIso(string $isoId, string $virtualMachineId): AsyncJob;

    /** A customer's template or ISO from a URL (registerTemplate / registerIso, in the account or project the cloud acts for): its id. */
    public function registerImage(RegisterImage $request): string;

    /** Where the browser uploads a template or ISO file (getUploadParamsForTemplate / ForIso); the image exists from now, waiting for it. */
    public function imageUpload(RegisterImage $request): ImageUpload;

    /** A customer's template or ISO as it is now (null: gone). */
    public function imageStatus(string $kind, string $imageId): ?ImageStatus;

    /** Renames a customer's template or ISO, its description and OS type (updateTemplate / updateIso). */
    public function updateImage(string $kind, string $imageId, string $name, ?string $description, string $osTypeId): void;

    public function deleteImage(string $kind, string $imageId): AsyncJob;

    /**
     * CloudStack createTemplate: a template from a volume snapshot ($from snapshot) or a stopped machine's boot disk
     * ($from volume), in the account or project that owns it. The job's resource is the template.
     */
    public function createTemplateFrom(string $from, string $sourceId, string $name, ?string $description, string $osTypeId, bool $passwordEnabled, bool $sshKeyEnabled): AsyncJob;

    /**
     * The cloud's OS types (listOsTypes), for registering templates and ISOs.
     *
     * @return list<array{id: string, name: string}>
     */
    public function osTypes(): array;

    /** The hypervisor a zone runs (listHypervisors): a template is registered for it. */
    public function zoneHypervisor(string $zoneId): ?string;

    public function detachIso(string $virtualMachineId): AsyncJob;

    /** A VPC (docs/NETWORKING.md, VPCs): created by a job (resourceId: the VPC), Enabled once its router runs. */
    public function createVpc(string $name, string $zoneId, string $offeringId, string $cidr): AsyncJob;

    public function vpc(string $vpcId): ?Vpc;

    /** Refused while it still has tiers. */
    public function deleteVpc(string $vpcId): AsyncJob;

    /**
     * A tier: a network inside the VPC, with the region's tier network offering and a range inside the VPC's (CloudStack
     * takes it as gateway + netmask). $gateway: the tier's router address (the range's first when null); $aclListId: its
     * ACL list (default_allow when null).
     */
    public function createVpcTier(string $name, string $zoneId, string $offeringId, string $vpcId, string $cidr, ?string $gateway = null, ?string $aclListId = null): Network;

    /** A new empty data disk in a zone; the job's resourceId is the volume. */
    /**
     * A volume of a custom-size offering ($sizeGb), or of a fixed-size one ($fixedSize: the offering's own size), or a
     * copy of a volume snapshot ($snapshotId: its size and offering).
     */
    public function createVolume(string $name, string $zoneId, int $sizeGb, ?string $diskOfferingId = null, bool $fixedSize = false, ?string $snapshotId = null): AsyncJob;

    /** CloudStack changeOfferingForVolume: moves a volume to another disk offering (a custom one with $sizeGb); grow only. Op "resize". */
    public function changeVolumeOffering(string $volumeId, string $diskOfferingId, ?int $sizeGb = null): AsyncJob;

    /** Attaches a detached volume to a machine in the same zone. */
    public function attachVolume(string $volumeId, string $virtualMachineId): AsyncJob;

    public function detachVolume(string $volumeId): AsyncJob;

    /** Deletes a detached volume and its data. */
    public function deleteVolume(string $volumeId): AsyncJob;

    public function volume(string $volumeId): ?Volume;

    /** CloudStack resizeVolume: grows a volume (boot or data) to a larger size; never shrinks. */
    public function resizeVolume(string $volumeId, int $sizeGb): AsyncJob;

    /** CloudStack createSnapshot: a point-in-time copy of a volume (the job's resource is the snapshot). */
    public function createSnapshot(string $volumeId, string $name): AsyncJob;

    /** CloudStack deleteSnapshot. */
    public function deleteSnapshot(string $snapshotId): AsyncJob;

    /** CloudStack revertSnapshot: puts the volume back as it was; it must be detached, or its machine stopped. */
    public function revertSnapshot(string $snapshotId): AsyncJob;

    public function snapshot(string $snapshotId): ?Snapshot;

    /**
     * CloudStack createSnapshotPolicy: recurring snapshots of a volume, one policy per interval (hourly, daily, weekly,
     * monthly); $schedule as CloudStack's ("MM", "MM:HH", "MM:HH:D", "MM:HH:DD"); keeps the newest $keep. Returns its id.
     */
    public function createSnapshotPolicy(string $volumeId, string $interval, string $schedule, string $timezone, int $keep): string;

    public function deleteSnapshotPolicy(string $policyId): void;

    /**
     * The recurring snapshots the cloud has taken of a volume (not manual ones), backed up.
     *
     * @return list<Snapshot>
     */
    public function recurringSnapshots(string $volumeId): array;

    /** CloudStack createVMSnapshot (disk-only): every disk of the machine at once, running or stopped. */
    public function createVmSnapshot(string $virtualMachineId, string $name, bool $withMemory = false): AsyncJob;

    /** CloudStack revertToVMSnapshot: the machine must be stopped and stays stopped. */
    public function revertToVmSnapshot(string $vmSnapshotId): AsyncJob;

    /** CloudStack deleteVMSnapshot. */
    public function deleteVmSnapshot(string $vmSnapshotId): AsyncJob;

    /**
     * CloudStack resetPasswordForVirtualMachine: sets a new password on a stopped machine whose template takes one
     * (Windows); it applies at the next start. The password is ours, never stored by the platform.
     */
    public function resetPassword(string $virtualMachineId, #[\SensitiveParameter] string $password): AsyncJob;

    /** CloudStack scaleVirtualMachine: moves a stopped machine to another compute offering (bigger or smaller). */
    public function scaleVirtualMachine(string $virtualMachineId, string $computeOfferingId, ?int $cpu = null, ?int $memoryMb = null): AsyncJob;

    /** CloudStack listVirtualMachinesMetrics for one machine: null unless it is running. */
    public function virtualMachineMetrics(string $virtualMachineId): ?VirtualMachineMetrics;

    /**
     * Kubernetes versions the cloud can run (CloudStack listKubernetesSupportedVersions), in a zone or all.
     *
     * @return list<KubernetesVersion>
     */
    public function kubernetesVersions(?string $zoneId = null): array;

    /** @return list<KubernetesCluster> the account's Kubernetes clusters */
    public function kubernetesClusters(): array;

    /** One Kubernetes cluster with its nodes; null when it is gone. */
    public function kubernetesCluster(string $clusterId): ?KubernetesCluster;

    /** CloudStack createKubernetesCluster (CloudManaged): the job's resource is the cluster. */
    public function createKubernetesCluster(CreateKubernetesCluster $request): AsyncJob;

    public function startKubernetesCluster(string $clusterId): AsyncJob;

    public function stopKubernetesCluster(string $clusterId): AsyncJob;

    /** Deletes the cluster with its VMs (and the network and IP the cloud made for it). */
    public function deleteKubernetesCluster(string $clusterId): AsyncJob;

    /**
     * CloudStack scaleKubernetesCluster: workers, the worker plan, chosen nodes removed, autoscaling (on with min/max).
     *
     * @param  list<string>  $removeNodeIds
     */
    public function scaleKubernetesCluster(string $clusterId, ?int $workers = null, ?string $computeOfferingId = null, array $removeNodeIds = [],
        ?bool $autoscaling = null, ?int $minSize = null, ?int $maxSize = null): AsyncJob;

    public function upgradeKubernetesCluster(string $clusterId, string $versionId): AsyncJob;

    /** The cluster's kubeconfig (CloudStack getKubernetesClusterConfig); null before it is ready. */
    public function kubernetesConfig(string $clusterId): ?string;

    /**
     * The rules on a public IP the portal doesn't manage (a Kubernetes cluster's, which CloudStack makes): firewall,
     * port forwarding and load balancing, read only.
     *
     * @return array{firewall: list<array{protocol: string, start_port: int|null, end_port: int|null, cidrs: string}>,
     *     port_forwarding: list<array{protocol: string, public_start: int, public_end: int, private_start: int, private_end: int, virtual_machine_id: string, virtual_machine_name: string|null}>,
     *     load_balancing: list<array{name: string, algorithm: string, protocol: string, public_port: int, private_port: int, virtual_machine_ids: list<string>}>}
     */
    public function publicIpRules(string $publicIpId): array;

    // Object storage (docs/OBJECT_STORAGE.md): buckets in the account's object store.

    /** @return list<Bucket> the account's buckets */
    public function buckets(): array;

    public function bucket(string $bucketId): ?Bucket;

    public function createBucket(CreateBucket $request): AsyncJob;

    /** Changes what is given (null: unchanged). */
    public function updateBucket(string $bucketId, ?int $quotaGb = null, ?string $policy = null, ?bool $versioning = null): void;

    /** Deletes a bucket (CloudStack refuses one that isn't empty). */
    public function deleteBucket(string $bucketId): void;

    /**
     * The account's S3 keys (one pair for all its buckets).
     *
     * @return array{access_key: string, secret_key: string}|null
     */
    public function bucketCredentials(string $bucketId): ?array;

    // Autoscale groups (docs/MACHINE_AUTOSCALING.md). Whole operations: each runs CloudStack's steps and waits for them.

    public function autoscaleGroup(string $groupId): ?AutoscaleGroup;

    /** Creates the conditions, policies, machine profile and group (enabled); returns the group's id. */
    public function createAutoscaleGroup(CreateAutoscaleGroup $request): string;

    /** Pauses (disabled) or resumes (enabled) scaling. */
    public function setAutoscaleGroupEnabled(string $groupId, bool $enabled): void;

    /**
     * New size, polling interval and policies (the old policies and conditions are replaced).
     *
     * @param  list<AutoscalePolicy>  $policies
     */
    public function updateAutoscaleGroup(string $groupId, int $minMembers, int $maxMembers, int $intervalSeconds, array $policies): void;

    /** @return list<AutoscaleCounter> what conditions can measure on networks whose load balancer is `$provider` */
    public function autoscaleCounters(string $provider): array;

    /** Deletes the group with its members, policies, conditions and profile. */
    public function deleteAutoscaleGroup(string $groupId): void;

    /** The job's current state; a finished job has its result applied. */
    public function job(string $jobId): AsyncJob;
}
