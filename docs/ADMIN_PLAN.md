# Admin plan: setting up the cloud, mapping it to billing, and an admin that is easy to use

Status: **built** (2026-12-06).

**Same layouts as CloudBill's admin** (only colours differ): list pages with a one-line description and the "New …"
button in the header, rows that open the record; forms in a side panel (`slideOver`, 2xl); people and accounts as a
**profile page** (card on the left, related tables in tabs; `ProfileRecordPage`, `record-card` view, `RelatedTables`);
configuration records as a **detail page** (summary card, then section cards; `detail-summary` view); the dashboard as
CloudBill's (greeting, quick actions, key figures, *Needs attention*, small glance cards). The shared stylesheet is
copied from CloudBill (`resources/views/filament/admin-styles.blade.php`, first part). Billing in this admin stays to
the essentials (balance, status, CloudBill totals); the rest opens in CloudBill. Design: canvas option B with option A's sidebar, built with Filament's own layouts
and components (stat widgets, sections, tabs, tables), restyled only where the canvas needs it. Each piece is designed on a canvas first, then built, tested and pushed one by one.

## 1. Where we are today

| Area | Today | Problem |
|---|---|---|
| Regions, images, sizes, network offerings | Copied **from the provider** (`platform:catalog:sync`) into `catalog_*`, arriving hidden; staff enable them and rename | The provider decides what exists; there is no place to *design* what we sell (categories, tiers, storage classes) |
| Billing | Staff pick an **existing CloudBill price** for each size, network offering and extra; the CloudBill service/offering must first be made in CloudBill by hand | Two admin panels for one product; nothing shows what is not mapped yet |
| Providers | One provider for the whole platform (`config('infrastructure.provider')`), CloudStack-shaped contract | No OpenStack or Proxmox, no region on a different cloud, no way to know what each cloud supports |
| Images | One flat row per template per region (`name`, `os_family`, `os_version`, `icon_path`) | No OS family → OS → version structure, icons per image, no lifecycle (deprecated, retired) |
| Volumes | One storage kind | No SSD / HDD / NVMe classes |
| Prices per region | Not possible (no region sent to CloudBill) | Some regions cost more to run |
| CloudBill from the portal admin | No link at all | Staff jump between two apps and sign in twice |
| Admin itself | Filament lists with few filters; Organization page is the only real detail page; no dashboard; no staff roles; emails are fixed in code | Hard to learn, hard to see what needs attention |

## 2. The principle: provider → portal → CloudBill

```
Cloud provider (CloudStack / OpenStack / Proxmox)     what physically exists in each region
        │  discovered (import) or created by the portal
        ▼
Cloud Platform admin                                   what we sell: categories, plans, storage classes,
        │  one "Map to billing" per sellable item        images, networks, regions, availability
        ▼
CloudBill                                              how it is charged: service, offering, meter, prices
```

- **Everything about the cloud is set up in the portal.** The portal holds the product design (categories, plans,
  storage classes, OS catalogue) and, per region, which provider object delivers it.
- **The portal creates the billing side, CloudBill keeps the money.** "Map to billing" creates (or links) the
  CloudBill service and offering with the right code, name and meter through CloudBill's catalog API. **Prices stay in
  CloudBill** (rule: all billing configuration lives in CloudBill; finance activates prices there). The portal shows
  each item's prices read-only and opens the exact price page in CloudBill.
- **Nothing is sold until it is complete.** An item is offered only when it is enabled, available in at least one
  region with a provider object, mapped to a CloudBill offering, and has an active price. The admin shows a
  **status** for every item: *Draft → Needs provider → Needs billing → Needs price → Live*.

CloudBill stays independent: it learns about generic services and offerings, never about CloudStack.

## 3. Providers, connections and regions (agreed 2026-12-03)

```
Cloud Provider   CloudStack · Proxmox · OpenStack · Ceph    the kind of cloud; one per connector we ship (code: cloudstack, …)
   └ Connection  "Mumbai CloudStack" (cs-mum)               one installation: endpoint, keys, parent domain, services,
                                                            active/inactive, typed settings, free settings, live inventory
        └ Region → service → connection + place             "Mumbai 1": compute, block storage, networks on cs-mum zone A;
                                                            object storage on the Ceph cluster. Flag from the country, or an icon.
```

- **Providers** are seeded, not created: a provider works only with a connector in code. Staff enable them, rename
  them and set a logo. Each provider declares (in code) the services it can offer, its credential fields, and its
  typed settings (text, number, yes/no, choice, or a list read from the cloud).
- **Connections**: provider, name, code, API endpoint, API key and secret (encrypted, never shown again), **parent
  domain ID (required for CloudStack)**: a key may be root or a domain's; everything the portal lists or creates is
  scoped to that domain and below. Services offered (ticked from the provider's), **Active/Inactive** (staff; inactive =
  nothing new is created through it), health (Check now), typed settings, and free key → value settings.
- **Inventory, never hard-coded**: everything else comes from the cloud, listed live on the connection (cached a few
  minutes): regions, zones, primary storage, object storage, domains, compute offerings, disk offerings, network
  offerings, VPC offerings, templates, ISOs, backup offerings. Every later picker chooses from it (plans → compute
  offerings, storage classes → disk offerings/storage tags, networks → network/VPC offerings, images → templates,
  backups → backup offerings, regions → zones).
- **CloudStack settings** (typed): default network offering (from the cloud), expunge machines on delete, hypervisor,
  template filter, POST for user data, public IP handling (static NAT / port forwarding), API timeout, job poll interval.
- **Regions**: flag from the country, or an uploaded icon; a table *region → service → connection + place*; every
  action asks for the connection that serves that service in that region.
- The simulator is a CloudStack connection in **simulator mode** (development and tests only).
- **Real CloudStack connector** (`modules/Infrastructure/CloudStack`): signed requests (HMAC-SHA1), all pages of list
  commands, CloudStack's own error messages; lists that need a root administrator (primary storage, image stores) say
  so for domain keys. Settings used: template filter, hypervisor (default: from the template), expunge on delete,
  disk offering for volumes (custom size, required for volumes), POST for user data, API timeout. A machine's own
  public IPv4 (associateIpAddress + static NAT) comes with networking N2. For development, a real simulator's keys
  live only in `.env` (`CLOUDSTACK_QA_*`) and in the encrypted connection.

Steps: (1) ✓ providers and connections with parent domain, services, status, settings and inventory; (2) region icon and
region → service → connection mapping, routing by service; (3) ✓ the real CloudStack connector (signed API, all of the
above lists, jobs; checked live against a CloudStack 4.21 simulator); then A5.

## 3a. Cloud services: switch on, price, place (agreed 2026-12-03)

The platform implements each cloud feature once; the tenant then decides, without development, which are **offered**,
whether each billable unit is **free or billed** (and at which CloudBill price), and **where** (regions → connection).

- **Service catalogue in code** (`Infrastructure\Services\Definitions`): every CloudStack feature with its category,
  how it can be billed, its units, what it depends on, and which providers support it.
  - *Through plans*: virtual machines (compute plans), volumes (storage classes).
  - *Per unit* (free or billed): VM snapshots, volume snapshots, custom templates and ISO uploads (GB-month),
    backups (GB-month), object storage (GB-month), isolated networks, VPCs, public IPs, load balancers, VPNs (per hour),
    outbound traffic (per GB), Kubernetes clusters (per hour).
  - *Always free* (configuration only): firewall and egress rules, port forwarding, static NAT, network ACLs, VPC
    tiers, security groups, IPv6, SSH keys, user data, console, password reset, affinity groups, snapshot schedules.
- **Tenant's choices** (`cloud_services`, `cloud_service_charges`): offered or not, name and description shown to
  customers, and per unit Free / Billed with a CloudBill price (a billed unit needs a price; database check).
- **Connections** tick the services they provide (from the catalogue, for their provider).
- **Regions = CloudStack zones** (one to one; CloudStack's "Region" object is informational). A region maps each
  service to the connection that serves it in that zone, with the service's choices there (S2).
- **Connection settings** keep only what concerns the connection: expunge on delete, template filter, API timeout,
  job interval, free key/values. Service choices move to the services (default network offering → Networks in the
  region; disk offering for volumes → storage classes in A6; public IP handling → Public IPs). Hypervisor (the
  template decides) and POST for user data (always) are dropped.

Order: **S1** ✓ catalogue + tenant choices + connections' services (admin → Catalog → Cloud services; a billed unit
points to a priced item in Options and licences, new kind "Cloud service price"; today's public IPv4 and snapshot prices
carried over); **S2** ✓ regions = zones with flag/icon and the
region → service → connection mapping (region page: Services in this region, with each service's choices from that
zone's inventory; only standalone services such as object storage can use another connection; a connection's page
shows its zones with the region using each and "Use as region"); **S3** what customers choose, mapped per region to
cloud offerings (below); **S4** the VM lifecycle end to end on CloudStack, then each smaller feature; then bandwidth
metering (machines' network counters → GB in and out → CloudBill usage, each direction free or billed under Cloud
services → Bandwidth, minus a plan's included traffic).

**S4 on the QA CloudStack (2026-12-04).** S4.1 ✓ a machine's whole life through the portal API against the real
cloud and CloudBill: order (diskless custom plan + 20 GB boot disk), stop, resize to a bigger plan, start, reboot,
metrics, billing changes, destroy; CloudBill registered the machine and its boot disk and ended both at the destroy.
Found and fixed: CloudStack custom offerings without a fixed speed need `cpuSpeed` (connection setting "CPU speed for
custom offerings", default 2000 MHz). QA notes: zone CS-SIM1 had no capacity left (even CloudStack's own offerings fail
with "Unable to create a deployment"), so the run used region **QA GGN 1** (zone IN-GGN1, security groups), whose
machines join the zone's shared network (network type kind Shared).
S4.2 ✓ volumes (create attached, resize, detach, delete) and snapshots (volume and machine, revert) on QA; CloudBill
saw every size change and end. S4.3 ✓ public IPs by static NAT + firewall (docs/NETWORKING.md, N2). S4.4 ✓ extra IPs
with port forwarding and load balancers, network ACLs for VPC tiers, and the **ISO library** (Cloud services → ISO
library: staff choose the region's ISOs in the region's service settings; customers attach one to a machine from its
Disks tab, free).
S4.5a ✓ **backups**: Machine → Backups: turn on a backup plan offered in the region (its backup offering there, then a
schedule from the plan's name: hourly/weekly/monthly, else daily, 02:00 UTC), back up now, restore (machine stopped),
delete; turning off deletes the backups. Backups taken on schedule are found by `platform:machines:sync` (each machine
every 10 minutes) and each is billed per GB at the plan's price (CloudBill `storage.backup`) until deleted. A machine
with backups on can't be destroyed until they're off.
S4.5b ✓ **bandwidth**: `platform:machines:bandwidth` (hourly at :07, the last full hour, UTC) sums each machine's
network counter increases (a counter that went down was reset) into `machine_traffic`. Outbound beyond the plan's
included GB for the month and inbound are billed when Cloud services → Bandwidth prices them (units gb_out / gb_in,
the price's CloudBill meter): each machine gets a `network.bandwidth` resource per billed direction
(`{machine}:out|in`) and an hourly usage event (`bandwidth:{machine}:{direction}:{YYYYMMDDHH}`, GB as a decimal string).
The resources end once a destroyed machine's last hour is reported. The machine page shows this month's traffic.
CloudBill side: staff create the offering with a usage price on that meter (sum). An hour that hasn't ended is refused
(a measured hour is never measured again).
S4 QA run (2026-12-04, real CloudStack CS-SIM1): machine public IPv4 with static NAT and firewall, extra IP with port
forwarding and a load balancer on two machines, ISO attach, backup plan on + backup taken, VPC with a tier and ACL
rules, all billed in CloudBill as expected. Fixes from it: VPCs are created without starting their router (it starts
with the first tier in use; QA had no room for one); the ISO library lists only ready ISOs, once each (CloudStack lists
an ISO per zone).

### 3b. Cloud offerings: what the customer chooses vs. internal defaults (S3)

- **The customer chooses it → a product with a price, mapped per region.** One table, `product_offerings`
  (product type, product, region, the offering's ID in that zone's cloud, details such as `custom`). Every product page
  has the same **Availability by region** block: per region, its offering and a status (Ready, Ready (custom), Specs
  differ, Offering missing in the cloud, Not available here), with Make available / Change / Remove and **Suggest
  matches**. A product is offered in a region only where it is mapped; deploy and resize use that region's offering
  (a custom compute offering gets the plan's vCPU and memory).
  - **S3a** ✓ compute plans: Plan categories (category › tiers), Compute plans grouped by them, plan page with
    availability; **Import as plans** starts hidden plans from a connection's compute offerings; the sync no longer
    touches plans; plans carry an optional included outbound traffic. Today's sizes went to General purpose › Regular.
  - **S3b** ✓ storage classes (Catalog → Storage classes; the block storage items, priced per GB) → custom-size disk
    offerings; the customer picks one on Create volume (only classes with an offering in the region); volumes
    remember their class and are priced and grown by it. Boot disks and volumes ordered with a machine use the
    region's first class (shortcut until customers choose there; CloudStack's overridediskofferingid for boot disks).
    The region's "Disk offering for volumes" setting became today's class's mapping.
  - **S3c** ✓ images: one per OS version (OS family › OS › version, e.g. Linux › Ubuntu › 24.04 LTS) with sign-in
    details and licence, mapped per region to that zone's template (Suggest: the template of the same name). **Import
    images** starts them from a connection; the sync no longer copies templates. Customers pick an OS card, then its
    version. Existing per-region copies merged by name (machines keep their image). ISOs customers attach come with
    the machine features (S4), as they need attach/detach on machines.
    **Operating systems** (Catalog → Operating systems) own the icon: built-in logos (public/images/os, from Simple
    Icons, CC0; Windows a neutral glyph) or an uploaded PNG/WebP. Seeded with popular systems and versions (Ubuntu,
    Debian, Rocky, Alma, CentOS Stream, RHEL, Fedora, openSUSE Leap, FreeBSD, Windows Server), all hidden and
    unmapped; staff map each version to a template per region and offer it. Templates imported by name join the
    seeded version of that name, or a new version under its OS.
  - **S3d** ✓ backup plans (Catalog → Backup plans: Daily, Weekly…, priced per GB) → backup offerings per region
    (Suggest: the offering mentioning the plan, e.g. "daily"). They replace the Backups service's offering list and
    its per-GB charge. Customers choose a plan with the backups feature (S4).
  - ✓ **Billing cycles of any length**: hourly (the portal's usage price) plus every active recurring cycle CloudBill
    has (monthly, annual, and any staff add there: every 6 months, every 3 years…; read from `pricing/billing-cycles`,
    cached ten minutes, monthly and annual when CloudBill can't be reached). A plan's fixed-term offering carries one
    price per cycle; customers see the cycles it is priced for. Any term longer than a month can be paid monthly where
    CloudBill has a commitment on that offering and cycle whose term equals the cycle (3 years → 36 instalments).
    Options (IPv4, licence) and a new default network without a price for that term are billed monthly.
  - **S3e** ✓ network types (Products → Network types: Standard, Locked-down outbound…, priced per network) → isolated
    network offerings per region; **Import network types** from a connection; the sync no longer copies network
    offerings from a global cloud. Private networks are priced by type (its own per-network charge went). VPC stays
    internal: a default VPC offering and tier network offering per region (the region's VPCs service settings).

**Admin menu** (after S3): Customers · Orders · Support · Products (Compute plans › Plan categories, Storage classes,
Backup plans, Network types, Operating systems › OS versions, Marketplace apps) · Services & pricing (Cloud services,
Options and licences) · Infrastructure (Providers, Connections, Regions) · Billing (Open CloudBill, CloudBill
webhooks) · Settings. Every table uses one row height (10px cell padding).
- **Internal to CloudStack → a default per region** (the service's Configure on the region page): default network
  offering, VPC offering and VPC tier offering, LB-capable network offering, root disk offering when a plan has no disk.
  They are billed per unit or free under Cloud services.

## 4. What we sell: categories, plans and classes

**Compute (virtual machines)**

```
Category            Basic · General purpose · CPU-optimised · Memory-optimised        (staff-defined, ordered)
  └ Tier            Regular · Premium AMD · Premium Intel                              (per category)
      └ Plan        2 vCPU · 4 GB · 80 GB  …                                           (CPU, RAM, boot disk, bandwidth)
          └ Availability per region → provider object (offering/flavor) or Proxmox parameters
```

The customer's Create machine shows **category tabs → tier → plans**, with only plans live in the chosen region.

**Storage**: **storage classes** (SSD, HDD, NVMe; staff-defined) with min/max size and step; per region → provider
object (disk offering, volume type or storage). Boot disks use the plan's class. Volumes and snapshots priced per
class.

**Networks**: network offerings keep their own list, grouped by kind (isolated, VPC later), mapped per region.

**Add-ons, services, apps**: unchanged (already portal-defined); they get the same status and billing mapping.

**Prices per region: yes, as an option.** One price for all regions by default; a region that costs more gets its
own rate in CloudBill using the **`region` price dimension** (CloudBill already supports dimensions; a rate without a
dimension is the default). The portal then sends the region code with every usage event and subscription. Staff see
"Same in every region" or "Different in Mumbai 2" on each plan.

## 5. Images: OS family → OS → version

```
OS family    Linux · Windows · BSD
  └ OS       Ubuntu · Debian · Rocky Linux · AlmaLinux · Windows Server       (each with its own icon, upload or built-in)
      └ Version   24.04 LTS · 22.04 LTS                                        (login user, SSH/RDP, password reset,
          │                                                                    cloud-init, minimum disk, licence add-on)
          └ Per region → provider template/image (import from the cloud, or register by URL where the cloud allows it)
```

- Lifecycle per version: **Active** (offered), **Deprecated** (hidden for new machines, existing keep working,
  customers warned), **Retired**.
- Login details live on the version, not on each per-region copy.
- Marketplace apps keep building on a version.
- The customer's Create machine shows OS icons → version dropdown.

## 6. CloudBill from the portal admin

Recommended: three layers, from most used to least.

1. **Billing inside the portal** (read-only, through CloudBill's API): the Organization page gets a **Billing** tab
   (balance and trial credit, credit limit, readiness and enforcement, latest invoices and payments, subscriptions)
   and the dashboard gets billing figures (revenue this month, overdue, low-balance accounts). Most questions are
   answered without leaving the portal.
2. **Deep links**: every invoice, payment, customer and price opens the exact page in CloudBill.
3. **Single sign-on hand-off**: "Open in CloudBill" signs the staff member in without a second password.
   The portal asks CloudBill (new integration scope `staff:sso`) for a **one-time, 60-second sign-in link** for the
   staff member's email. CloudBill checks that the email has a CloudBill staff membership in that tenant, applies its
   own role and MFA policy, and audits the sign-in. Generic (any integration can use it), needs a CloudBill ADR.

Not recommended: embedding CloudBill in an iframe (clickjacking protection, two sessions, cramped screens).

## 7. Admin redesign (as for CloudBill)

**Navigation**

| Group | Screens |
|---|---|
| Overview | Dashboard |
| Customers | Organizations, People (users), Identity checks, Quota requests, Quota tiers |
| Infrastructure | Clouds, Regions, Health (provider jobs, failures) |
| Catalog | Compute (categories, tiers, plans), Storage classes, Images (OS catalogue), Networks, Add-ons & services, Apps, **Billing mapping** (status of everything) |
| Orders | Add-on, service and one-time orders |
| Support | Tickets, Saved replies, Help topics & guides, Response targets |
| Communication | **Email templates**, Announcements (later) |
| Billing | CloudBill overview (read-only), Open CloudBill |
| Settings | Branding, Legal documents, **Staff & roles**, CloudBill events |

**Dashboard**: what needs attention (identity checks waiting, quota requests, tickets past target, failed provider
jobs, orders waiting, items not live), today (sign-ups, machines created, running machines, usage by region),
billing snapshot from CloudBill.

**Tables**: the same conventions everywhere: a short description at the top, search, filters in one row, status
badges, times with dates, an empty state that says what to do, row click opens the detail page.

**Detail pages**: header with status and main actions, tabs. Organization: Overview · Members · Resources · Billing ·
Tickets · Orders · Activity. Plan / image / region: Overview · Availability · Billing · Machines using it.

**Staff & roles**: today every staff member can do everything. Roles (Owner, Admin, Support, Catalog, Read-only)
with permissions per area, as in CloudBill.

**Add organization and customer account**: Customers → Organizations → *New*: organization name, owner (existing
user or new: name and email, invited to set a password), optional billing details entered on their behalf (creates
the CloudBill customer and account) and identity check marked by staff. Audited.

**Email templates (non-billing)**: welcome and email verification, password reset, invitations, identity check
result, machine ready / failed, quota decisions, ticket replies, security notices, organization closing.
Subject and body (Markdown) with variables, preview with sample data, send a test, reset to default; branding applied.
Billing emails stay in CloudBill.

## 8. Order of work

| # | Piece | Includes |
|---|---|---|
| A0 ✓ | **Design canvas** | dashboard, navigation, a table, Organization detail, catalog plan editor, image catalogue: variants to choose |
| A1 ✓ | Admin foundation | ✓ navigation groups, dark sidebar, dashboard (option B); ✓ staff roles (Admin, Operations, Support, Finance; pages gated by role) |
| A2 ✓ | Organizations | ✓ list with quick views, owner and status; detail page with tabs and a Billing tab read from CloudBill; ✓ *New organization* for a customer (owner by email; someone new chooses a password from an email, which confirms it; Admin and Operations staff) |
| A3 ✓ | CloudBill access | ✓ one-time sign-in hand-off (CloudBill ADR-0063), links to customers and invoices, dashboard totals from CloudBill's billing summary |
| A4 ✓ | Clouds and regions | ✓ cloud connections (encrypted keys, check, capabilities), regions created on a cloud's place (or imported hidden), every action sent to its region's cloud; CloudStack/OpenStack/Proxmox connectors still to come |
| A5 ✓ | Compute catalog | categories, tiers, plans, availability per region; migrate today's sizes; customer Create machine |
| A6 ✓ | Storage classes | SSD/HDD/NVMe, per region; volumes and boot disks; customer screens |
| A7 ✓ | Images | OS family → OS → version with icons, lifecycle, per-region templates; migrate today's images |
| A8 ✓ | Billing mapping | portal creates CloudBill services/offerings (`catalog:write`), status page, regional prices (`region` dimension) |
| A9 ✓ | Email templates | non-billing templates, preview, test send |
| A10 ✓ | Remaining polish | orders, quotas, support, Marketplace screens to the same conventions |

Real CloudStack, OpenStack and Proxmox adapters follow A4 as their own slices (they need test clouds).

## 8a. Setting up CloudBill access (A3)

- `CLOUDBILL_TENANT_SLUG`: the CloudBill tenant's slug, so links open its pages (`CLOUDBILL_ADMIN_URL` when the panel is
  not at `CLOUDBILL_URL/admin`).
- The portal's CloudBill key **and** its integration need the `staff:sign_in` scope (and `invoices:read` for the
  dashboard totals). Without it, CloudBill links open the plain page and CloudBill asks for a password.
- A staff member is signed in only when CloudBill has an active staff member with the **same email** in the tenant;
  CloudBill still asks for their authenticator code.

## 9. Decisions (recommended defaults; change any)

1. Product design lives in the portal; the provider is the place it runs, not the source of the catalogue.
2. The portal creates CloudBill services and offerings; **prices are set and activated in CloudBill**.
3. One price for every region by default; a regional price is an override in CloudBill's `region` dimension.
4. Categories, tiers and storage classes are staff-defined lists, not fixed enums.
5. Existing sizes, images and network offerings are migrated, not recreated: today's sizes become plans in a
   "General purpose / Regular" category, today's images become versions under their OS.
6. CloudBill access: native read-only billing in the portal + deep links + one-time SSO hand-off; no iframe.
7. Staff roles come with A1, before more admin screens are added.

## 7. Admin follow-ups after the S3 review (2026-12-03)

1. ✓ **Ready to sell** (dashboard): products offered in no region, without a CloudBill price, mapped to an offering
   gone from the cloud, or ready but hidden; offered regions with no offered plan or OS version; connections not
   connected. Each with a count and a link (Modules\Catalog\Application\SalesReadiness).
2. ✓ **Region page: Sold in this region**: every product with a cloud offering in the zone, by kind, with its offering
   and whether customers see it (Sold, Hidden, No price), linking to the product; the summary flags kinds the region
   sells nothing of ("No compute plans sold").
3. ✓ **Staff roles and the audit log**: each staff member has a role (Admin: everything; Operations: customers, orders,
   support, products, pricing, infrastructure; Support: customers, support, orders; Finance: customers, billing,
   pricing). Pages are hidden from the menu and refused by URL outside the role (GatedByRole); dashboard cards
   follow. Existing staff are admins. Settings → Team (admins): add staff with a one-time password, change roles,
   block sign-in, reset two-factor. Settings → Audit log (admins): every change staff make to products, prices,
   regions, connections, organizations, quota tiers and staff, with old → new values; secrets never written.
4. ✓ **Customer 360**: the organization page (profile, wallet/credit, identity, quota use, enforcement, machines,
   volumes, networks, members, orders, tickets, activity, Sign in as customer) gains **This month** (spend so far by
   resource) and **Invoices** (latest 25, opening in CloudBill), read from CloudBill when the tab opens; tabs load
   lazily.
5. ✓ **Bulk actions** on Compute plans, Storage classes, Backup plans, Network types and OS versions: select rows →
   Offer to customers (only those available in a region and priced; the rest are listed), Hide from customers, Make
   available in a region (each matched to that zone's offering as Suggest matches; those without a single match are
   listed to map by hand). Prices stay per product (each plan has its own CloudBill offering), so there is no bulk
   price.
6. ✓ **Email templates** (Settings → Email templates, admins): every customer email by key (machine, volume, network,
   support, quota, orders, team, closure, security, account, and one per CloudBill billing event). Staff write their own
   subject and text with {{variables}} (subject, body = the built-in text, name, organization, link, plus the email's
   own) and turn it on; the built-in text is sent otherwise; Preview shows the real email. Templates change the email,
   not the in-app notification. Fixed on the way: Livewire's morph markers compiled into Blade broke email markdown
   ("# Hello!" shown raw) for emails rendered after a web request; the mail layout now strips them
   (resources/views/vendor/mail/html/layout.blade.php).
7. ✓ **Cloud health**: `platform:cloud:health` every 5 minutes checks each active connection (fresh inventory) and the
   offerings offered products use. Admins and operations get an alert (admin bell + email) when a connection goes
   down or comes back, and once when an offering in use leaves the cloud. Dashboard → Cloud health lists each
   connection's state. The admin has a notification bell now (database notifications, polled every minute).
8. ✓ **Global search** (a top-bar button or ⌘K / Ctrl+K opens a search window that suggests everyday pages): organizations (name, account number, owner email), machines (name,
   public or private IP; opens the organization), tickets (T-number or subject) and invoices (number, looked up in
   CloudBill only for an invoice-like query; opens in CloudBill). Each kind only for roles that see it.
   **Update:** every customer email now has ready-to-use default text (Modules\Notifications\Application\EmailCatalog,
   synced into `email_templates` by migration and when the page opens) and is always sent from its template; the
   Settings → Email templates table has search (name, subject, key, text), filters (category, customised/default,
   sent/coming), grouping by category, edit, preview and Reset to default. Emails for coming features (backups,
   public IPs, load balancers, Kubernetes) are ready and marked Coming.

## Products from a cloud offering

Every product's create form (compute plans, storage plans, volume sizes, backup plans, network and VPC types) starts
with **From the cloud**: a connection, then one of its offerings (compute offerings; custom-size disk offerings for a
storage plan, fixed-size ones for a volume size; backup offerings; network, VPC offerings or shared networks by the
type's kind). Its specs fill the form and are locked (vCPU, memory and disk of a fixed compute offering; a volume size's
GB); saving makes the product available with that offering in every region of the connection that lists it
(`ProductAvailability::mapEverywhere`). Left empty, the product is made by hand and mapped per region on its page, as
before. The connection page no longer lists the cloud's inventory: regions come from Regions (Import zones / New
region), offerings from each product's form.
