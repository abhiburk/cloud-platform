# Billing completion (plan 2026-12-02)

What the portal still lacks for billing, after B1–B4 (`docs/BILLING_SCREENS.md`) and the customer plan (C1–C5). Each
slice says what CloudBill must add, if anything (additive, read-only where possible; CloudBill's contract stays v1).

| Slice | Scope | CloudBill |
|---|---|---|
| **BC1 Low-balance alert** ✓ | Billing → Wallet: the customer chooses when they hear the wallet is low (default twice the minimum balance; never at or below it). CloudBill's `wallet.balance_low` reaches billing members through Notifications; the top bar turns amber below it | `PATCH …/wallet` with only `low_balance_threshold` accepted with `wallets:write` (freezing and overdraft still need `wallets:adjust`) — done |
| **BC2 Fixed terms** ✓ | Billing → Terms: every machine, disk, network and IP on a monthly or yearly term: term start and end, what was paid, renews on, the price of the next term, and "switch to hourly at the end of the term" (today the switch is immediate). A notice 7 days before a term renews, saying whether the wallet covers it | `GET /billing-accounts/{id}/terms` — done; the switch at term end is scheduled by the platform |
| **BC3 Invoice detail by resource** ✓ | The invoice page groups lines by project and resource (machine with its IPv4, licence and disks), with period and quantity × rate; CSV download of the lines; invoices filterable by month | `resource` `{type, external_id, name}` on each line of `GET /invoices/{id}` — done (the platform knows the project) |
| **BC4 TDS (India, pay-later businesses)** ✓ | On an invoice: "We deducted TDS" (section, amount, certificate later), recorded with CloudBill; the invoice shows what is still due | Exists: `POST /invoices/{id}/tax-withholdings` |
| **BC5 Cost history** ✓ | Billing → Costs: the last 12 months by project and by kind (compute, storage, network, licences), from invoices; CSV export | Comes with BC3 |

Later, when ready: auto top-up (needs Razorpay recurring debits verified, CloudBill Q88); a monthly budget alert per
organization or project (platform-side, from spend).

## BC1 as built

- `PUT /organizations/{org}/billing/low-balance-alert {amount|null}` (`billing.manage`; prepaid only; more than the
  minimum balance) → CloudBill `PATCH /billing-accounts/{id}/wallet {low_balance_threshold}`. The balance answer carries
  `low_balance_threshold` (effective) and `low_balance_threshold_custom`.
- Wallet page: the "Low balance alert" card (amount, Save, Use default), linking to Notifications for who hears it.

## BC3 as built

- CloudBill (`GET /invoices/{id}`, detailed form only): each line's `resource` from the resource-bound item it bills
  (`ResourceLifecycle::ownersOfItems`), or `null`; not in lists, webhooks or the hashed content (docs/INVOICING.md §8).
- Portal invoice JSON: each line's `part` (machine, public_ipv4, licence, volume, network) and `group`, and `groups`: per
  resource (a machine with its IPv4 and licence, a volume, a network) its kind, the portal's own name (CloudBill's for a
  resource the portal no longer has), project, amount and total; "other" (top-ups, adjustments) last. Sorted by project,
  then the costliest first.
- Invoice page: Charges "By resource" (default; machines and networks link to their pages) or "All lines"; CSV of the
  lines (project, resource, kind, part, description, period, quantity, rate, amount, discount, tax, total, currency — as
  written, never recomputed). Tax IDs read "GSTIN 27…"; an invoice without a period (a top-up) has no leading dash.

## BC2 as built

- CloudBill: `GET /billing-accounts/{id}/terms` (`SubscriptionBilling::terms`): items billed in advance at a recurring
  price with their resource, cycle, period, charge, renewal and next price; soonest first (docs/SUBSCRIPTIONS.md).
- Portal: `GET /organizations/{org}/billing/terms` (`Terms`): by resource (a machine's instance, IPv4 and licence as one),
  the portal's names and projects, and any scheduled switch. Billing → **Renewals** (`/billing/renewals`): what renews in
  the next 30 days and whether the wallet covers it; per resource the term, renewal date and next price.
- **Switch at the end of the term** (machines): `POST /virtual-machines/{id}/billing {billing_cycle, timing: now|term_end}`,
  `DELETE …/billing-switch`. Stored on the machine (`billing_switch_to`, `billing_switch_at` = renewal − 15 minutes) and made
  by `platform:machines:billing-switches` (every five minutes; a failure is retried). The machine's Billing tab and its
  Change billing dialog offer "When this term ends" or "Now"; term machines show each part's next-term price from CloudBill.
- **Reminders**: `platform:billing:renewal-reminders` (daily 04:30): one message per organization to billing members
  about terms renewing within 7 days, once per term and period (`term_reminders`), warning when the wallet is short.
- Not yet: the boot disk (a volume) keeps its own term when its machine switches to hourly; volumes and networks can't
  switch at term end yet.

## BC4 as built

- `POST /organizations/{org}/invoices/{invoice}/tax-withholdings {amount, section?, deducted_on?, note?}` (`billing.manage`):
  an open invoice of this account, never more than is due → CloudBill `POST /invoices/{id}/tax-withholdings` (ADR-0051),
  which counts it toward the invoice. `POST /organizations/{org}/tax-withholdings/{id}/certificate {certificate_number,
  received_on}` for the Form 16A. The invoice answer carries `tax_withholdings` and `tds_available` (India, business, open,
  something due). Reversing (the tax was never deposited) stays with staff in CloudBill.
- Invoice page: "Tax deducted at source (TDS)" — Record TDS (suggested 2 % of the amount before GST, section 194J; the
  customer's rate decides), the recorded amounts with their status, and Add Form 16A.

## BC5 as built

- `GET /organizations/{org}/billing/costs` (`CostHistory`, `billing.view`): the last 12 months in the billing account's
  time zone, before tax and after discounts, by kind (compute = the machine itself, storage = volumes and boot disks,
  network = networks and IPv4, licences, other) and by project, from invoices and usage statements (never prepayment
  invoices: a top-up only funds the wallet). Each finalised invoice is read once (cached a day by id and version). The
  current month is CloudBill's estimate since the last invoice (`estimate: true`).
- Billing → **Costs** (`/billing/costs`): a stacked bar per month with a legend above, a tooltip per month and the
  current month faded and starred; the month picked, by project; a table of every figure; CSV. Colours: the theme's
  `--series-1…4` and `--series-other` (the dataviz reference palette, validated for colour-blind and normal vision in
  light and dark; three light hues are below 3:1 contrast, so every figure is also in the table).

## BC6a as built — Subscriptions

- `GET /organizations/{org}/subscriptions` (`Subscriptions`, `billing.view`): everything billed now, in one list — each
  machine (size, public IPv4, licence), volume (boot or data disk) and network the portal registered with CloudBill and
  has not ended (`billed_at` set, `billing_ended_at` empty), plus anything else CloudBill bills on a term (kind `other`:
  plans from BC6b, or a resource the portal no longer has). Each with how it is billed (hourly, monthly, yearly), its
  current term and renewal (CloudBill's terms) and what it has run up since the last invoice (CloudBill's estimate).
  No CloudBill change.
- Billing → **Subscriptions** (`/billing/subscriptions`) replaces Renewals: the 30-day renewal total and wallet warning,
  filters (all, renewing soon, hourly, monthly, yearly; kind; project), each row with its term or charges so far, and
  "Hourly at term end" / "Keep renewing" for machines. `/billing/renewals` and the renewal reminders open
  `?show=renewing`.
