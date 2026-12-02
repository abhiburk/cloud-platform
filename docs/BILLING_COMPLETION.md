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
- Volumes and networks change billing too (`POST /volumes|networks/{id}/billing {billing_cycle, paid_monthly?, timing}`,
  `DELETE …/billing-switch`; `ResourceBilling`): now, or when the term ends (made by their sync). A machine's boot disk
  follows every billing change of its machine and can't be changed on its own. Billing → Subscriptions offers "Hourly at
  term end" for them as for machines; the volume menu and the network page have "Change billing".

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

## BC6b as built — Yearly, paid monthly (commitments)

- **What customers get:** besides hourly, monthly and yearly paid upfront, yearly billing *paid monthly*: the yearly
  price in 12 monthly instalments, a one-year commitment (CloudBill fixed-term commitments, ADR-0059 there). Offered on
  create machine, volume and network (the "Pay upfront / Pay monthly" choice under Yearly) and in a machine's Change
  billing. A machine's yearly parts (instance, licence) are committed; a part priced only monthly (an IPv4 without a
  yearly price) stays monthly. Its boot disk, ordered volumes and new default network follow the machine.
- **Charged now:** the first instalments (plus a month of any monthly part); that is what a prepaid wallet must cover
  (`Ordering::checkPaidMonthly`, from CloudBill's quote). Estimates return `instalments {first, total, count, now}`.
- **During the year:** a bigger size applies now and CloudBill adds the difference to the remaining instalments; a
  smaller one follows staff's rule (keep the instalments, lower them, or only at the year's end — refused now). Changing
  billing waits for the year's end ("When this term ends"; the portal's switch 15 minutes before the end works because
  every instalment is then invoiced). Deleting a resource ends its year early: CloudBill bills the early-termination
  fee; the destroy dialog shows it (`early_termination_fee_now` from the terms).
- **Configured in CloudBill, not the portal:** staff create the commitment in CloudBill's admin (Catalog & pricing →
  *Instalment schedules*, then *Commitments*: offering, its annual price, collected in instalments, the downgrade rule
  and what leaving early costs) and activate it. The portal offers "Pay monthly" for exactly the yearly offerings
  that have an active one-year instalment commitment, with its rules (`Commitments`, CloudBill's list cached 10
  minutes; the catalog and estimates carry `paid_monthly` rules per size, network type and disk). To change the rules,
  staff archive it and create a new one; existing commitments keep theirs. All billing configuration stays in CloudBill.
- **Shown:** machine Billing tab (month n of 12, next instalment, what leaving now costs), Subscriptions (the label and
  the same line), the machines list label.
- Resizing a machine paid monthly: `GET /virtual-machines/{id}/resize-preview?size_id=` asks CloudBill's change preview
  (nothing changes) and the resize dialog shows the monthly instalment and the year's total before and after. Under
  "only when the year ends" a smaller size is scheduled instead (`POST …/resize {timing: term_end}`, `DELETE
  …/scheduled-resize`): half an hour before the year ends — every instalment invoiced, so CloudBill allows it —
  `platform:machines:billing-switches` stops the machine, resizes it and starts it again, a step a run; the renewal
  then commits at the smaller price. A machine that can't be resized then keeps its size and the requester is told.

## Subscriptions, design A (2026-12-02)

- Filters: Active (default), Renewing soon, Hourly, Monthly, Yearly, **Ended** (what stopped being billed, most recent
  first; `ended_at`), plus search; ten rows a page. One compact row per service — billing badge, next charge (the next
  instalment, a renewal, "Hourly from …" when switching, or "charged as it runs"), spend since the last invoice — and
  the rest opens under it: what it is, this term or year, what leaving now costs, **Renews automatically** (a switch:
  off = used until the term or year ends, then billed hourly so the next one is never charged; a tooltip says so) and
  a link to the resource. Boot disks are billed like their machine.
- Billing documents name their kind in the invoice list and page: "Top-up · tax invoice", "Usage statement · not a tax
  invoice" (prepaid usage, STM series, from the monthly billing run), "Instalment", "Invoice".
- Billing → Invoices has two lists: **Tax invoices** (top-ups, invoices, instalments of postpaid accounts) and **Usage
  statements** (prepaid usage; not tax invoices) — `GET …/invoices?type=tax|statements`, CloudBill's `kind` filter.
- Subscriptions are filtered and paged in the browser: the list is built from the portal's resources plus CloudBill's
  terms and estimate, which come whole either way. shortcut: fine to a few hundred services per organization; past that,
  page on the server (and ask CloudBill for terms per page).
- Search: Invoices by part of the number, Payments by part of the reference or the exact amount — CloudBill's `q`
  on `/invoices` and `/payments` (the portal passes it through, after typing pauses).
- **Monthly budget** (Billing → Costs, "Monthly budget"): CloudBill keeps it (`GET|PUT …/billing/budget` → CloudBill
  `/billing-accounts/{id}/budget`) and raises `billing_account.budget_threshold_reached` at 50/80/100 % (as chosen), once
  a month each; billing members get "You've used 80 % of your monthly budget" in the inbox and by email. It only warns.
- `php artisan platform:cloudbill:webhooks` subscribes the portal's CloudBill webhook endpoint to every event it handles
  (`BillingAlerts::EVENTS`); run it after a deploy that handles a new event. Locally CloudBill delivers webhooks only
  while its queue workers run (Horizon, or `queue:work --queue=outbox` and `--queue=webhooks`).
