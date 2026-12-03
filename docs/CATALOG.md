# Catalog and prices (slice 3a)

What customers can choose when they create a machine, and what it costs.

## Who owns what

| | Owner | Where |
|---|---|---|
| Clouds (connections) | staff | admin → Infrastructure → Clouds (`clouds`; keys encrypted) |
| Regions | staff | admin → Infrastructure → Regions: a cloud and one of its places (zone, region, cluster), or **Import from cloud** (hidden drafts) |
| Images, sizes (what exists) | the cloud provider | `CloudProvider::templates() / computeOfferings()`; sizes move to plans in A5 |
| What is offered, names, order | staff | admin → Catalog (Regions, Images, Sizes) |
| Prices | **CloudBill** | price books; the platform stores only *which* price a size is sold at |

## Sync

`php artisan platform:catalog:sync` or **Sync from cloud** brings each region's templates from its own cloud into
`catalog_images` (one row per region), and compute offerings into `catalog_sizes`. It never creates regions. New items arrive **hidden**. Specs (CPU,
memory, disk, OS) follow the provider; names staff changed are kept. An item the provider no longer has is marked
missing and hidden, never deleted.

## Prices

Staff choose a size's **CloudBill price** from the default price book's active prices (offering + how it is charged:
usage on a meter such as `compute.instance.hours`, or recurring per billing cycle). The unit comes from CloudBill (the
meter's unit, or the cycle). A size can be offered only with a price (database check).

Customers see `POST /pricing/quotes` for **their own billing account** (their price book, currency and discounts):
the price per unit and, for hourly prices, CloudBill's quote for **730 hours** as the monthly estimate. The platform
never adds, multiplies or converts. Prices exclude tax (added on the invoice). Quotes are cached per account for
10 minutes. A size CloudBill can't price for the account is left out, not shown without a price.

## API

`GET /api/v1/organizations/{organization}/catalog` (any member who can see resources):

```json
{ "currency": "INR", "prices_available": true,
  "regions": [{ "id": "…", "code": "in-mum-1", "name": "Mumbai 1", "location": "Mumbai, India" }],
  "images":  [{ "name": "Ubuntu 24.04 LTS", "os_family": "linux", "min_disk_gb": 10,
                "regions": [{ "region_id": "…", "image_id": "…" }] }],
  "sizes":   [{ "id": "…", "code": "starter", "name": "Starter", "cpu": 1, "memory_mb": 2048, "disk_gb": 40,
                "price": { "unit": "hour", "amount": { "amount": "3.50", "currency": "INR" },
                           "monthly": { "amount": "2555.00", "currency": "INR" }, "excludes_tax": true } }] }
```

Only the Billing module calls CloudBill (`Billing\Application\Prices`); the Catalog module asks it.
