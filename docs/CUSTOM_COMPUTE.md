# Custom compute plan

Customers choose their own vCPU and memory instead of a fixed size, and pay **per vCPU** plus **per GB of memory**,
hourly, monthly or yearly like every other product. Fixed plans stay as they are; a custom plan is one more plan in
Compute plans. Prices live in CloudBill (ADR-0064): the platform publishes what it measures, staff price it.

## What the customer sees

- Create machine → Plan: the fixed plans, plus **Custom** ("choose vCPU and memory").
- Custom: two sliders or steppers, vCPU (e.g. 1–16) and memory in GB (e.g. 1–64), within the limits staff set, and the
  price as it changes: "4 vCPU × ₹0.80 + 8 GB × ₹0.20 = ₹4.80/hour".
- Resize (stopped machine, as today): to another fixed plan, or to new custom values. A custom machine's page shows
  "Custom · 4 vCPU · 8 GB".

## What staff set

- Admin → Compute plans → **New custom plan**: name, the CloudStack **custom compute offering** it deploys on in each
  region (only custom offerings can be chosen), and limits: vCPU min/max, memory min/max (GB, whole GB), and memory per
  vCPU min/max (e.g. 1–8 GB per vCPU, so nobody orders 16 vCPU with 1 GB).
- CloudBill → Offering prices: the plan arrives as **two offerings** (below); staff price each (hourly, monthly,
  yearly, optional "a year, paid monthly"). Offered once both are priced.

## How it is billed

CloudBill allows one active hourly price per offering, so the two unit prices are two offerings:

| Offering | Unit | Meter | Billed as |
|---|---|---|---|
| `cloud.compute.plan.<code>.vcpu` | vCPU | `compute.instance.hours` | the machine (`compute.instance`), quantity = vCPUs |
| `cloud.compute.plan.<code>.memory` | GB memory | `compute.memory.hours` (new) | a new resource type `compute.memory`, quantity = GB |

- Hourly: vCPU-hours and GB-hours (duration × quantity, as volumes are billed per GB today).
- Monthly / yearly: the recurring price × quantity, upfront from a prepaid wallet; "a year, paid monthly" needs an
  instalment plan on each of the two offerings.
- Resize: a quantity change on both parts (custom → custom), or an offering change (fixed ↔ custom), the way a resize
  moves a machine between plans today. Billing switches (hourly ↔ monthly) move both parts together.
- Licences priced per vCPU (Windows) use the machine's own vCPU count.
- **No CloudBill code changes expected**: per-unit quantities, duration meters and quantity changes exist. The
  platform creates the `compute.memory` resource type and meter when it publishes (CatalogPublisher).

## What changes in the platform

1. **Machines know their own size.** New `cpu` and `memory_mb` columns on machines, filled for every machine (fixed
   plans copy their plan's values; a migration fills existing ones). Quotas, metrics, licences, resize, snapshots and
   the API read the machine's values instead of its plan's (about 8 places read `size->cpu` / `size->memory_mb` today).
2. **Custom plans.** Plans get a kind (fixed / custom) and limits; a custom plan's region mapping must be a CloudStack
   custom offering (`isCustom()`); CloudStack deploys and scales with the chosen `cpuNumber` / `memory` (deploying with
   a custom offering already sends them).
3. **Publishing.** A custom plan publishes its two offerings (and the `compute.memory` meter and resource type).
4. **Ordering and billing.** Order validation (limits, ratio, quota), two price references per custom machine, two
   CloudBill resources, resize and billing switches on both, the customer catalog lists the custom plan with its unit
   prices and limits.
5. **Portal.** Create machine (Custom option, steppers, live price), Resize dialog (custom values), machine page.
6. **Docs**: docs/MACHINES.md, CATALOG_PUBLISHING.md codes table; a CloudBill ADR-0064 note (two offerings per custom
   plan).

## Tests

- Order custom hourly: two resources registered with the right offerings and quantities; refused outside the limits
  or the memory-per-vCPU ratio; quotas count the chosen vCPU and memory.
- Monthly and yearly (upfront and paid monthly) on both parts; switch hourly ↔ monthly moves both.
- Resize custom → custom (quantities change), fixed → custom and custom → fixed (offerings change), on CloudStack too.
- Windows licence on a custom machine billed per chosen vCPU.
- Not priced (either part): not offered. Existing fixed-plan tests unchanged.
- Mount specs for the Create machine and Resize screens with a custom plan.
- Live QA check (Custom Offering on QA Sim 1), cleaning up only what it creates.

## Decisions (recommended defaults; change any)

1. **Limits:** 1–16 vCPU, 1–64 GB memory, 1–8 GB per vCPU (set per custom plan by staff).
2. **Memory steps:** whole GB (CloudStack takes MB; 1 GB = 1024 MB).
3. **CPU speed:** from the connection setting "CPU speed for custom offerings" (already used today).
4. **One custom plan to start** ("Custom", general purpose). More (e.g. a high-memory custom plan with other prices)
   are the same thing with other limits and prices.
5. **Dev prices:** ₹0.55 per vCPU-hour and ₹0.25 per GB-hour; ₹349 / ₹149 a month; ₹3,499 / ₹1,499 a year (USD at
   ÷ 84), with "a year, paid monthly" on both.

## Steps (each tested and shipped on its own)

| # | What | Status |
|---|---|---|
| 1 | Machines store their own vCPU and memory; every reader uses them (no behaviour change). | ✓ |
| 2 | Custom plans in the admin (kind, limits, custom offering only) and publishing their two offerings. | ✓ |
| 3 | Ordering and billing a custom machine (API), resize and billing switches. | ✓ |
| 4 | Portal: Create machine, Resize, machine page. | ✓ |
| 5 | Dev: a "Custom" plan on QA's Custom Offering, priced; live check; docs. | ✓ (2026-12-05) |

**Live check (QA Sim 1, 2026-12-05):** 1 vCPU / 1 GB hourly → both parts billed hourly (vCPU 1, memory 1 GB) →
monthly and back (both parts) → stopped, resized to 1 vCPU / 2 GB on CloudStack's Custom Offering (memory part 2 GB)
→ destroyed (both parts and the boot disk terminated). Only the check's own machine and network were made and removed.

**Not yet:** scheduling a resize to a custom size for the end of a yearly term (fixed plans only; marked shortcut).

**Found on the way:** the setup that declares resource types and meters in CloudBill was cached under fixed keys, so a
type added in a release (here `compute.memory`) never reached an existing install; the keys now follow the lists. A
refused mapping request's answer is kept by CloudBill under its idempotency key, so mapping keys change with the list
too.
