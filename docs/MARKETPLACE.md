# Marketplace (plan, 2026-12-02)

Services the cloud itself doesn't provide, sold and billed alongside it: control panels (cPanel/WHM, Plesk,
DirectAdmin), server software licences (CloudLinux, Imunify360, LiteSpeed, Softaculous), ready-made apps
(WordPress, Docker…), and services run by people (support plans, managed hours, migrations). Nothing here is
tied to CloudStack: products and their fulfilment are the portal's own, and billing is CloudBill's, as for
compute.

## 1. Name and shape (recommendation)

**Marketplace** in the main menu, with three kinds of products:

| Kind | Examples | Bought for | Billed |
|---|---|---|---|
| **Licences and add-ons** | cPanel/WHM (by number of accounts), Plesk (by edition), DirectAdmin, CloudLinux, Imunify360, LiteSpeed, Softaculous | one machine | monthly or yearly, for as long as the machine has it; ends with the machine |
| **Apps** (one-click) | WordPress, LAMP, Docker, Node.js, a control panel ready-installed | a new machine | free; only the machine (and any licence) is billed |
| **Services** | support plans, managed-service hours, migration, security audit | the organization | monthly/yearly plan, or one-off |

"Marketplace" is what customers know from other clouds (DigitalOcean, AWS) and covers all three. The machine page
gets an **Add-ons** tab for what one machine has. Everything bought also appears on Billing → Subscriptions, as
today.

First-party only: we sell what we choose to sell. A marketplace with outside sellers (their own prices and
payouts) is a different business and is not planned.

## 2. Where things live

| Concern | Where | Why |
|---|---|---|
| Prices, cycles, trials, coupons, tax, invoices | **CloudBill**: an offering per product (and per tier/edition), prices per currency and cycle | All billing configuration lives in CloudBill |
| Product page content: name, logo, description, category, tiers shown, compatibility (OS, minimum memory, needs a public IP), how it is fulfilled | **Portal admin → Marketplace** (catalogue), mapped to CloudBill offerings like sizes and extras are | It is product content, not billing |
| Fulfilment (issue and revoke a licence, install, a task for people) | Portal **Marketplace** module, through a `Fulfilment` contract with one driver per vendor | Vendors change; the portal never depends on one |
| Limits | Quotas: e.g. `marketplace.licences` (count) | One registry entry (docs/QUOTAS.md) |

## 3. Fulfilment drivers

One contract: `provision(order) → reference`, `status(reference)`, `change(reference, tier)`, `suspend`, `resume`,
`revoke`. Drivers:

- **Simulated**: like the simulated cloud. Licences appear after a short delay, so everything can be built and
  tested before vendor accounts exist.
- **cPanel Manage2** (partner API): a licence bound to the machine's public IP; tier changes; expiry.
- **Plesk Key Administrator** (partner API): a key per edition, bound to the machine.
- **DirectAdmin / CloudLinux / Imunify360 / LiteSpeed**: the same shape, added one by one as partner accounts
  are opened.
- **Manual**: services done by people. The order becomes a task in an admin queue with an owner and due date; the
  customer sees its progress. It completes when staff mark it done.
- **Install** (for apps, and panels at creation): the image plus cloud-init user data, run on the machine's first
  boot. No agent on customers' machines.

Vendor credentials stay in `.env` and the admin never shows them.

## 4. Order flows

**Add a licence to a machine**: Marketplace → product → tier → machine (only compatible ones; the reason given
when one is not, e.g. "needs AlmaLinux or Rocky", "needs 2 GB memory", "needs a public IPv4") → cycle → coupon →
summary (CloudBill's quote, wallet/credit check as for machines) → order.

1. The driver issues the licence.
2. CloudBill bills it as a resource-bound item of that machine.
3. The customer gets the licence and its activation steps.

On a machine that already exists the portal **does not log in to install anything**: it gives the licence and
the vendor's one-line install command. On a new machine it installs at first boot.

**Create a machine with an app or panel**: the create-machine page gains an "Apps" choice beside the image. The
image plus install script is set, and the licence (if any) is ordered with the machine, in the same summary.

**Order a service**: product → plan or one-off → summary → order → a CloudBill subscription (plan) or a one-off
charge; manual fulfilment opens a task.

## 5. Life cycle

| Event | What happens |
|---|---|
| Machine destroyed | Its licences are revoked and their billing ends (as the IPv4 and Windows licence today) |
| Machine's public IP changes | IP-bound licences are moved by the driver |
| Change tier (cPanel accounts, Plesk edition) | Driver changes it; CloudBill changes the item (prorated or at the term's end, as machines) |
| Cancel | At the end of the paid period (licences are bought monthly from vendors); revoked then |
| Account suspended (enforcement) | Licences stay (the machines are stopped anyway); terminated: revoked by staff's teardown |
| Vendor refuses or fails | Order fails clearly, nothing billed; a licence that later goes invalid alerts staff |

**Staff reconciliation**: a monthly check compares each vendor's own licence list with ours. Licences we pay for
but don't bill, or bill but the vendor has revoked, are listed for staff. This protects margin.

## 6. Screens (design variants on a canvas before building, as usual)

- **Marketplace**: categories (Control panels, Security, Performance, Apps, Services), search, product cards
  (logo, one line, "from ₹…/month" from CloudBill).
- **Product page**: what it is, tiers with prices, compatibility, FAQ, "Add to a machine" / "Create a machine
  with it" / "Order".
- **Order panel** as on the create pages: summary, coupon, wallet check.
- **Machine → Add-ons tab**: its licences and apps, the licence key and steps, change tier, cancel.
- **My services**: services and their tasks; Billing → Subscriptions lists them too.
- **Admin**:
  - Marketplace catalogue: products, tiers, compatibility, driver, CloudBill mapping
  - Licences: every issued licence and its state
  - Task queue: manual services
  - Reconciliation report

## 7. Slices

| Slice | Contents |
|---|---|
| **M1 Catalogue and storefront** | Marketplace module and tables; admin catalogue mapped to CloudBill offerings; Marketplace and product pages with CloudBill prices; quotas resource; design variants first |
| **M2 Services (manual)** | Order a service plan or one-off; CloudBill subscription; admin task queue; customer progress; cancel |
| **M3 Licences on a machine** | Fulfilment contract; Simulated driver; compatibility rules; order on an existing machine; machine Add-ons tab; revoke with the machine; tier change; cancel at period end |
| **M4 Apps and panels at creation** | "Apps" on the create-machine page; images plus cloud-init scripts; licence ordered with the machine |
| **M5 Vendor drivers** | cPanel Manage2, Plesk KA (then others), with partner accounts; reconciliation report |

M1–M4 work fully on the Simulated driver. M5 needs your partner accounts.

## 8. Decisions (my recommendation; confirm or change)

1. **Name**: "Marketplace" (alternatives: "Store", "Add-ons").
2. **First products**: cPanel/WHM, Plesk, Softaculous, Imunify360; apps: WordPress, LAMP, Docker; services:
   Standard and Priority support plans.
3. **Existing machines**: licence plus instructions, no remote install. **New machines**: installed at first boot.
4. **Cycles**: monthly and yearly for licences and plans; no hourly (vendors bill monthly).
5. **Trials**: none at first; CloudBill supports them (ADR-0056) when a vendor allows.
6. **Cancel**: at the end of the paid period, never a refund of a started month (vendors don't refund us).
7. **Sellers**: first-party only.
