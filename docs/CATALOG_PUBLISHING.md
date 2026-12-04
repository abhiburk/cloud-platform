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
| 5 | CP | Products drop their price columns (no billing options either); the billing options shown come from CloudBill's prices; `PriceReference` is built from the product's code and the chosen option; quotes and registrations use the one offering; product pages show priced / not priced with the link; "Offered" needs a price. |
| 6 | Both | Start fresh: archive the old offerings in CloudBill, republish from CP, price in CloudBill, check a machine, a volume, an IP and a licence end to end (hourly and monthly). |

## Codes

Everything the platform publishes is its own, prefixed `cloud.` so it never collides with services or offerings staff
made by hand in CloudBill (the sample catalog's services require attributes the platform doesn't send).

Services: `cloud.compute`, `cloud.storage`, `cloud.networking`, `cloud.licences`, `cloud.addons`.

Offerings: `cloud.compute.plan.<plan>`, `cloud.storage.class.<code>`, `cloud.storage.snapshot`,
`cloud.storage.backup.<code>`, `cloud.storage.image`, `cloud.network.ipv4`, `cloud.network.type.<code>`,
`cloud.network.load_balancer`, `cloud.network.vpn`, `cloud.network.bandwidth`, `cloud.licence.<code>`,
`cloud.addon.<code>`, `cloud.service.<code>`. Never reused for another product.

Meters (created when missing): `compute.instance.hours`, `storage.volume.hours`, `storage.snapshot.hours`,
`storage.backup.hours`, `storage.image.hours`, `license.os.hours`, `network.ip_address.hours`, `network.network.hours`,
`network.vpc.hours`, `network.load_balancer.hours`, `network.vpn_connection.hours` (duration, by resource type) and
`network.bandwidth.gb` (sum).

**When it runs:** after a product is saved in the admin, every 5 minutes (`platform:catalog:publish`, retrying
failures; `--all` sends everything) and from **Publish to CloudBill** on the product lists. What was sent is kept in
`catalog_publications` (an unchanged product isn't sent again; a removed one's offering is made inactive).

**Resource types stay on CloudBill's old services until step 5**: CloudBill matches a resource's offering within the
service its resource type maps to, so they move to the `cloud.*` services together with CP billing by these codes.

## What staff stop doing

Creating services and offerings in CloudBill before a product exists in CP; picking "Hourly price" and "Fixed term
offering" codes, or any billing cycle, in CP's forms; keeping two offerings (hourly and term) per product.
