# Add-ons and services

Products the cloud doesn't provide, sold through the Marketplace. Three kinds, built in order:

1. **Machine add-ons**: tied to one machine (managed backup, a cPanel licence, monitoring, managed OS). Built.
2. **Account services**: not tied to a resource (support plans, managed services). Built.
3. **One-time services**: setup, migration, hours of help. Built.

Every price lives in CloudBill; the portal only says which offering an add-on is sold at.

## 1. Machine add-ons

### Setting one up (staff)

1. In **CloudBill**: an offering in the `addons` service (create the service once: *Add-ons and services*) and a price
   in the price book for every currency, recurring monthly and/or annual (or an hourly usage price). The portal's
   integration key can't change CloudBill's catalog, so staff do this there.
2. In the **portal admin**, Catalog → *Options and licences* → **New add-on**:
   - code (never changes), name, summary, details (shown in the Marketplace), order
   - **delivery**: *works as soon as it is added*, or *staff set it up first* (billed from then)
   - **only for**: Linux or Windows machines, or any
   - **priced per**: machine, vCPU (× the machine's vCPUs), or GB (× the boot disk's GB)
   - the CloudBill hourly price and/or the fixed-term offering, then *Offered to customers*
3. A Marketplace app can **suggest** an add-on (its licence): it is ticked with the app on the create page, and the
   customer can untick it to bring their own.

### Billing

- Each add-on is its own CloudBill resource, type `service.addon`, id = the add-on's id, metadata `machine_id`,
  `addon`. It follows the machine's billing: hourly → its hourly price, else its monthly term (prorated); monthly or
  yearly → that term; a year paid monthly → the monthly term.
- Registered once it works **and** the machine is billed: from the later of the two. Staff-delivered ones are never
  billed before staff mark them set up.
- Terminated when the customer removes it or the machine is destroyed. One not yet set up is cancelled, never billed.
- When the machine changes billing cycle or size, its add-ons follow (offering, cycle, quantity) with an event id
  `billing:addon:{id}:{machine billing version}`, so a retry replays.
- `platform:machines:sync` retries every CloudBill call left open.

### Customer screens

- **Marketplace → Add-ons**: a card per add-on with its prices, what is included, and whether staff set it up.
- **Create a machine**: an *Add-ons* section (for the image's OS, priced at the chosen billing); `?addon=code`
  preselects one; the summary and the estimate include them.
- **Machine page**: an *Add-ons* panel: status (*Being set up by our team · not billed yet*), staff's note, add or
  remove one.

### Staff queue

Admin → Orders → **Machine add-ons**: those waiting to be set up (badge count). *Mark as set up* (with a note to the
customer) starts billing and notifies them; *Can't set up* cancels it with a reason.

### API

| | |
|---|---|
| `GET /organizations/{org}/catalog` | `addons[]`: code, name, description, details, per, delivery, os_family, prices per cycle |
| `POST …/virtual-machines` | `addons: [code]` |
| `POST …/virtual-machines/estimate` | `addons: [code]` |
| `GET …/virtual-machines/{id}` | `addons[]`: id, code, name, status (`pending` / `active`), per, price, note |
| `POST …/virtual-machines/{id}/addons` | `{ code }`: needs a ready billing account |
| `DELETE …/virtual-machines/{id}/addons/{addon}` | billing ends now |

### Limits

- shortcut: the wallet check on order covers what is charged upfront for fixed-term machines; a monthly add-on on an
  hourly machine is charged by CloudBill once registered, not checked against the wallet first.
- Growing a boot disk doesn't change a per-GB add-on's quantity yet (a resize does change per-vCPU ones).

## 2. Account services

Sold to the organization, monthly or yearly: support plans, a dedicated account manager, managed services.

### Setting one up (staff)

1. In **CloudBill**: an offering in the `addons` service with a recurring price, monthly and/or annual, per currency.
2. In the portal admin, Catalog → *Options and licences* → **New add-on or service** → *Account service*: code, name,
   summary, details, delivery (at once, or staff set it up first), **group** (services in one group replace each
   other: `support` for support plans), the fixed-term offering, then *Offered to customers*.

### Billing

- Each subscription is its own CloudBill resource, type `service.account`, id = the subscription's id, on the
  organization's subscription, at the cycle chosen (monthly or annual, charged in advance).
- A prepaid wallet must cover the first period when subscribing; the account must be ready (`billing.ready`).
- Registered from when it works (staff-delivered ones once staff mark them set up); terminated when cancelled.
  CloudBill prorates: cancelling or switching plans credits the unused time.
- Choosing another service of the same group ends the current one now and starts the new one.
- Closing or terminating the organization ends them all (`OrganizationTeardown`).
- `platform:services:sync` (every minute) retries any CloudBill call left open.

### Customer screens

Marketplace → **Services**: *Your services* (status, staff's note, cancel) and a card per service with its monthly
and yearly price. Subscribing asks first, saying what is charged now and which plan it replaces. Subscribing and
cancelling need *billing.manage*; seeing them, *billing.view*.

### Staff queue

Admin → Orders → **Account services**: those waiting to be set up; *Mark as set up* (billing starts, the customer is
told) or *Can't set up* (cancelled with a reason, never billed).

### API

| | |
|---|---|
| `GET /organizations/{org}/catalog` | `services[]`: code, name, description, details, group, delivery, prices (monthly, annual) |
| `GET …/marketplace/services` | the organization's services (live, and those ended in the last 90 days) |
| `POST …/marketplace/services` | `{ code, billing_cycle: monthly \| annual }` |
| `DELETE …/marketplace/services/{id}` | ends it now |

## 3. One-time services

Done once by staff: a migration, engineer hours, a setup. Charged once when the work is done, never if cancelled.

### Setting one up (staff)

1. In **CloudBill**: an offering in the `addons` service with a **one-time** price (charge type `one_time`) per
   currency. CloudBill bills it through one-time subscription charges (its ADR-0061).
2. In the portal admin, *New add-on or service* → *One-time service*: code, name, summary, details, and its CloudBill
   one-time price. Customers choose how many (hours, machines…), so describe the unit in the details.

### Flow and billing

- The customer orders it with a quantity and what they need. A prepaid wallet must cover it now (it is charged later).
- Admin → Orders → **One-time services**: *Mark as done* (with a note) charges it: `POST /subscriptions/{id}/charges`
  in CloudBill on the organization's subscription, `external_reference` = `service-order:{id}` (and the same
  `Idempotency-Key`), so it is never charged twice. *Can't do it* cancels it with a reason.
- CloudBill puts it on the next invoice with tax; a prepaid wallet pays it at the next charge cycle.
- The customer can cancel until it is done. `platform:services:sync` retries a charge CloudBill missed.

### API

| | |
|---|---|
| `GET /organizations/{org}/catalog` | `one_time[]`: code, name, description, details, price (of one) |
| `GET …/marketplace/orders` | the organization's orders (waiting, and those of the last 90 days) |
| `POST …/marketplace/orders` | `{ code, quantity?, details? }` |
| `DELETE …/marketplace/orders/{id}` | cancels one not done yet |
