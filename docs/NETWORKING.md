# Networking (plan approved 2026-12-01; N1 built)

Networking modelled on Apache CloudStack's **advanced zone** with **isolated guest networks**, the model most public
clouds built on CloudStack use. The simulated CloudStack implements the same objects and rules, so the real adapter
later only swaps the provider. Screens: canvas page "Networking" (https://claude.ai/artifact/3dC99RNbeZoV3Lt8rjHzHb).

## 1. CloudStack's model, and what we show

| CloudStack | What it is | In the portal |
|---|---|---|
| Zone | A data centre | Region (exists) |
| Network offering | A template for networks: which services (DHCP, DNS, Source NAT, Static NAT, Port forwarding, Firewall, Load balancer, VPN, User data), the provider (Virtual Router), default egress policy, bandwidth limit | Staff curate them like sizes (admin → Catalog → Network offerings), each with a CloudBill price; customers see 1–3 choices ("Standard network") |
| Isolated guest network | An account's private L3 network (CIDR, e.g. 10.1.1.0/24), served by a **virtual router (VR)** that gives DHCP/DNS and NATs to the internet | **Networks** page: create, view, delete |
| Network states | Allocated (no machines yet, nothing running) → Implemented (VR running, source NAT IP held) → Shutdown | Status badge; billing follows Implemented |
| Source NAT IP | The network's first public IP, acquired when it is implemented; all machines go out through it | Shown on the network ("Outbound address"), part of the network's price |
| Public IP address | Acquired **on a network** (`associateIpAddress networkid`), released when not used | Network → Public IPs: Acquire IP, Release |
| Static NAT | One public IP ↔ one machine, all ports (subject to firewall) | Public IP → "Point at a machine" |
| Port forwarding rule | Public IP:port(range) → machine:port(range), TCP/UDP; several machines can share one IP | Public IP → Port forwarding table |
| Firewall rule (ingress) | Allows traffic to a public IP: protocol, port range, source CIDRs. **Everything is blocked until allowed** | Public IP → Firewall table |
| Egress rule | Outbound from the network, against the offering's default (allow or deny) | Network → Outbound rules |
| Load balancer rule | Public IP:port → several machines, algorithm (round robin / least connections / source) | Later slice (N3) |
| VPC (tiers, ACLs), Site-to-site VPN, Remote access VPN, Shared networks | | Later; not in this plan |
| NIC | A machine's interface on a network (private IP from the CIDR); a machine has one per network | Machine → Networking: NICs |

A machine is always created **in a network** (CloudStack requires it in an advanced zone). It gets a private IP from
the network's CIDR; it reaches the internet through the network's source NAT; it is reached from the internet only
through a public IP (static NAT or port forwarding) **and** a firewall rule allowing it.

## 2. Customer flows

**First machine in a region:** the create-machine page has a **Network** section. Without a network in that region,
it offers "A new network, *default-mum-1*" (preselected, standard offering, 10.1.1.0/24) — created with the
machine, so beginners never see a separate step. With networks, they pick one (or "New network…").

**Reachable from the internet (replaces today's "Public IPv4 address" switch):** in the same section,
"Give it a public IP" (on by default). On creation the portal acquires an IP on the network, enables static NAT to
the machine and opens the sign-in port in the firewall (**SSH 22** for Linux, **RDP 3389** for Windows) from
"anywhere", with a choice of "only my current IP". Everything else stays closed until the customer adds rules.

**Networks page:** list (cards like machines: name, region, CIDR, offering, state, machines, public IPs, outbound
address). **Create network:** region, offering (cards with what it includes), name, CIDR (advanced, defaults
10.1.1.0/24; any RFC 1918 /16–/28), billing switch in the summary. **Delete:** only with no machines on it; its
public IPs are released.

**Network detail** (tabs, like CloudStack's network page):
- **Overview:** state, offering, CIDR, gateway, DNS, outbound (source NAT) address, egress default, price.
- **Machines:** NICs on this network (machine, private IP, status).
- **Public IPs:** Acquire IP; per IP: what it does (Outbound / Static NAT → machine / Port forwarding / Free), firewall rules count, price; Release.
- **Outbound rules:** egress rules (when the offering's default is "deny all", or to block specific traffic).

**Public IP detail** (drawer or page `/networks/{network}/public-ips/{ip}`):
- **Static NAT:** enable to one machine on the network / disable. (Not with port forwarding on the same IP — CloudStack's rule.)
- **Firewall:** rules (protocol TCP/UDP/ICMP, start–end port, source CIDRs); add / delete.
- **Port forwarding:** rules (protocol, public ports → machine, private ports); add / delete. (Not on a static NAT IP or the source NAT IP's reserved ports.)

**Machine detail → Networking card:** NICs (network, private IP), public IPs pointing at it (static NAT / forwarded
ports) with quick "Open a port", and its network's outbound address.

All destructive or traffic-changing actions confirm first (release IP, delete network, delete rule, disable static NAT).

## 3. Billing (CloudBill)

Following CloudStack's usage types (network offering, IP address), priced by CloudBill like everything else:

| What | CloudBill resource | Price (sample) | Billed |
|---|---|---|---|
| Network (VR + source NAT IP) | `network.network`, offering per network offering | hourly / monthly / yearly | while **Implemented** (from first machine until deleted or shut down), the CloudStack meaning of a running network |
| Extra public IP | `network.ip_address` (per IP record) | ₹0.41/h or ₹300/month (today's IPv4 prices) | from acquire until release, used or not |
| Firewall, port forwarding, static NAT, egress rules | — | free | — |
| Bandwidth (bytes out) | usage, later (metering slice) | per GB | later |

The machine's own IPv4 option goes away: a machine's address is a network public IP (billed as above). Existing local
test machines keep their registered IPv4 until destroyed.

## 4. Rules the simulator enforces (as CloudStack does)

- Network CIDR: private (RFC 1918), /16–/28, no overlap with the account's other networks in the zone; gateway = first
  host; the VR takes the gateway; machines get the next free addresses.
- Implemented on the first machine deploy (VR started, source NAT IP acquired); stays implemented while machines exist;
  delete only with no machines (expunges VR, releases all IPs).
- Public IPs only on an implemented network; the source NAT IP cannot be released or static-NATed.
- Static NAT: one machine per IP, the machine must be on that network; no port forwarding on a static NAT IP.
- Port forwarding: public port ranges may not overlap on one IP; private ports any; target machine on that network.
- Firewall: rules per public IP; ingress denied unless a rule allows it; CIDR list valid.
- Every change is an async job (VR reprogramming), with failure injection for error screens.

## 5. API (Laravel resource routes)

```
GET|POST   /organizations/{org}/networks                       index | store
GET|DELETE /organizations/{org}/networks/{network}             show | destroy
GET|POST   /organizations/{org}/networks/{network}/public-ips  index | store (acquire)
GET|DELETE /organizations/{org}/public-ips/{public_ip}         show | destroy (release)          (shallow)
POST|DELETE /organizations/{org}/public-ips/{public_ip}/static-nat   enable {virtual_machine_id} | disable
GET|POST   /organizations/{org}/public-ips/{public_ip}/firewall-rules
DELETE     /organizations/{org}/firewall-rules/{firewall_rule}
GET|POST   /organizations/{org}/public-ips/{public_ip}/port-forwarding-rules
DELETE     /organizations/{org}/port-forwarding-rules/{port_forwarding_rule}
GET|POST   /organizations/{org}/networks/{network}/egress-rules
DELETE     /organizations/{org}/egress-rules/{egress_rule}
POST       /organizations/{org}/networks/estimate
```
Portal pages: `/networks`, `/networks/create`, `/networks/:network`, `/networks/:network/public-ips/:publicIp`.
Create machine sends `network_id` (or `new_network`) and `public_ip: {enabled, allow: 'anywhere'|'my_ip'}`.

## 6. Slices

| Slice | Scope |
|---|---|
| **N1 Networks** ✓ | network offerings (catalog + admin), simulator networks/VR, create/list/detail/delete, machines created in a network (default network auto-created), network billing, cards/list view on every resource list. The machine's IPv4 switch stays until N2 |
| **N2 Public IPs and firewall** ✓ (machine IPs) | acquire/release, static NAT, firewall rules, the create-machine "public IP + open SSH/RDP" shortcut, machine Networking card. Still to come: extra IPs acquired on a network by hand (billed per IP), "only my current IP" |
| **N3 Port forwarding and egress** ✓ (port forwarding, extra IPs; egress rules still to come) | port forwarding rules, egress rules, network detail tabs complete |
| Later | load balancers, VPC with tiers and ACLs, VPN, shared networks, bandwidth metering, IPv6 |

## 7. Decisions (my recommendation; confirm or change)

1. **Isolated networks first** (not shared "direct" networks): matches the IP-on-network flow you described.
2. **Default network** auto-created with the first machine in a region, so a first machine stays one page.
3. **Network billed while implemented**, its outbound address included; extra IPs billed per IP; rules free.
4. **Public IP + sign-in port opened by default** on new machines, closable; everything else closed (CloudStack's default-deny ingress).
5. One network offering to start ("Standard": DHCP, DNS, Source NAT, Static NAT, Port forwarding, Firewall; egress allow-all), more added by staff.

## 8. N1 as built

- **Provider:** `CloudProvider::networkOfferings()`, `createNetwork()` (synchronous, Allocated), `network()`,
  `deleteNetwork()` (async job; refused while machines are live). `deployVirtualMachine` takes the network: an
  Allocated network is implemented then (source NAT IP), and the machine takes the next free address after the gateway.
  CIDR rules live in `Modules\Infrastructure\Cidr` (private, /16–/28, overlap check).
- **Catalog:** `catalog_network_offerings` synced from the provider; staff link each to CloudBill prices (an hourly usage
  price on meter `network.network.hours` plus a fixed-term offering, like sizes) and enable it.
- **Network module:** `networks` table (allocated → implemented → deleting → deleted, unique live name per organization),
  `machines.network_id`, `compute_limits.max_networks` (default 5, `PLATFORM_MAX_NETWORKS`).
  `Networks` service: create (limit, name, CIDR and wallet checks), `defaultFor()` (`default-<region>`, created with a
  first machine), delete, refresh. `platform:networks:sync` every minute finishes CloudBill calls.
- **Billing:** `network.network` registered when the network is implemented (first machine), at the cycle chosen when it
  was created; terminated when deleted. A machine order that would implement a network includes the network's price in
  its estimate and wallet check.
- **API:** `GET|POST /networks`, `GET|DELETE /networks/{network}`, `POST /networks/estimate` (also suggests a free range).
  Machine create and estimate take `network_id` (empty: the region's default network).
- **Portal:** `/networks` (cards or list), `/networks/create`, `/networks/:network` (Overview, Machines); a Network section
  on the create-machine page; the network on the machine page. Machines, volumes and networks remember the cards/list
  choice per page in the browser.
- **Existing machines** created before N1 have no network; they keep working and show none.

## N2 as built (2026-12-04)

- A machine ordered with a public IPv4 on an isolated network: once it runs, the portal acquires an IP on its network
  (`associateIpAddress`), points it at the machine (`enableStaticNat`) and opens the sign-in port (SSH 22, RDP 3389
  for Windows) from anywhere (`createFirewallRule`). The machine's `public_ip` is that address. Billing is unchanged:
  the machine's IPv4 price (`network.ip_address`, registered with the machine). Destroying the machine releases the IP
  (`disassociateIpAddress`), its rules with it.
- `public_ips` (acquiring → ready → releasing → released, or failed) and `firewall_rules` (adding → active → deleting →
  deleted, or failed) follow CloudStack's jobs; settled when read and by `platform:networks:sync`.
- API: `GET /public-ips/{id}` (address, rules), `POST /public-ips/{id}/firewall-rules` (protocol tcp/udp/icmp, ports,
  IPv4 sources; anywhere when left out; at most 50 per IP), `DELETE /firewall-rules/{id}`. Machine JSON has
  `public_ip_id`. Portal: machine → Networking → Firewall (presets SSH, RDP, HTTP, HTTPS, Ping).
- L2, shared networks and VPC tiers get no public IPv4 from us (VPC tiers: with network ACLs, later).
- **Extra IPs (N3, 2026-12-04):** Network → Public IPs → Acquire IP: an IP on an isolated network, billed per IP
  (`network.ip_address`, hourly at the public IPv4 price) from acquire until release, counted in the public IPv4 limit.
  **Port forwarding** on it: public ports (one or a range) → the same number of ports on a machine of the network
  (`createPortForwardingRule`, `openfirewall=false`: the IP's firewall rules decide). A machine's own IP takes no
  forwarding (static NAT sends all ports). API: `GET|POST /networks/{id}/public-ips`, `DELETE /public-ips/{id}`,
  `POST /public-ips/{id}/port-forwarding-rules`, `DELETE /port-forwarding-rules/{id}`.
- **Load balancers (N3, 2026-12-04):** on an extra IP: a name, TCP/UDP, a public port → a port on the machines,
  round robin / least connections / same client same machine, machines of the IP's network (at most 10 per IP; a
  public port is used by one balancer or one forwarding). Created by a job, then its machines assigned by another;
  machines join and leave later; destroyed machines drop out. Free (the IP is billed). API:
  `POST /public-ips/{id}/load-balancers`, `DELETE /load-balancers/{id}`, `POST /load-balancers/{id}/machines`,
  `DELETE /load-balancers/{id}/machines/{machine}`. Portal: Network → Public IPs → the IP's card.
- QA CloudStack (2026-12-04): acquire, firewall rules (TCP and ICMP), delete and release verified; static NAT not yet
  (zone CS-SIM1 had no capacity for a machine), its parameters are pinned by a connector test.

## Network kinds

CloudStack's four guest network kinds are network types of a kind (admin → Products → Network types):

| Kind | Who creates it | What customers get | Price |
|---|---|---|---|
| **Isolated** | the customer | own router, range and outbound address | the type's (per network) |
| **L2** | the customer | a plain layer-2 segment: no router, DHCP or range; they address machines; no public IPv4 | the type's (per network) |
| **Shared** | staff, in the cloud (CloudStack Shared) | machines join it and get addresses from its range; no public IPv4 from us; never deleted by customers | free |
| **VPC** | the customer | a VPC with tiers (below) | the type's (per VPC) |

An isolated or L2 type maps per region to a network offering of that guest type; a shared type to the shared network
of the region's zone (Import network types maps each to its own zone's region). The services are Isolated networks, L2
networks, Shared networks and VPCs (Cloud services). A customer's network records its kind: `isolated`, `l2`,
`vpc_tier` or `shared` (the project's record of a shared network, made when its first machine joins).

## VPCs

A **VPC** is a customer's virtual private cloud: one range (/16 to /24, the next free 10.N.0.0/16 by default) in one
region, with **tiers** (networks inside it) for machines.

- **What is sold**: VPC types are network types of kind *VPC* (admin → Products → Network types). Each maps per region
  to a CloudStack VPC offering and carries the VPC's CloudBill price (hourly, or any recurring cycle; paid monthly where
  CloudBill has a commitment). Import network types brings a connection's VPC offerings as hidden VPC types.
- **Tiers** use the region's tier network offering (Region → Services → VPCs, internal: customers don't pick it). They
  are free unless the tenant prices them in Services & pricing → Cloud services → VPC tiers (per tier-hour); a priced
  tier is billed as `network.vpc_tier`, hourly. A tier is billed with its VPC: no own billing changes, never moved.
- **Lifecycle**: create (job; `creating` → `ready`, source NAT address read from the cloud) → billed from ready as
  `network.vpc` → add tiers (inside the VPC's range, no overlaps) → machines join a tier like any network → delete the
  tiers (as networks), then the VPC (refused while it has tiers) → billing ends when the cloud has removed it.
  `platform:networks:sync` settles VPC jobs and open CloudBill calls.
- **Limits**: `network.vpcs` (Starter 1, Standard 3, Business 10); tiers count as networks.
- **API**: `GET/POST /organizations/{org}/vpcs`, `GET/DELETE …/vpcs/{vpc}`, `POST …/vpcs/{vpc}/tiers`.
- **Emails**: VPC ready, VPC tier ready (Settings → Email templates).
- **Network ACLs (2026-12-04):** a tier uses the VPC's default_allow until its first rule; then it gets its own list
  (`createNetworkACLList`), an automatic "allow all outbound" rule (number 1000) and the customer's rules
  (`createNetworkACL`: number, inbound/outbound, allow/deny, TCP/UDP ports, ICMP or all, IPv4 ranges), and the tier
  is switched to it (`replaceNetworkACLList`). From then on what no rule allows is denied; allowing another tier's
  range lets tiers talk. At most 50 rules per tier; free. API: `GET /networks/{tier}/acl`,
  `POST /networks/{tier}/acl/rules`, `DELETE /network-acl-rules/{id}`. Portal: the tier's page → Network ACL.
- Not yet: public IPs and load balancers on a VPC (machines on tiers are ordered without a public IPv4).

## Portal pages (2026-12-04)

The menu follows CloudStack's console: **Compute** (virtual machines, VM snapshots, SSH key pairs), **Storage** (volumes,
volume snapshots), **Network** (guest networks, VPCs, public IP addresses); Images and the other CloudStack kinds join
their group as they ship. **Public IP addresses** (`GET /public-ips`, the member's projects, `project_id` narrows) lists
every IP in use with its network and region; each IP has its own page with tabs Overview, Firewall, and for extra IPs
Port forwarding and Load balancing (a table of load balancers with their machines, a dialog to add one; no charge).
A network's Public IPs tab lists its IPs and links to those pages.

**NAT types (2026-12-04).** Each IP says what it is, as CloudStack does: **Source NAT** (a network's outbound address,
listed read-only, managed with the network), **Static NAT** (every port to one machine: a machine's own IP, or an extra
IP pointed at a machine with `POST|DELETE /public-ips/{id}/static-nat`; firewall rules only), or an **extra IP** without
NAT (firewall, port forwarding, load balancing). Static NAT needs the IP free of forwarding and balancers and a machine
without a public IP; an extra IP outlives a destroyed machine's static NAT. Load balancers can be sticky
(`PUT /load-balancers/{id}/stickiness`: balancer cookie, application cookie or client address).

**ACL lists on the VPC (2026-12-04).** As CloudStack: a VPC has named network ACL lists (`GET|POST /vpcs/{id}/acl-lists`,
`DELETE /acl-lists/{id}`, `POST /acl-lists/{id}/rules`); each tier uses one list or a built-in default_allow /
default_deny (`PUT /networks/{tier}/acl` with `acl_list_id`). A new list starts with rule 1000 allowing all outbound.
A list used by a tier can't be deleted. A tier's first rule from its own page still gives it a list of its own
(`{tier}-acl`). Lists made per tier before became lists of their VPC (migration 2026_12_30_001800).
**VPC public IPs.** Acquired on the VPC for a tier (`POST /networks/{tier}/public-ips`; `GET /vpcs/{id}/public-ips`
lists them with the VPC's source NAT address); rules on them name the tier. No firewall: the tier's ACL decides.

**Site-to-site VPN (2026-12-04).** As CloudStack's VPC → VPN gateway / VPN connections and VPN customer gateways:
`POST /vpcs/{id}/vpn-gateway` (one per VPC, on its public address), `POST|GET|DELETE /vpn-customer-gateways` (per
region: device address, networks behind it, pre-shared key stored encrypted and never returned, IKE/ESP policies),
`POST /vpcs/{id}/vpn-connections` (reset, delete), `GET /vpcs/{id}/vpn`. Needs the Site-to-site VPN cloud service on;
a connection is billed per hour (CloudBill `network.vpn_connection`) when its connection_hour unit is priced. A VPC
with a VPN gateway can't be deleted.

**Private gateways (2026-12-04).** As CloudStack's VPC → Private gateways (with `associatednetworkid`): the VPC gets an
address on one of the organization's L2 or isolated networks in its region (`POST /vpcs/{id}/private-gateways`: address,
gateway, netmask, optional source NAT and ACL list), and static routes send ranges through it
(`POST /private-gateways/{id}/static-routes`, not overlapping the VPC). Free. A VPC with private gateways can't be deleted.

**Tiers CloudStack's way (2026-12-04).** `POST /vpcs/{id}/tiers` takes gateway + netmask (the range is worked out; the
gateway must be a host address) and an ACL list (`acl_list_id`: a VPC list, default_allow when left out, or
default_deny), or the older `cidr` alone. The dialog prefills the next free /24.

**Load balancer billing (2026-12-04).** Load balancers need the Load balancers cloud service on, and are billed per hour
(CloudBill `network.load_balancer`) from active to deleted when Cloud services → Load balancers → lb_hour is priced;
the New load balancer dialog shows the price (`GET /public-ips/{id}` carries `load_balancer_price`).

**Network pages (2026-12-04).** The Network menu also lists Network ACL lists (`GET /acl-lists`, every VPC's), Site-to-site
VPN (`GET /site-to-site-vpn`: each VPC's gateway and connections) and VPN customer gateways (add, edit with
`PUT /vpn-customer-gateways/{id}` keeping the key unless a new one is sent, delete). Customer gateways take CloudStack's
forceencap and IKEv2 splitconnections too.
**VPN users / remote access VPN** (built once accounts were per organization, below): L2TP/IPsec on an isolated
network's or VPC's source NAT address (`GET|POST /networks/{id}/remote-access-vpn`, `/vpcs/{id}/remote-access-vpn`,
`DELETE /remote-access-vpns/{id}`; the pre-shared key encrypted, shown only to members who manage resources), for VPN
users of the organization's account in a region (`GET|POST /vpn-users`, `DELETE /vpn-users/{id}`; passwords go to
CloudStack only). Only networks and VPCs made in the organization's own account can have it (`provider_account`).
Billed per hour (CloudBill `network.remote_access_vpn`) when Cloud services → Remote access VPN → vpn_hour is priced.

## Accounts: one per organization (2026-12-04)

Each organization gets its own account in each cloud connection (CloudStack: a plain user account in the connection's
domain, named `org-<last 12 hex of the org id>`, email `<name>@accounts.invalid`, a random password never kept — no
personal details leave the portal). It is made on first use (`Connections::forOrganization`, table `cloud_accounts`).
The connection's keys must be a domain admin's: create calls (deploy, volumes, networks, VPCs, tiers, public IPs,
customer gateways, VPN users, SSH keys) name the owner (`account` + `domainid`); operations on existing resources by id
keep using the domain-admin keys. Resources made before stay in the connection's account.

**Children follow their parent's account.** Networks, VPCs, machines and volumes record `provider_account` (null: the
connection's own account, made before per-organization accounts). Machines go in their network's account (shared
networks: the organization's), volumes ordered for a machine in the machine's, and IPs, tiers and private gateways in
their network's or VPC's. CloudStack can't cross accounts, so the portal refuses attaching a volume to a machine of
another account, and site-to-site VPN connections on older VPCs.

## Projects

Portal projects are the source of truth: every cloud portal has them, not every provider does. A CloudStack
connection's **Projects** setting (admin → Connections) decides where new resources go:

- **No projects** (default): under the organization's account (CloudStack's "Default view").
- **One CloudStack project per portal project**: the account's project `<portal project name slug>-<12 hex of its id>`, e.g. `my-project-0f3a9c21b7e4` (its
  display text is the portal project's name), created on first use and recorded in `cloud_projects`. Creates send
  `projectid` instead of `account` + `domainid`. Lists by a resource id that find nothing retry with
  `projectid=-1`; addresses filtered by a project's network or VPC are only listed with that very project id, so the
  client then looks up the parent's project and asks again (verified on QA CloudStack 4.21, 2026-12-04: project made in
  ~2 s and owned by the organization's account; network, volume, machine and IP created in it).

Renaming a portal project renames its cloud projects too (after the response; the id part stays). Deleting one (it
must be empty) deletes its cloud projects without cleanup, so one still holding something made outside the portal is
refused by the cloud and kept. Portal projects are soft-deleted: records of what they held keep pointing at them. Providers without
projects never map them. Resources record `provider_project` (null: the account itself); children
follow their parent's project (machines their network's, volumes for a machine the machine's, IPs and tiers their
network's or VPC's). The setting applies to new resources only. **Resources never move to another portal project**
(the portal has no move: it would cross cloud accounts and projects), a volume and a machine in different cloud projects can't be attached, and remote access VPN and
site-to-site connections stay off them (VPN users and customer gateways belong to the account).

## When the cloud loses resources

`platform:cloud:reconcile` (every 15 minutes) asks the cloud about live machines, data volumes, networks and VPCs.
One the cloud no longer has (a test cloud's nightly reset, staff deleting it there; a machine in state Destroyed
counts) gets `missing_since`; still missing an hour later, it is marked gone ("It no longer exists in the cloud.")
through the same path as a delete, so its billing ends, and staff get one alert listing them. Seen again, the mark
clears. Only connections that pass their health check (reachable, parent domain there) are judged, and an error asking
about one resource leaves it alone, so wrong keys or an outage never make everything look gone.

An organization's cloud account or project that vanished is noticed on its next create (checked at most every 10
minutes while it exists): the portal forgets it and makes it again.

## Editing and restarting

`PATCH /networks/{id}` and `PATCH /vpcs/{id}` `{name, description}` rename them here and in the cloud (updateNetwork,
updateVPC); a range can't change once made. `POST …/restart` `{cleanup}` restarts the router (restartNetwork,
restartVPC); with cleanup it is made again, a longer outage. Isolated networks and VPCs restart; L2 networks have no
router; shared networks are the provider's (staff change them), so customers neither edit nor restart them, and they
have no public IPs to acquire: a shared network gives its machines their addresses itself. Jobs and tasks.

## Egress rules

An isolated network's Egress rules tab (`GET|POST /networks/{id}/egress-rules`, `DELETE /egress-rules/{id}`;
createEgressFirewallRule): protocol tcp, udp, icmp or all, ports for tcp/udp, from the network's addresses (the whole
network when none given) to destinations (anywhere when none). The network type's default decides what a rule means:
with "allow all" a rule blocks that traffic, with "deny all" it allows it (`meta.default_allow`). VPC tiers use their
network ACL. Jobs, settled when read and by platform:networks:sync. Verified on QA.

## Source NAT address as a public IP

An isolated network's source NAT (outbound) address is a public IP of its own (`public_ips.source_nat`, made on first
listing from CloudStack's address id; free, `price_reference` null): its page has Firewall, Port forwarding, Load
balancing (CloudStack allows all three on it) and VPN (the network's remote access VPN). It is never released (it goes,
with its rules, when the network is deleted) nor pointed at one machine (static NAT). A VPC's source NAT address stays
shown with its VPC.

## Security groups

In zones with security groups (a network type whose services include `SecurityGroup`, such as a shared security-group
network), a machine's firewall is its security groups, not a router's. A project makes groups per region (Network →
Security groups; free; at most 50), in its CloudStack account or project, each with ingress rules (traffic that may reach
its machines, from a CIDR) and egress rules (traffic they may send, to a CIDR; none means anything): protocol TCP, UDP,
ICMP or all, a start–end port range for TCP/UDP. Rules are cloud jobs (CloudStack's job doesn't name the rule, so its id
is found by matching it afterwards), settled when read and by `platform:networks:sync`.

A machine on such a network picks groups when ordered, or changes them while stopped (all at once); in none, it is in the
cloud's own `default` group (a name customers can't use). A group with machines in it can't be deleted. On other
networks the choice isn't shown: their firewall, port forwarding or network ACL does this job.

Groups can't be renamed: CloudStack's `updateSecurityGroup` is for root administrators only, and the portal offers only
what the connection's Domain Admin account can do. On a network without
security groups, CloudStack accepts a machine's security groups but ignores them; the portal shows the option disabled
there, with the reason.

## Editing

Everything CloudStack lets a customer change can be edited (see each `update*` command's parameters in `listApis`):
networks and VPCs (name, description), ACL lists (name, description), ACL rules (all their fields), load balancers (name,
algorithm; ports stay), port forwarding rules (machine, private ports; public ports stay). Only what a Domain Admin
account may call is offered (security group rename, `updateSecurityGroup`, is root-only). CloudStack has no update for firewall, egress or security group rules, affinity groups, key pairs or VPN
connections: they are deleted and made again. Short update jobs are waited for by the connector, so an error shows at once.
