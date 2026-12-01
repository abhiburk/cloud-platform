# Billing screens

Everything shown is read live from CloudBill for the organization's billing account; the platform never computes a
price, tax or balance. Every document CloudBill returns is checked against the account before it is shown (a filter
CloudBill ignored could never show another customer's document), and drafts are never shown.

## Slices

| Slice | Scope |
|---|---|
| **B1 Overview and invoices** ✓ | `/billing` (balance, prepaid charges since the last invoice, what is due, latest invoices), `/billing/invoices` (newest first, Due/Paid/Void, 10 a page), `/billing/invoices/:invoice` (parties, lines, tax per rate, settlement, credit notes, PDF, Pay now) |
| **B2 Payments and wallet history** ✓ | `/billing/payments` (newest first: date, what it paid — an invoice or the wallet —, method, status, refunds), `/billing/wallet` (balance card, every movement with the balance after it). Receipts are CloudBill's emails; a top-up taxed at payment gets a prepayment invoice, listed with the invoices |
| **B3 Payment methods** ✓ | `/billing/payment-methods`: saved cards and UPI AutoPay (brand, last four, expiry or mandate limit; default first), add through CloudBill's hosted setup page (returns here and re-reads the list while the gateway confirms), make default, remove (confirmed). Auto top-up waits until Razorpay recurring debits are verified against a sandbox (CloudBill handoff Q88) |
| **B4 Billing on resource screens** ✓ | "Since your last invoice" on each machine (with its public IPv4 and licence), network and volume, and in list views; dashboard "Spend since your last invoice" with the costliest resources; the overview's running total for pay-later accounts. From CloudBill's `GET /billing-accounts/{id}/unbilled-charges` (added 2026-12-01: the charge-cycle estimate, before tax, per resource), read once a minute |

## API

```
GET  /organizations/{org}/billing/overview                 billing.view
GET  /organizations/{org}/invoices?status=&cursor=         billing.view   (api.v1.invoices.index)
GET  /organizations/{org}/invoices/{invoice}               billing.view   (api.v1.invoices.show)
GET  /organizations/{org}/invoices/{invoice}/pdf[?credit_note=]  billing.view
POST /organizations/{org}/invoices/{invoice}/payment-link  billing.manage (CloudBill hosted pay page; one link per invoice per hour)
GET|POST /organizations/{org}/payment-methods              billing.view | billing.manage (POST {type: card|upi_autopay} → hosted setup link)
DELETE   /organizations/{org}/payment-methods/{payment_method}               billing.manage (revoked in CloudBill)
POST     /organizations/{org}/payment-methods/{payment_method}/make-default  billing.manage
GET  /organizations/{org}/billing/spend                    billing.view   (since the last invoice, per machine / volume / network)
GET  /organizations/{org}/payments?cursor=                 billing.view   (api.v1.payments.index)
GET  /organizations/{org}/wallet-transactions?cursor=      billing.view   (api.v1.wallet-transactions.index)
```

CloudBill (2026-12-01): invoice, credit-note, debit-note and payment lists accept `sort=-id` (newest first).

## Notes

- "Since your last invoice" is CloudBill's prepaid accruals: estimated so far, and how much the wallet has paid of it.
  Postpaid running charges arrive with B4.
- Locally, CloudBill only charges wallets when its scheduler runs (`php artisan schedule:work` in `~/Herd/cloud-bill`).

## Tax on top-ups (India)

GST on services is due when an advance is received, and a wallet top-up is such an advance. CloudBill handles this per
legal entity (`prepaid_tax_point`, ADR-0043): with `top_up` (Jeev's setting), every paid top-up gets a finalised, paid
`prepayment` tax invoice (amount + GST = total), shown in Invoices as "Top-up (tax invoice)", and later usage is not
taxed again. Top-ups paid before the entity was switched (e.g. Globex's first ₹2,000 on 2026-11-30) have none. Open
with a CA (ADR-0043): "receipt voucher" wording (CGST Rule 50) and reversing GST when a wallet balance is refunded.

## Menu

Billing in the sidebar (no tabs: every page is linkable and the sidebar already groups them): Overview, Invoices, Payments,
then by payment model — prepaid: Wallet, Add funds; pay later: Payment methods. Billing details (the organization's
legal name, address and tax ID) sit under Organization; `/billing/details` redirects there.
