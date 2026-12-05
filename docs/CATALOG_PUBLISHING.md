# Publishing the catalog to CloudBill (plan, awaiting approval)

The Cloud Platform decides what is sold; CloudBill decides what it costs (CloudBill ADR-0064). Decided with the product
owner on 2026-12-05: prices in every currency the CloudBill tenant enables (only **INR** today; currencies are CloudBill's setting, nothing in CP is fixed to one); **start fresh** (development data: republish everything, price once,
no migration).

## Flow

1. Staff create a product in CP (from a cloud offering, as today). Nothing about prices or billing cycles: those are
   CloudBill's.
2. CP publishes it to CloudBill: its service (once), its offering (one per product), and the unit CP measures it in
   (machine-hours, GB-hours, GB of traffic).
3. Its page in CP says **Not priced · Set prices in CloudBill ↗**; it can't be offered to customers yet.
4. Staff open the link and add its prices in one form, per enabled currency: hourly, monthly, yearly, whichever they sell it on.
5. CP sees the prices (quotes): the product can be offered once it has one, and customers choose among the billing
   options it has a price for, at CloudBill's price for their account.

## Steps (each tested and shipped on its own)

| # | Where | What |
|---|---|---|
| 1 ✓ | CloudBill | Bind a resource to the prices of its offering **that match its billing option** (ADR-0064 §2), with tests for hourly / monthly / yearly, commitments and offering changes. Nothing else changes yet. |
| 2 ✓ | CloudBill | Admin → Catalog & pricing → **Offering prices**: every offering with its prices and status (Waiting for prices / Priced); **Set prices** in one form (hourly on the offering's meter, monthly, yearly, per enabled currency); link by code: `/admin/{tenant}/offering-prices?tableSearch=<code>`. Offerings take a `meter` from the catalog API; no integration marker (the catalog stays integration-independent; the audit log says who published). |
| 3 | CloudBill | Grant the CP integration `catalog:write`. **Done in dev (2026-12-05):** the integration permits it and CP's key `cloud-platform-20261204` holds it (`local-dev` revoked). Every other environment needs the same: add `catalog:write` to CP's integration in CloudBill, issue CP a key with it, put it in `CLOUDBILL_API_KEY`. |
| 4 ✓ | CP | `CatalogPublisher`: ensure services and meters; upsert one offering per product on save (code, name, service, meter, unit), publish its version; archive on retire; "Sync all" in the admin; retried until it succeeds. |
| 5 ✓ | Both | Products' prices follow from their published code (`SoldInCloudBill`: `<offering>` usage on its meter, recurring per cycle, one-time); the old price columns are read by nothing (kept, not dropped) and their "offered needs a price" checks are gone from the database. The admin shows each product's prices from CloudBill ("Hourly · Monthly" / "Not priced", linking to Offering prices, signed in) and offers a product only once it has a price. Ordering refuses an option CloudBill doesn't price ("… is not offered Yearly"). Resource types map to the `cloud.*` services. A switch back to hourly tells CloudBill `billing_cycle: hourly` (same offering). Add-ons are billed hourly on `service.addon.hours`; CloudBill's form gained One-time prices and "By usage" for meters that aren't hours (traffic). |
| 6 ✓ (dev) | Both | Old offerings inactive in CloudBill (resources already on them bill until they end); the platform's offerings priced in the default book (INR and USD list prices): machine plans, SSD storage, snapshots, backups, template/ISO storage, IPv4, VPC, load balancer, Windows licence (per vCPU), add-ons hourly/monthly/yearly, account services monthly/yearly, one-time services. "A year, paid monthly" (12 instalments) for plans, VPC, storage, the licence and the load balancer; IPv4, add-ons and services yearly upfront. Free: isolated and L2 network types (**Free** switch on the type), site-to-site VPN, outbound traffic, VPC tiers, remote access VPN. Kubernetes stays unpriced (later). |

## Codes

Everything the platform publishes is its own, prefixed `cloud.` so it never collides with services or offerings staff
made by hand in CloudBill (the sample catalog's services require attributes the platform doesn't send).

Services: `cloud.compute`, `cloud.storage`, `cloud.networking`, `cloud.licences`, `cloud.addons`.

Offerings: `cloud.compute.plan.<plan>` (a custom plan: `cloud.compute.plan.<plan>.vcpu` and `.memory`, docs/CUSTOM_COMPUTE.md), `cloud.storage.class.<code>`, `cloud.storage.snapshot`,
`cloud.storage.backup.<code>`, `cloud.storage.image`, `cloud.network.ipv4`, `cloud.network.type.<code>`,
`cloud.network.load_balancer`, `cloud.network.vpn`, `cloud.network.bandwidth`, `cloud.licence.<code>`,
`cloud.addon.<code>`, `cloud.service.<code>`. Never reused for another product.

Meters (created when missing): `compute.instance.hours`, `compute.memory.hours`, `service.addon.hours`, `storage.volume.hours`, `storage.snapshot.hours`,
`storage.backup.hours`, `storage.image.hours`, `license.os.hours`, `network.ip_address.hours`, `network.network.hours`,
`network.vpc.hours`, `network.load_balancer.hours`, `network.vpn_connection.hours` (duration, by resource type) and
`network.bandwidth.gb` (sum).

**When it runs:** after a product is saved in the admin, every 5 minutes (`platform:catalog:publish`, retrying
failures; `--all` sends everything) and from **Publish to CloudBill** on the product lists. What was sent is kept in
`catalog_publications` (an unchanged product isn't sent again; a removed one's offering is made inactive).

**Resource types map to the `cloud.*` services** (since step 5; CloudBill matches a resource's offering within the
service its type maps to). Resources registered before keep their old offerings until they end (step 6 starts fresh).

## What staff stop doing

Creating services and offerings in CloudBill before a product exists in CP; picking "Hourly price" and "Fixed term
offering" codes, or any billing cycle, in CP's forms; keeping two offerings (hourly and term) per product.

## Free products

A network type can be **Free (not billed)** (admin → Network types): it has no CloudBill offering, its networks are never
registered with CloudBill and customers see "Free" with no billing options. A cloud service's billed unit (load
balancer, VPN, traffic…) is free or billed in Cloud services. Everything else that is sold needs a price in CloudBill.

## Price books (CloudBill ADR-0065)

A customer is priced from **its one price book** (assigned in CloudBill; else the default book), never from another:
what its book doesn't price isn't offered to it, since the portal shows each customer only what CloudBill prices for
its account. The admin counts a product as priced when **any** active book prices it and says where ("also
Enterprise", "only in Enterprise"); an organization's page shows its book (Billing → Price book; change it with
Open in CloudBill). Prices are set per book on the offering's page in CloudBill (Catalog & pricing → Offerings).

