# Customer onboarding journey — sign-up to ready for service

Status: **draft for review** (2026-11-30). Built from CloudBill contract v1.1 §12 and checked against the CloudBill
code (`BillingSetupController`, `BillingSetupRequest`, `ServiceReadiness`, `TaxIdNormalizer`).

**Rule:** the portal never hard-codes what to ask. Every "show / hide / required" below comes from CloudBill at runtime,
so changing a CloudBill setting changes the form without a deploy.

## 1. Where each decision comes from

| Decision | Source (CloudBill) | Read when |
|---|---|---|
| Countries, states, tax ID types, labels, formats, examples | `GET /billing-setup/options` → `countries[]` | form load (cache 1 h) |
| Is a state required for this country? | `countries[].subdivision_required` | country picked |
| Is a tax ID required? (business only) | `countries[].tax_id_required_for_business` | country + type picked |
| Payment models CloudBill supports | `options.payment_models` | form load |
| Seller is set up (default legal entity) | `options.default_legal_entity` | form load; `false` = onboarding closed, admin alert |
| Currencies we sell in | `GET /pricing/currencies` | form load |
| Is KYC required, and for whom? | setting `customers.verification_required` = `none` \| `all` \| `postpaid` \| `business` | form load (via `GET /settings`) |
| Does postpaid need staff approval? | setting `billing_accounts.postpaid_requires_approval` | form load |
| Does postpaid need a saved card / mandate? | setting `billing_accounts.postpaid_requires_payment_method` (ADR-0058) | form load |
| Starting credit limit (self-service postpaid) | setting `billing_accounts.postpaid_default_credit_limit` | shown on the card step |
| Minimum wallet balance to be ready | setting `billing_accounts.ready_minimum_balance` (per currency; default: above zero) | top-up step |
| Smallest top-up | setting `wallet.top_up_minimums` (per currency) | top-up step |
| GST on the top-up and the exact total | the top-up link response: `amount`, `tax`, `total` | confirm-payment screen |
| **What is still missing right now** | `GET /billing-accounts/{id}/readiness` → `reason` + webhook `billing_account.readiness_changed` | after every step |

`GET /settings` needs scope `settings:read` on our integration key (read only; one call, cached). No CloudBill change is
needed for this journey.

Platform-only setting (our admin, not CloudBill): **payment models offered at sign-up**. Default: both. This must be a
subset of CloudBill's `payment_models`.

**Wording:** postpaid is about *when* money is collected, not how often. A postpaid customer can run hourly machines
(usage invoiced at the end of the invoice period) and annual plans (invoiced upfront or in instalments), all charged
to the saved card. Labels: **"Prepaid wallet: top up first, usage comes out of your balance"** and **"Pay later by
invoice: we invoice you and charge your saved card automatically"**. Never "pay monthly".

## 2. The journey

```
Sign up → Verify email → Billing details ──► POST /billing-setups
                                                │
                                   readiness.reason decides the next screen:
             awaiting_verification ─► Verify identity (KYC) ─► POST /customers/{id}/verification
             awaiting_top_up        ─► Add funds ─► top-up link ─► hosted payment ─► "confirming…"
             awaiting_postpaid_approval ─► "We're reviewing your account"
             awaiting_payment_method ─► Save a card / UPI AutoPay ─► hosted setup page ─► "confirming…"
             null (ready)           ─► You're ready
```

The step list on the left shows only the steps that apply to this customer, computed up front from the settings in §1.
After each step the portal asks readiness. **Readiness is the single source of truth:** if the step list and readiness
disagree, readiness wins. Readiness checks in this order, so our steps follow it: account status → verification →
postpaid approval or top-up.

### Step 1 · Sign up (platform only, nothing sent to CloudBill)

| Field | Required | Notes |
|---|---|---|
| Full name | yes | |
| Work email | yes | becomes the login and the default billing email |
| Password | yes | min 12, breached-password check |
| Mobile number | yes for India, optional elsewhere | E.164; needed later for Aadhaar OTP |
| Accept terms | when the operator has published terms / privacy policy | each accepted version stored with time, IP and browser |

Then email verification (link + 6-digit code). Nothing else unlocks until it is done.

### Step 2 · Organization (automatic, not a step)

Decided 2026-11-30: nobody is asked to name an organization. After email verification the portal creates one, named
after the person, with them as owner (unless they arrived through an invitation: they join that one instead). Billing
setup renames it to the legal name (and names the CloudBill billing account the same); a name the customer chose
themselves is kept. The organization layer stays because invoices belong to the company, a team shares it with roles,
ownership can be transferred, and one login can belong to several companies; CloudBill itself only knows the customer.

### Step 3 · Billing details → `POST /billing-setups` (one call, all or nothing)

| UI field | Sent as | Shown when | Required when |
|---|---|---|---|
| Customer type: Business / Individual | `customer.type` | always | always |
| Legal name ("Full name" for individuals) | `customer.legal_name` | always | always |
| Country | `customer.country_code`, `address.country_code` | always | always |
| Address line 1, line 2 | `address.line1`, `line2` | always | line 1 always |
| City | `address.city` | always | always |
| State (dropdown) | `address.subdivision_code` | country has `subdivisions[]` | `subdivision_required` |
| Region (free text) | `address.region` | country has no subdivisions | never |
| PIN / postal code | `address.postal_code` | always | India (our rule: needed on GST invoices); else optional |
| Tax ID type | `tax_id.type` | business, and the country has more than one type | with a tax ID |
| Tax ID (label from `label`, hint from `format`, placeholder `example`) | `tax_id.value` | business (individuals: hidden) | business **and** `tax_id_required_for_business`; otherwise optional ("Add GSTIN to claim input tax credit") |
| Registered name on the tax ID | `tax_id.registered_name` | when it differs from legal name (toggle) | never |
| Send invoices to | `billing_account.billing_email`, `customer.email` | always, prefilled with login email | always |
| Currency | `billing_account.currency` | only if we sell in more than one currency | always (one currency: picked silently; India → INR by default) |
| How you pay: Prepaid wallet / Pay later by invoice | `billing_account.payment_model` | only if more than one model is offered (§1) | always |
| — | `customer.external_id` = organization id, `billing_account.name` = organization name, `legal_entity_id` omitted | hidden | — |

Client-side checks mirror CloudBill's (format from `options`), but **CloudBill's 422 is final**. Its field errors come
prefixed (`address.subdivision_code`, `tax_id.value`, …) and are mapped back onto the same fields. Examples CloudBill
checks: unknown or missing state, tax ID missing when required, tax ID format, **GSTIN state code ≠ address state**.

Idempotency: one `Idempotency-Key` per organization's setup attempt, stored, so a double click or a retry never
creates two customers. Once it succeeds, we store `cloudbill_customer_id` and `cloudbill_billing_account_id` on the
organization. Later edits use the normal customer/address/tax-ID endpoints, not billing-setups.

Currency and customer type are fixed after this step (shown as read-only later, with "contact support to change").

### Step 4 · Verify identity (KYC) — only if it applies

Applies when `verification_required` is:

| Setting | Shown to |
|---|---|
| `none` | nobody (step hidden) |
| `all` | everyone |
| `postpaid` | customers who chose Pay later |
| `business` | business customers |

Methods offered, by customer type and country:

| | India | Elsewhere |
|---|---|---|
| Business | PAN (match against legal name); GSTIN check as a bonus when given | document upload to our provider, later |
| Individual | Aadhaar OTP (mobile from sign-up) or PAN | document upload, later |

We verify with our KYC provider (a **simulated provider** first, like CloudStack) and send **only the result**:
`{"status": "verified" | "pending" | "rejected", "method": "pan", "reference": "<provider ref>"}`. We never send or
store PAN or Aadhaar numbers; CloudBill refuses values that look like them.

| Result | Screen |
|---|---|
| verified | continue |
| pending (manual review) | "We're checking your details". Staff approve or reject it in the admin (Organizations → Identity check waiting for review); CloudBill gets the result and the owner and billing members an email |
| rejected | the provider's note, "Try another method"; readiness shows `verification_rejected` |

KYC comes **before** payment on purpose: CloudBill checks verification first, and we never take money from someone who
can't pass KYC.

### Step 5a · Add funds (prepaid)

- **Minimum shown** = the larger of `wallet.top_up_minimums[currency]` and `ready_minimum_balance[currency]` (when no
  minimum balance is set: the top-up minimum, else ₹1). Amount chips: the minimum, then ₹2,000 / ₹5,000 / ₹10,000, and
  Other.
- "Continue to payment" creates the top-up link (`return_url` = our portal, on the integration's `return_url_hosts`).
  A confirm screen shows CloudBill's `amount` + `tax` = `total` (GST only appears if the seller taxes at top-up), then
  sends the customer to the hosted page.
- On return: a "Confirming your payment…" screen that waits for `billing_account.readiness_changed` (and polls
  readiness every 3 s). **The return itself proves nothing.** CloudBill asks the payment provider before sending the payer
  back, so a paid checkout shows up within seconds. After 20 s: "Your payment isn't confirmed yet" with **Try again**
  (failed or cancelled) and **Keep waiting**, and "if money has left your account, don't pay again". Polling continues;
  when the account becomes ready, the owner and billing members get an email.
- The tax invoice and receipt emails come from CloudBill. We don't send our own.

### Step 5b · Pay later (postpaid)

Launch configuration (CloudBill settings): `postpaid_requires_approval` **off**, `postpaid_requires_payment_method`
**on**, `postpaid_default_credit_limit` e.g. `{"INR": "10000.00"}`. CloudBill approves at once, sets automatic
collection and the starting limit, and readiness says `awaiting_payment_method` until a card is saved.

| Readiness | Screen |
|---|---|
| `awaiting_payment_method` | "Save a card or UPI AutoPay". It explains that each invoice is charged automatically and shows the starting credit limit; a button creates a setup link (`POST /billing-accounts/{id}/payment-methods/setup-links`) and opens CloudBill's hosted page. On return: "Confirming…", waiting for readiness, as for top-ups. |
| `awaiting_postpaid_approval` | only if approval is turned on: "We're reviewing your account", plus "Start now with a prepaid wallet" |
| `postpaid_rejected` | the account's `postpaid.reason`, and offer prepaid |
| ready | "You're ready" with the credit limit, and "Need a higher limit? Contact us" (staff raise it) |

India note shown on the card step: automatic charges above ₹15,000 need the customer's approval each time (RBI);
larger invoices also arrive as a payment link by email.

If the customer later removes their only card, readiness returns to `awaiting_payment_method`. New resources are blocked
and the dashboard banner asks for a card; running resources are left to collection policies.

### Step 6 · Ready for service

Shown when `ready_for_service: true`. Quick actions: create a machine, add an SSH key, invite the team. From now on,
**creating anything checks readiness first** (server side, not only the UI).

## 3. Scenario matrix

| # | Customer | Settings | Steps the customer sees |
|---|---|---|---|
| 1 | India business, prepaid | KYC none | Sign up → Org → Billing (GSTIN required if IN is in `tax_id_required_countries`) → Add funds (+GST if taxed at top-up) → Ready |
| 2 | India individual, prepaid | KYC all | Sign up → Org → Billing (no GSTIN; state required) → KYC (Aadhaar OTP / PAN) → Add funds → Ready |
| 3 | India business, pay later | KYC postpaid, card required | Sign up → Org → Billing → KYC (PAN) → Save card → Ready (limit ₹10,000) |
| 4 | India business, pay later | KYC postpaid, approval **and** card on | Sign up → Org → Billing → KYC → Under review → Save card → Ready |
| 4b | Pay-later customer removes their card | — | readiness `awaiting_payment_method` → banner, new resources blocked |
| 5 | EU business (e.g. DE) | KYC business | Billing shows "VAT number" (format DE…); state field = free-text region if none shipped → KYC (later: documents) → Add funds |
| 6 | US individual | defaults | Billing: state dropdown if shipped, no tax ID → Add funds |
| 7 | Any | `default_legal_entity: false` | "Sign-ups are paused" instead of the billing form; a critical log entry for staff, at most once an hour |
| 8 | Any, returns from payment page but payment fails | — | "Payment didn't go through", try again (readiness still `awaiting_top_up`) |
| 9 | Customer leaves halfway | — | Next login resumes at the step readiness points to; incomplete organizations show a resume banner |
| 10 | Account later suspended | — | readiness `account_suspended` → portal locks create actions, shows the billing banner (slice 6) |

## 4. After onboarding: billing details

**Setup is finished once.** The first time CloudBill says the account is ready, `billing_profiles.onboarded_at` is set
and never cleared. If the wallet later falls below the minimum balance, CloudBill says "not ready" again
(`awaiting_top_up`), but the portal treats that as *add funds*, not setup again:
- the dashboard's Getting started keeps "Set up billing" done, with no "Continue setup" banner;
- `/onboarding` sends the customer to Billing → Add funds;
- the create pages and the API say "your wallet is below the minimum balance";
- the later top-up has the ordinary minimum, not the first top-up's;
- no second "you're ready" email is sent.

Portal → Billing → Billing details reads and corrects, in CloudBill: legal name, invoice email, the invoice address and
the tax ID (`PATCH /customers/{id}`, `PATCH /customers/{id}/addresses/{address}`). A changed tax ID is added as a new
registration, the billing account switched to it and the old one archived, so past invoices keep theirs. Customer
type, country, currency and payment model are fixed ("contact support"). Owners and billing members edit; admins see.

**Balance** (`GET …/billing/balance`, from CloudBill's `/credit` and `/wallet`, read live): the dashboard card and a
top-bar chip show the prepaid wallet balance (pay later: credit used of the limit). Its level compares CloudBill's
figures with CloudBill's thresholds: critical at or below `ready_minimum_balance` (or over the credit limit), low below
the wallet's low-balance threshold (else twice that minimum) or with under a fifth of the credit left. Billing → Add
funds tops up after onboarding: the minimum is `wallet.top_up_minimums` only, CloudBill returns the payer to
`/billing/add-funds?returned=top-up`, and the page waits for CloudBill's balance to change (20 s, then Try again / Keep
waiting). Shown to members with billing access.

## 5. Emails the platform sends

CloudBill sends payments, receipts and invoices. The platform sends: invitation; identity check approved or rejected
(after manual review); account ready for service; pay later not approved. Each goes to the members whose role covers
billing, once per change.

## 6. Platform data we keep

`users`, `organizations` (`onboarding_status`, `cloudbill_customer_id`, `cloudbill_billing_account_id`,
`setup_idempotency_key`), `organization_members`, `kyc_checks` (provider, method, status, provider reference, never the
ID number), `readiness_snapshots` (last reason + version, updated from the webhook; ignore older versions).

## 7. Decisions (defaults taken; change any)

1. Sign-up offers **both**: Prepaid wallet, and Pay later by invoice (card-backed, no staff step, starting limit ₹10,000).
   Higher limits and bank-transfer invoicing go through staff.
2. KYC for launch: `postpaid` (pay-later customers verify; prepaid money is already collected).
3. Mobile number: required for India only.
4. PIN code: required for India.
5. KYC provider: simulated for now; pick a real one later (e.g. Digio, IDfy, Signzy, HyperVerge).
6. Razorpay recurring charge of saved cards is unverified (CloudBill open item); verify before launching pay-later in India.
