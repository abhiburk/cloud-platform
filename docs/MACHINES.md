# Machines (slice 3b)

Customers create, start, stop, reboot and destroy virtual machines; CloudBill bills them.

## Flow

```
order ─► checks ─► provider deploy (async job) ─► running ─► registered in CloudBill
                                         └─► failed (nothing billed, provider machine cleaned up)
running ⇄ stopped (stop / start), running → running (reboot)
running | stopped ─► destroying ─► destroyed ─► terminated in CloudBill
```

- **Checks when ordering:** the region, image (in that region) and size are offered; the image fits the size's disk; a
  Linux machine has an SSH key; the name is a hostname and unique among the organization's live machines; the
  organization stays within its **limits** (machines and vCPUs; defaults `PLATFORM_MAX_MACHINES` = 10 and
  `PLATFORM_MAX_VCPUS` = 20, raised per organization by staff: admin → Organization → Change limits). Orders are
  serialised per organization (row lock), so two at once cannot pass a limit together.
- **Readiness:** creating and starting need `billing.ready` (CloudBill says the account is ready); stop, reboot and
  destroy never do, so a customer can always stop spending.
- **Jobs:** provider operations are asynchronous. `Machines::refresh()` settles a finished job whenever a machine is
  read, and `platform:machines:sync` runs every minute (`schedule:work` locally, cron in production) for machines
  nobody is looking at.

## Billing (decisions 2026-11-30)

| Moment | CloudBill call | event_id |
|---|---|---|
| First running | `POST /resources` `compute.instance` (offering = the size's price at order time) | `registered:compute.instance:{machine}` |
| …with a public IPv4 | `POST /resources` `network.ip_address` (offering = the IPv4 option's price) | `registered:network.ip_address:{machine}` |
| Destroyed | `POST /resource-events` `terminated` for both | `terminated:{type}:{machine}` |

- Resources attach to the organization's **auto-attach subscription**, created once (`subscription-{profile}` key)
  and stored as `billing_profiles.cloudbill_subscription_id`. Resource types and their catalog mappings
  (`compute.instance` → compute, `network.ip_address` → networking) are declared on first use.
- **Stopped machines stay billed** (disk and address stay reserved), so stop and start send nothing to CloudBill;
  the portal says so wherever a machine can be stopped. Destroy ends the charges.
- A failed deploy is never registered: nothing is charged.
- Times are when the portal settles the provider's job (up to a minute after the provider finished, when nobody is
  watching). CloudBill rounds compute time per its meter (`compute.instance.hours`: up to the hour).
- A CloudBill call that fails leaves `billed_at` / `billing_ended_at` empty and the sync retries it; deterministic
  event ids make every retry safe (an "already registered / already terminated" answer counts as done).

## Billing cycles (3b.1, decisions 2026-12-01)

The customer chooses how a machine is billed in the create page's summary (Hourly · Monthly · Yearly: a payment
choice, not a service, so it sits with the price, not among the service sections), and can change it later
(Machine → Change billing):

| Cycle | CloudBill price | Charged |
|---|---|---|
| Hourly | the size's usage price on `compute.instance.hours` (e.g. `compute.vm.starter`) | per hour of existence |
| Monthly / Yearly / any other cycle | the size's **fixed-term offering** (`compute.vm.starter.term`), a recurring price with a rate per cycle (monthly, annual, every 6 months… as CloudBill's billing cycles) | in advance per period; prepaid: from the wallet |

- Hourly and fixed-term prices live on **separate offerings**: CloudBill bills a resource for every price its offering
  has, so one offering with both would charge twice. Staff set a size's fixed-term offering in admin → Catalog → Sizes.
- **Options follow the machine's billing**: the public IPv4 and an image's licence are priced like sizes, with an
  hourly usage price (on their own hours meter: `network.ip_address.hours`, `license.os.hours`) and a fixed-term
  offering (monthly / annual), each on separate offerings (`network.ipv4.hourly` / `network.public_ip.v4`,
  `license.windows-server.hourly` / `license.windows-server.term`). Hourly machine → hourly options; monthly / yearly
  → the option's term at that cycle. When CloudBill has no price for that (the local IPv4 has no annual rate), the
  option falls back to its monthly term (`Extra::candidates`), and the summary says so.
- **Custom plans**: customers choose vCPU and memory within the plan's limits, billed per vCPU and per GB of memory
  (two CloudBill offerings); a machine stores its own vCPU and memory. See docs/CUSTOM_COMPUTE.md.
- **Per-vCPU licences**: an option can be priced per vCPU (admin → Options and licences → "Priced per"). It is then
  quoted and registered with quantity = the machine's vCPUs (CloudBill multiplies; a minimum, if wanted, is set on the
  price in CloudBill). Duration meters multiply time by quantity, so vCPU-hours bill correctly.
- **Licences**: an image can carry a licence (admin → Catalog → Images), e.g. Windows Server, registered as its own
  resource (`license.os` → CloudBill service `software`). Windows machines get a generated Administrator password,
  passed to the provider and shown to the customer once (in the create answer only; never stored or logged).
- **Ordering** first asks CloudBill for the total of everything at the chosen cycle (which also proves CloudBill can
  bill it). A prepaid fixed term needs the wallet to cover that total, since it is charged upfront.
  *Shortcut:* the total is before tax, so a wallet covering only that may end slightly short once tax is charged;
  CloudBill retries what it couldn't charge and collections follow.
- **Destroying early credits the unused time** (CloudBill, ADR-0049): policy (a), chosen 2026-12-01. Commitments
  without refunds (deeper discounts) are a later decision.
- **Switching** sends `updated` events: hourly ↔ fixed term is an offering change (naming the cycle when moving into a
  term), monthly ↔ yearly a `billing_cycle` change (CloudBill ADR-0049 §6, added for this). The change is saved first
  (`pending_billing_change`: cycle, version, time) and the events carry `billing:{type}:{machine}:{version}` ids and
  the saved time, so a retry after an outage replays instead of switching twice; the sync finishes it.
- A CloudBill outage answers `503 billing_unavailable` instead of an error page; nothing is changed.

## Confirmations

Start runs at once (nothing is lost; billing does not change). Stop and reboot ask first, saying what happens (stop:
shut down, still charged while stopped; reboot: interrupted for a minute or two). Destroy asks for the machine's name.
The same rules apply from the machine page (buttons) and the list (the card's "⋯" menu): one component,
`MachineActions`.

## Prices shown

The list, detail and create pages show CloudBill's quote for the machine's offering (hourly, and CloudBill's quote for
730 hours). The create page's month total is **CloudBill's own sum** of the size × 730 h and the IPv4 × 1 month
(`POST /machines/estimate` → `totals.total`); the portal never adds prices. All exclude tax.

## API

| | |
|---|---|
| `GET /organizations/{org}/virtual-machines` | list (destroyed ones for 7 days) + limits in use |
| `POST /organizations/{org}/virtual-machines` | order (`billing.ready`) |
| `POST /organizations/{org}/virtual-machines/estimate` | CloudBill's total for a size, image, IPv4 and billing |
| `GET /organizations/{org}/virtual-machines/{virtual_machine}` | one machine, with its activity |
| `POST …/virtual-machines/{virtual_machine}/start` (`billing.ready`), `/stop`, `/reboot` | power |
| `DELETE …/virtual-machines/{virtual_machine}` with `confirm_name` | destroy |
| `POST …/virtual-machines/{virtual_machine}/billing` `{billing_cycle}` (`billing.ready`) | change hourly / monthly / yearly |
| `GET/POST /organizations/{org}/ssh-keys`, `DELETE …/ssh-keys/{ssh_key}` | SSH public keys (fingerprints as `ssh-keygen -l`) |

Viewing needs `resources.view`; everything else `resources.manage` (owner, admin, member).

## Not yet

See docs/OPEN_ITEMS.md.

## Console

`POST /virtual-machines/{id}/console` (members who manage resources, running machines only) returns a short-lived
console URL from CloudStack's `createConsoleEndpoint` (4.18+), with the caller's address. A new one each time; each is
in the machine's activity. The machine page opens it in a new tab ("Console") or copies it ("Copy console URL"). The
URL's host is CloudStack's console proxy: in production its public address and SSL come from CloudStack's own settings
(`consoleproxy.url.domain`, `consoleproxy.sslEnabled`); QA's points at a private address.

## Names

`name` is the hostname (lower-case letters, digits, hyphens; unique among the project's live machines) and
`display_name` free text shown instead of it. `PATCH /virtual-machines/{id}` with either (CloudStack's
updateVirtualMachine): the display name any time (null clears it), the hostname only while the machine is stopped, as
CloudStack asks. Both are in the machine's activity.

## SSH keys

Images signing in by an SSH key from the cloud (`ssh_key_method` provider) get the chosen key as a CloudStack key pair
of the machine's own account or project, named `portal-<hash of the key>` and reused (also when CloudStack has it
under another name: found by its MD5 fingerprint), passed as `keypairs` at deploy. `POST /virtual-machines/{id}/ssh-key`
`{ssh_key_id}` puts another key on a stopped machine (resetSSHKeyForVirtualMachine); it applies on the next start, and
the machine shows the new key once the cloud's job is done. Images taking their key by startup script can't change it
from the cloud.

## Reinstall

`POST /virtual-machines/{id}/reinstall` `{image_id}` (running or stopped; CloudStack's restoreVirtualMachine with the
image's template in the region): the boot disk starts over, data volumes, address and size stay, and the machine keeps
its state. The image must fit its boot disk. When it is done the image becomes the machine's and its licence billing
follows from then: a licence starts (registered), ends (terminated) or changes (offering or quantity). A machine on a
monthly or yearly term (or paid monthly) whose licence would change must move to hourly first. Images signing in by
password get one with Reset password afterwards. shortcut: a failed CloudBill call here is reported and in the activity,
not retried; move to the billing-change retry when reinstalls become common.

## Networks (NICs)

`GET /virtual-machines/{id}/nics` reads the machine's interfaces from the cloud (network, IP, MAC, default), with the
portal's network of each. `POST …/nics` `{network_id, ip_address?}` adds one of the organization's networks of its
region and its cloud account or project (shared networks: any) — addNicToVirtualMachine; `DELETE …/nics/{nic}` removes
one (not the default) — removeNicFromVirtualMachine; `POST …/nics/{nic}/default` makes one the default —
updateDefaultNicForVirtualMachine, and that network becomes the machine's network here. One at a time, each a job and a
task; a network's first machine implements it (its billing starts).

## Affinity groups

`GET|POST /affinity-groups`, `DELETE /affinity-groups/{id}` (Compute → Affinity groups): a project's groups per region,
made in the cloud account or project of their project (createAffinityGroup), types host anti-affinity, non-strict host
anti-affinity, host affinity, non-strict host affinity; deleted once no live machine is in them. `PUT
/virtual-machines/{id}/affinity-groups` `{affinity_group_ids}` sets a stopped machine's groups, all at once (an empty
list takes it out of every group; updateVMAffinityGroup), ready groups of its project, region and cloud owner. Free.

CloudStack checks a project's affinity groups against project membership, even for a domain admin: the portal makes
the connection's own account an admin of each project it creates (`joinProject`, addAccountToProject; projects made
before were joined once). Verified on QA: a project's group created and deleted with the connection's keys.

## Schedules

`GET|POST /virtual-machines/{id}/schedules`, `PUT|DELETE …/schedules/{schedule}` (the machine's Schedules tab): start,
stop, force stop or reboot when a five-field cron expression matches in a time zone, from an optional `starts_at` to an
optional `ends_at`; on or off; at most 10 per machine. They live in CloudStack (4.19+ VM schedules: createVMSchedule,
updateVMSchedule, deleteVMSchedule), which runs them; another action replaces the schedule there (CloudStack keeps a
schedule's action), and a start is sent no earlier than a minute from now (CloudStack refuses a past one). The next run
is shown from the expression. `platform:machines:sync` follows what they did (a scheduled machine's real state is read;
a change is in its activity, "By a schedule") and holds start schedules off in the cloud while the account isn't ready
for service (closing, restricted, suspended), letting them go once it is. CloudStack signs values with Java's URL
encoding, so the client leaves `*` (cron) unencoded and encodes `~`.
## Settings

Staff choose on each CloudStack connection which VM settings customers may change ("VM settings customers may
change", a list read from CloudStack's `listDetailOptions`). `GET /virtual-machines/{id}/settings` shows only those, with
their values and CloudStack's suggested values; `PUT …/settings` `{settings: {key: value|null}}` changes them while the
machine is stopped (updateVirtualMachine details). CloudStack replaces a machine's details as a whole, so every other
detail (staff's, or a custom size's cpuNumber/memory) is sent back as it was. None allowed: the tab says so.

## Started or stopped outside the portal

A machine's running/stopped state is compared with the cloud's: every minute `platform:machines:sync` checks idle
machines not checked for 2 minutes (oldest first, up to 200), and opening a machine checks it if not checked for 30 s
(`machines.state_checked_at`). A change made in the cloud's console, or by a CloudStack VM schedule, becomes the
machine's status with an activity entry ("Outside the portal", or "By a schedule, or outside the portal"). Start or Stop
on a machine the cloud already has so just catches up, without calling the cloud; a start or stop job that fails because
it was already so leaves no error. Billing is unaffected (a stopped machine is billed like a running one).
