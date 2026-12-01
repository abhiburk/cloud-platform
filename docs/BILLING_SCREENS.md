# Billing screens

Everything shown is read live from CloudBill for the organization's billing account; the platform never computes a
price, tax or balance. Every document CloudBill returns is checked against the account before it is shown (a filter
CloudBill ignored could never show another customer's document), and drafts are never shown.

## Slices

| Slice | Scope |
|---|---|
| **B1 Overview and invoices** ✓ | `/billing` (balance, prepaid charges since the last invoice, what is due, latest invoices), `/billing/invoices` (newest first, Due/Paid/Void, 25 a page), `/billing/invoices/:invoice` (parties, lines, tax per rate, settlement, credit notes, PDF, Pay now) |
| **B2 Payments and wallet history** ✓ | `/billing/payments` (newest first: date, what it paid — an invoice or the wallet —, method, status, refunds), `/billing/wallet` (balance card, every movement with the balance after it). Receipts are CloudBill's emails; a top-up taxed at payment gets a prepayment invoice, listed with the invoices |
| B3 Payment methods | saved cards / UPI AutoPay: add (hosted setup), default, remove; auto top-up |
| B4 Billing on resource screens | charges so far per machine, volume and network; dashboard spend (needs the `rating:read` scope on the platform's CloudBill key) |

## API

```
GET  /organizations/{org}/billing/overview                 billing.view
GET  /organizations/{org}/invoices?status=&cursor=         billing.view   (api.v1.invoices.index)
GET  /organizations/{org}/invoices/{invoice}               billing.view   (api.v1.invoices.show)
GET  /organizations/{org}/invoices/{invoice}/pdf[?credit_note=]  billing.view
POST /organizations/{org}/invoices/{invoice}/payment-link  billing.manage (CloudBill hosted pay page; one link per invoice per hour)
GET  /organizations/{org}/payments?cursor=                 billing.view   (api.v1.payments.index)
GET  /organizations/{org}/wallet-transactions?cursor=      billing.view   (api.v1.wallet-transactions.index)
```

CloudBill (2026-12-01): invoice, credit-note, debit-note and payment lists accept `sort=-id` (newest first).

## Notes

- "Since your last invoice" is CloudBill's prepaid accruals: estimated so far, and how much the wallet has paid of it.
  Postpaid running charges arrive with B4.
- Locally, CloudBill only charges wallets when its scheduler runs (`php artisan schedule:work` in `~/Herd/cloud-bill`).
