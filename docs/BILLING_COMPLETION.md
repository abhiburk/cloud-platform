# Billing completion (plan 2026-12-02)

What the portal still lacks for billing, after B1–B4 (`docs/BILLING_SCREENS.md`) and the customer plan (C1–C5). Each
slice says what CloudBill must add, if anything (additive, read-only where possible; CloudBill's contract stays v1).

| Slice | Scope | CloudBill |
|---|---|---|
| **BC1 Low-balance alert** ✓ | Billing → Wallet: the customer chooses when they hear the wallet is low (default twice the minimum balance; never at or below it). CloudBill's `wallet.balance_low` reaches billing members through Notifications; the top bar turns amber below it | `PATCH …/wallet` with only `low_balance_threshold` accepted with `wallets:write` (freezing and overdraft still need `wallets:adjust`) — done |
| **BC2 Fixed terms** | Billing → Terms: every machine, disk, network and IP on a monthly or yearly term: term start and end, what was paid, renews on, the price of the next term, and "switch to hourly at the end of the term" (today the switch is immediate). A notice 7 days before a term renews, saying whether the wallet covers it | A read of an account's term items (resource, cycle, current period, next renewal amount), e.g. `GET /billing-accounts/{id}/terms`; scheduled cycle changes (`timing: period_end`, exists for subscriptions) |
| **BC3 Invoice detail by resource** ✓ | The invoice page groups lines by project and resource (machine with its IPv4, licence and disks), with period and quantity × rate; CSV download of the lines; invoices filterable by month | `resource` `{type, external_id, name}` on each line of `GET /invoices/{id}` — done (the platform knows the project) |
| **BC4 TDS (India, pay-later businesses)** | On an invoice: "We deducted TDS" (section, amount, certificate later), recorded with CloudBill; the invoice shows what is still due | Exists: `POST /invoices/{id}/tax-withholdings` |
| **BC5 Cost history** | Billing → Costs: the last 12 months by project and by kind (compute, storage, network, licences), from invoices; CSV export | Comes with BC3 |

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
