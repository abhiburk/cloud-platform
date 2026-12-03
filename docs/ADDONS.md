# Add-ons and services

Products the cloud doesn't provide, sold through the Marketplace. Three kinds, built in order:

1. **Machine add-ons**: tied to one machine (managed backup, a cPanel licence, monitoring, managed OS). Built.
2. **Account services**: not tied to a resource (support plans, managed services). Next.
3. **One-time services**: setup, migration, hours of help. After that.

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
