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

## Prices shown

The list, detail and create pages show CloudBill's quote for the machine's offering (hourly, and CloudBill's quote for
730 hours). The create page's month total is **CloudBill's own sum** of the size × 730 h and the IPv4 × 1 month
(`POST /machines/estimate` → `totals.total`); the portal never adds prices. All exclude tax.

## API

| | |
|---|---|
| `GET /organizations/{org}/machines` | list (destroyed ones for 7 days) + limits in use |
| `POST /organizations/{org}/machines` | order (`billing.ready`) |
| `POST /organizations/{org}/machines/estimate` | CloudBill's month total for a size (+ IPv4) |
| `GET /organizations/{org}/machines/{id}` | one machine, with its activity |
| `POST …/machines/{id}/start` (`billing.ready`), `/stop`, `/reboot` | power |
| `DELETE …/machines/{id}` with `confirm_name` | destroy |
| `GET/POST /organizations/{org}/ssh-keys`, `DELETE …/ssh-keys/{id}` | SSH public keys (fingerprints as `ssh-keygen -l`) |

Viewing needs `resources.view`; everything else `resources.manage` (owner, admin, member).

## Not yet

Volumes, more public IPs, snapshots and firewalls (3c and later); console and metrics (the simulator has no real
data); resizing; Windows images (need a licence price in CloudBill first).
