# Cloud Platform — Slice 0 design pack

Status: **draft for approval** (2026-11-30). Nothing is built until this is approved.

## 1. What we are building

A customer portal and operator back office for one cloud operator (Jeev Cloud). Customers sign up, set up billing,
create virtual machines, volumes and public IPs, see usage, invoices and their wallet, and pay. The operator's team
runs everything from an admin panel.

**Billing is CloudBill's job.** The platform never computes prices, taxes, invoices or balances itself. It calls the
CloudBill API (contract v1.1) and reacts to CloudBill webhooks. See `~/Herd/cloud-bill/docs/CLOUD_PLATFORM_HANDOFF.md`.

Decisions taken:

| Question | Decision |
|---|---|
| Who runs it | One operator. No white-label now; nothing in the design blocks adding it later. |
| Teams | Yes. An organization has members with roles: owner, admin, billing, member. |
| Infrastructure | A **simulated CloudStack** first, behind a provider interface. The real CloudStack adapter comes later. |
| Repo | `github.com/abhiburk/cloud-platform`, local `~/Herd/cloud-platform`, URL `cloud-platform.test`. |
| How we build | Vertical slices: each slice ships API/controllers, portal screens, CloudBill calls and tests together. |

## 2. Stack

- **Backend:** Laravel 13, PHP 8.4, PostgreSQL, Redis, Horizon (queues), Pest, PHPStan, Pint. Herd + DBngin locally.
- **Portal:** a single-page app in `frontend/` (decided 2026-11-30, replacing Inertia): Vue 3 + TypeScript + Vite,
  Vue Router, Pinia, TanStack Query, Tailwind 4 and **shadcn-vue**. Laravel serves the built app from `public/app`
  (catch-all web route); in development the Vite server forwards `/api`, `/auth` and `/sanctum` to Herd. Same domain,
  so the app authenticates with Sanctum's session cookie (+ XSRF token): no tokens in the browser.
- **API:** REST under `/api/v1` for everything the portal shows, so the later customer API, Terraform and a mobile app use
  the same endpoints. Sign-in, sign-up, email verification, password reset, two-step sign-in (TOTP) and passkeys are
  Fortify, headless, under `/auth`. Icons: Lucide.
- **Route names (decided 2026-12-01):** every resource follows Laravel's resource routes, in the API and in the
  portal alike: plural path, singular parameter. API: `GET /virtual-machines` (index), `POST /virtual-machines` (store),
  `GET /virtual-machines/{virtual_machine}` (show), `PATCH …/{virtual_machine}` (update), `DELETE …/{virtual_machine}`
  (destroy), named `api.v1.virtual-machines.index|store|show|update|destroy`; actions on one record are
  `POST /virtual-machines/{virtual_machine}/<action>` (start, stop, attach…). Portal: `/virtual-machines`,
  `/virtual-machines/create`, `/virtual-machines/:virtualMachine` (`/…/edit` when there is one), named
  `virtual-machines.index|create|show`. Pages that are not a resource (onboarding, billing → add funds) keep plain names.
- **Admin:** Filament 5 at `/admin` (same as CloudBill), separate `staff` guard, MFA required.
- **Customer API tokens** (Sanctum personal access tokens, for scripts and Terraform): a later slice, same endpoints.
- **CloudBill client:** one `CloudBill` module with a typed HTTP client (idempotency keys, retries, error mapping), a
  webhook receiver (signature check, store-then-process, idempotent by event id) and a fake for tests.

## 3. Modules (modular monolith, like CloudBill)

| Module | Owns |
|---|---|
| Identity | users, sign-up, login, email verification, MFA (TOTP), password reset, sessions |
| Organizations | organizations, members, roles and permissions, invitations, audit log |
| Billing | CloudBill client, webhook intake, billing profile link, readiness gate, wallet/invoice views |
| Catalog | read-through cache of CloudBill services, offerings and prices; sizes, images and regions shown to customers |
| Compute | virtual machines, SSH keys, images |
| Storage | volumes, snapshots |
| Network | public IPs (firewalls later) |
| Infrastructure | `CloudProvider` interface, `SimulatedCloudStack` provider, provisioning jobs and state sync |
| Metering | collects usage from the provider and sends it to CloudBill (`usage-batches`), resource lifecycle events |
| Enforcement | runs CloudBill directives (suspend, resume, terminate) and acknowledges them |
| Support | tickets (later slice) |

Rules: modules talk through application services and contracts; only `Billing` calls CloudBill; only `Infrastructure`
talks to the cloud provider.

## 4. Data model and CloudBill mapping

| Platform | CloudBill | How |
|---|---|---|
| Organization | Customer | `POST /billing-setups`, `external_id` = organization id |
| Organization's billing profile | Billing account (the default one) | created by the same billing setup; prepaid or postpaid |
| Project (grouping inside an organization) | — | platform only; all projects bill to the organization's account in v1 |
| Virtual machine | Resource `compute.instance` | `POST /resources`, lifecycle via `POST /resource-events` |
| Volume | Resource `storage.volume` | same |
| Public IP | Resource `network.public_ip` | same |
| Snapshot | Resource `storage.snapshot` | same |
| Size / plan | Service offering | read from `GET /catalog/...`, priced with `GET /pricing/...` |
| Usage (CPU hours, GB-hours, bandwidth) | Usage events | `POST /usage-batches`, deterministic `event_id` |
| KYC result | Customer verification | `POST /customers/{id}/verification` (result only, never document numbers) |

Every table has UUID keys and `timestamptz`. CloudBill ids are stored as plain columns (`cloudbill_customer_id`, …);
amounts shown in the portal come from CloudBill as decimal strings and are never recalculated.

**Ready-for-service gate:** an organization can create resources only while CloudBill readiness is
`ready_for_service` (webhook `billing_account.readiness_changed`, with polling as a fallback).
Enforced on the server by the `billing.ready` route middleware (`EnsureReadyForService`): every endpoint that creates a
billable resource carries it. Not ready locally → CloudBill is asked once; still not ready, or CloudBill unreachable →
`409 {"code":"billing_not_ready","reason":…}`.

## 5. Simulated CloudStack

`Infrastructure\Providers\SimulatedCloudStack` implements the same `CloudProvider` interface the real adapter will.
It keeps its own tables (zones, templates, service offerings, instances, volumes, IPs) and moves resources through
real CloudStack states (`Starting → Running → Stopping → Stopped → Destroyed`) with queued jobs and short delays, so
the portal sees async jobs, progress and failures. It can be told to fail a job, so error screens get tested. It also
produces usage records the way CloudStack's usage server does, so metering is real code from day one.

## 6. Roles

| Permission area | Owner | Admin | Billing | Member |
|---|---|---|---|---|
| Resources (create, change, delete) | ✓ | ✓ | – | ✓ |
| View resources | ✓ | ✓ | ✓ | ✓ |
| Billing: invoices, wallet, pay, payment methods | ✓ | ✓ | ✓ | – |
| Billing details and KYC | ✓ | – | ✓ | – |
| Members and roles | ✓ | ✓ | – | – |
| Delete organization, transfer ownership | ✓ | – | – | – |

## 7. Screens (portal)

1. **Auth:** sign in, sign up, verify email, MFA challenge, forgot / reset password, accept invitation.
2. **Onboarding** (one guided flow): organization → billing details (form built from CloudBill
   `billing-setup/options`) → KYC → add funds (prepaid top-up link) or wait for approval (postpaid) → ready.
3. **Dashboard:** running resources, current balance or amount due, this month's spend so far, alerts (low balance,
   overdue, suspended), recent activity, quick actions.
4. **Compute:** VM list, create-VM wizard (region, image, size with live prices, SSH key, volumes, IP, review with
   monthly and hourly price), VM detail (overview, console, metrics, networking, volumes, snapshots, activity), SSH
   keys, images.
5. **Storage:** volumes, snapshots. **Network:** public IPs.
6. **Billing:** overview (balance, unbilled usage, next invoice), invoices (list, detail, PDF, pay now), payments and
   receipts, wallet and top-up, payment methods, billing details.
7. **Organization:** members and roles, invitations, audit log, settings. **Account:** profile, password, MFA.
8. **Support** (later slice).

Admin panel (Filament): organizations, users, resources, provider status, CloudBill sync status, enforcement actions,
webhook inbox.

## 8. UI direction and themes

Chosen (2026-11-30): **B's cards and colours** (teal, soft tiles) with **C's collapsible left icon rail** in place of
B's top menu, and **C's fonts** (IBM Plex Sans + IBM Plex Mono for numbers, ids and IPs). Built from shadcn-vue.

**Section header pattern** (every card): bold title, one-line hint underneath, and a summary chip or action on the
right (e.g. "✓ Mumbai 1", "2 pending"). No step numbers, no timeline rail (saves space), never labels on the card
border.

**Themes are a product feature, planned now, built later.** Everything visual comes from a theme, never hard-coded:

- A **theme collection** ships with the platform: *Workspace* (the chosen one, default), *Console* (A) and
  *Control room* (C) to start. The operator picks one in the admin panel and it applies across the whole portal.
- A theme sets **design tokens** (colours, radius, density, fonts: sans and mono, each changeable in theme settings)
  and **layouts**: shell (left rail, sidebar, or top menu) and auth screens (split hero, centred card, …).
- The operator can override tokens (brand colour, logo, fonts) on top of the chosen theme.

**Branding is separate from the theme** (decided 2026-11-30): the theme is the look; branding is the operator's words
(product name, logo, favicon, the sign-in panel's headline, pitch, highlights and footer line, support contacts, company
name and address), edited in admin → Portal → Branding and served by `GET /api/v1/site`. So one theme serves an Indian
or a European operator without code changes.

**Legal documents** (admin → Portal → Legal documents): terms, privacy policy, acceptable use, refund and data
processing, each versioned, written in the admin (sanitised HTML) or linked to a page hosted elsewhere. A published
version never changes; it takes effect at its date. The portal shows them at `/legal/{slug}`; the sign-up box lists the
terms and privacy policy in force (no box until they are published) and records each accepted version
(`legal_acceptances`: when, IP, browser). A version marked "existing users must accept" asks signed-in users to accept
it before going on.

What this means for slice 1: shadcn-vue components read CSS variables only; the shell and auth pages are layout
components picked by name; the active theme is a setting the portal reads at boot. The theme picker in the admin panel
comes in a later slice; until then the default theme is fixed in config.

## 9. Slices

0. This pack, plus the chosen UI direction. ← now
1. **Foundation:** skeleton, auth (sign-up, login, verify, MFA, reset), portal shell (sidebar, top bar, ⌘K,
   theme), admin shell, CloudBill client + health check, simulated provider skeleton.
2. **Customer journey:** organization, members and invitations, onboarding flow with CloudBill billing setup, KYC,
   first top-up or postpaid approval, ready-for-service gate.
3. **Service creation:** catalog and prices, create-VM wizard, provisioning on the simulated CloudStack, VM detail and
   lifecycle, volumes, IPs, resource registration in CloudBill.
4. **Usage and billing:** metering to CloudBill, billing overview, invoices and PDFs, wallet.
5. **Payments:** pay now, top-ups, saved cards, receipts and refunds.
6. **Collections:** executing directives, in-portal warnings, suspended-state screens.
7. **Then:** support, customer API tokens, real CloudStack adapter, licence management, deployment.

Each slice: plan → build → tests → you review the screens → commit → push when you say.
