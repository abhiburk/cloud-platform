# Customer and account — plan (approved 2026-12-01; C1–C5 built)

Goal: finish everything a customer and their people need around their account before more infrastructure. Billing
completion (subscriptions, richer invoice pages, …) follows as its own plan.

Words used here: a **user** is a person who signs in; an **organization** is the customer (CloudBill's customer, with one
billing account); a **project** groups an organization's resources (new, §7).

## 1. Time zones (how it works today, and the change)

- Today: everything is stored as `timestamptz`, the app runs in UTC, the API returns UTC (`…Z`). The portal formats
  dates in the **browser's** time zone. Correct, but not a choice the user makes, and different on every device.
- Change: a **time zone per user** (profile setting), proposed from the browser at sign-up, editable. All portal dates
  go through one helper using it. The API stays UTC (scripts and Terraform expect that).
- **Billing dates are not the user's**: invoice dates, billing periods and "billed since" follow the **billing
  account's** time zone (CloudBill: the seller's, e.g. Asia/Kolkata), as on the invoice PDF, and are labelled so.
- Also per user: date format (e.g. 01 Dec 2026 / Dec 1, 2026) taken from the language setting later; not now.

## 2. A customer number

- CloudBill numbers customers (`CUS-000001`) and billing accounts (`BA-000001`) — but only once billing is set up, and
  per CloudBill tenant.
- Proposal: the organization gets its own **account number** at creation (e.g. `JC-482913`: an operator prefix from
  Branding + 6 random digits, unique, never reused), shown in the organization menu, Billing profile, emails and support
  forms. It is also sent to CloudBill as the customer's reference, so CloudBill's records and invoices carry it.
- Users get no public number (their email identifies them); staff see internal ids.

## 3. Profile (user)

Already: name, sign-in email (re-verified), password, theme, two-step sign-in.

Add:
- **Profile photo** (optional): upload (JPEG/PNG/WebP, ≤ 2 MB, cropped square, stored resized to 256 px), remove;
  initials otherwise. Shown in the user menu, Team and activity logs.
- **Time zone** (§1).
- **Mobile number** (exists from sign-up; editable, with country code).
- **Passkeys**: list, add (WebAuthn), rename, remove — the server side exists.
- **Sessions and devices**: where you are signed in (browser, approximate location from IP, last active), sign out of
  one or all others.
- **Delete my account** (§6).

## 4. Notification preferences

Two kinds of messages:
- **Sent by CloudBill** (billing): invoices, receipts, payment failures, low or empty wallet. They go to the billing
  contacts of the organization (exists in Billing profile). Preferences there: which contacts get invoices / payment
  notices.
- **Sent by the platform**:

| Category | Examples | Email | In portal | Can be turned off |
|---|---|---|---|---|
| Security | new sign-in, password or email changed, two-step changed | ✓ | ✓ | no |
| Resources | machine failed to create, disk grown, network deleted | ✓ | ✓ | yes |
| Billing alerts | wallet low, about to stop (from CloudBill webhooks) | ✓ | ✓ | email only to billing roles |
| Team | invited, role changed, someone joined | ✓ | ✓ | yes |
| Product news | new regions, features | opt-in | – | yes |

- Per user × organization, set on the profile ("Notifications"). An **in-portal inbox** (bell in the top bar) with
  unread count; emails link back to it.

## 5. API tokens and API docs (for customers)

- **Tokens** (Sanctum personal access tokens): per user **and** organization, name, abilities (read only /
  resources / billing), optional expiry, last used, shown once at creation; revoke. Owners/admins can see and revoke
  all tokens of their organization. A token never exceeds its user's role.
- **The same API the portal uses** (`/api/v1/organizations/{org}/…`), with Bearer auth instead of the cookie; rate
  limited per token.
- **Customer API docs** at `/docs/api` (OpenAPI generated from the code, as in CloudBill): only customer endpoints, with
  examples, authentication and error formats; a "Developers" page in the portal links to it and to the tokens.

## 6. Leaving: delete a user, close an organization

- **Delete my account** (user): leaves every organization, removes sessions and tokens, anonymises activity entries.
  Refused while the user is the only owner of an organization (transfer ownership or close it first).
- **Close an organization** (owner only, typed confirmation): requires no resources left (machines, volumes,
  networks, public IPs) and nothing due. Then: CloudBill billing account closed (`POST /billing-accounts/{id}/close`), a
  prepaid balance refunded to where it came from (`/wallet/final-refund`, needs staff approval if the tenant asks for
  it), members removed. Records stay for the legal retention period (invoices); the organization is marked closed and
  can't be used again. A 7-day grace period to cancel, by email link.

## 7. Projects (CloudStack-style)

CloudStack projects group resources inside an account, with their own members and limits. Here:
- An organization has **projects**; one, **"Default"**, is made with the organization and can be renamed, never
  deleted while it is the last one.
- **Every resource belongs to one project**: machines, volumes, networks, public IPs, SSH keys (keys can be shared by
  all projects of the organization — a choice when adding). Lists and create pages work in the **current project**,
  chosen in a project switcher next to the organization switcher (remembered per user); "All projects" view for
  owners/admins.
- **Project details**: name, description, **icon** (choice of icons and colours, or an uploaded image), created by.
- **Members**: version 1 — all members of the organization see all projects, with their organization role. Version 2 —
  project members and roles (CloudStack's project admin/member), for agencies and larger teams.
- **Limits**: the organization's limits stay; optional per-project caps later.
- **Billing**: one billing account per organization (one invoice). Each resource is registered in CloudBill with its
  project in the resource metadata, so spend can be shown **per project** (dashboard, billing overview, a project page)
  from the existing per-resource spend. Separate invoices per project (a billing account per project) — later, if asked.
- **Move a resource** to another project (same organization): a later step; networks and their machines move together.
- Existing resources go to each organization's Default project.

## 8. Slices (proposed order)

| Slice | Scope |
|---|---|
| C1 Profile ✓ | account number, time zone (+ one date helper), profile photo, mobile, sessions and devices, passkeys |
| C2 Projects ✓ | projects (default one, icons), switcher, every resource in a project, project page with its resources and spend |
| C3 Notifications ✓ | C3a preferences, in-portal inbox, the platform's emails by category; C3b billing contacts |
| C4 API ✓ | tokens (abilities, expiry, revoke), Bearer auth on the API, customer API docs, Developers page |
| C5 Leaving ✓ | delete my account, close organization (resources, dues, CloudBill close, final refund, grace period) |

Then the billing completion plan (subscriptions / fixed terms, invoice page, statements, …).

## 9. Decisions (2026-12-01)

1. Our own account number, `<prefix>-<6 random digits>` (prefix in Branding).
2. Projects next (C2).
3. Closing an organization: the wallet refund always goes through staff.
4. Profile photo: upload only (no Gravatar: it would send a hash of the email to a third party).

## 10. C1 as built

- **Account number**: `organizations.account_number`, `AccountNumbers` (Branding prefix `account_number_prefix`, default
  `AC`; Jeev's set to `JC` locally — the four earlier test organizations kept their `AC-…` numbers, as numbers never
  change). Shown in the organization menu and Billing profile; put on the CloudBill customer as
  `metadata.account_number` after billing setup (`BillingSetup::recordAccountNumber`, best effort).
- **Time zone**: `users.timezone` (null = the browser's), proposed from the browser at sign-up. The portal formats every
  date through `frontend/src/lib/dates.ts`; invoices carry the billing account's time zone (`timezone`, from CloudBill,
  cached a day): periods and dates show in it, calendar dates never shift.
- **Profile**: `PATCH /api/v1/me` (time zone, country, mobile); photo `POST|DELETE /api/v1/me/avatar` (re-encoded to a
  256 px WebP square, public disk); `GET /api/v1/me/sessions`, `DELETE /api/v1/me/sessions/{id|others}` (hashed ids;
  "others" also rotates the remember token); `GET /api/v1/me/passkeys`.
- **Passkeys**: add (after a password confirmation), remove, list; "Sign in with a passkey" on the sign-in page — the
  browser's native WebAuthn JSON helpers, no library. Checked in Chrome with a virtual authenticator.


## 11. C2 as built

- **Projects** (`projects`): name (unique per organization, any case), description, an optional purpose (production,
  staging, development, testing, client work, personal), icon and colour from fixed lists,
  or an uploaded image (128 px WebP); one default project per organization (made with it, backfilled), never deleted;
  others deleted only when empty (owners/admins). API: `apiResource('projects')`, `POST|DELETE /projects/{project}/icon`,
  `PUT /current-project {project_id|null}`; managing resources lets a member create and edit projects.
- **Current project** per member (`organization_members.current_project_id`, null = all projects): the project picker,
  first in the top bar's breadcrumb (as Google Cloud and Vercel do; on phones the bar holds only it and the wallet;
  search lives at the top of the menu), sets it; lists show it (with the project's name on each row under "All projects"); new resources
  go into it, and **under "All projects" into the default project** — each create page's summary names it (the reason in a
  tooltip), and
  its networks and machines are that project's (the API also takes `project_id`; without either: the default project).
- **Resources**: `project_id` on machines, volumes and networks (existing ones in the default project). Names are
  unique within a project. A machine uses its project's networks; each project gets its own `default-<region>` network,
  and its private ranges need only avoid its own networks. Volumes attach only to machines of their project; boot disks
  and volumes ordered with a machine are in its project. Lists take `?project_id=`.
- **Billing**: each resource is registered in CloudBill with `project_id` and `project` in its metadata; spend since the
  last invoice is given per project (`/billing/spend` → `projects`, and `project_id` on each resource), shown on the
  Projects page and each project's page.
- **Pages**: Projects (cards: icon, description, counts, spend, current or "Switch"), New project, a project page (counts that
  open the lists in that project, spend and the costliest resources, settings, delete).
- SSH keys are the whole organization's or one project's ("Use in" when adding; the keys list and the machine form
  show those a project can use). Moving between projects: a network moves with everything on it (its
  machines and their disks, as a project's machines are on its own networks) and a detached volume on its own; refused
  when a name is taken or a range overlaps there. Project members: a member (role "member") works in every project or only
  the ones an admin ticks (Team → Projects…); other projects' resources are "not found" for them. Owners, admins and
  billing members always see every project. Per-project limits: owners and admins cap a project's machines, vCPUs, disk GB and
  networks (project → Settings → Limits; empty: none of its own); checked on create, resize, grow and move, with the
  organization's limits on top. Later: separate invoices per project.

## 12. Account settings layout

`/account/<tab>`: Profile (photo, name, email, country, mobile), Time zone, Password, Two-step sign-in, Passkeys, Devices, Appearance — tabs down the
side on wide screens, across the top on phones; the chosen one fills the rest of the width. `/security` redirects to the
two-step tab. Single-column organization forms (Billing profile, Add funds, New project) are centred.

Dashboard: "Get started" is first, with a close button that hides it for good (`users.preferences.hide_getting_started`,
set through `PATCH /api/v1/me`, so it follows the user to every device).

## 13. Portal conventions (2026-12-01)

- **List pages** share one header (`PageHeader`): title and actions on one row, the description under it; on phones the
  actions shorten ("+ New"). Lists show **10 per page** (`FilteredPage::PER_PAGE`; CloudBill-backed lists too).
- **Search** is the first item of the menu (⌘K / Ctrl K anywhere); the top bar holds the project picker and the wallet.
- **Filter chips** stay on one row and scroll sideways on narrow screens.
- **Project cards**: icon, name, purpose and ⋯ menu; the description (two lines); one quiet line of resource counts; a
  footer band with spend since the last invoice and either "✓ Current" or a "Switch" button.
- **A project's page**: header (purpose, Default and "✓ Current" chips; description clamped, "Show more"; created — no
  switch button: the top bar and the cards switch), then tabs — Overview (counts,
  spend) and Settings (the form, then "Delete project" at the bottom: only when empty, never the default one, the reason
  shown otherwise; also in each card's menu). `/projects/:project/settings`.

## 14. C3a as built: notifications (2026-12-02)

- **Module** `modules/Notifications`: `Category` (security, resources, billing, team, product), one message type
  (`PortalMessage`: title, body, portal link, level, organization) and `Notifier`, which every module sends through. It
  applies each person's settings and never lets a failed send break what caused it.
- **Inbox**: Laravel's `notifications` table (the organization in `data`). `GET /api/v1/me/notifications?organization_id=&status=all|unread`
  (ten a page, counts), `GET …/unread-count`, `POST …/{notification}/read`, `POST …/read-all`. An organization the person
  isn't in shows only their own notices (security).
- **Settings**: per organization on the membership (`organization_members.notification_preferences`): resources, billing
  alerts and team, by email and in the inbox, on by default. Security always both. Product news email only, off until
  chosen (`users.preferences.product_news`). `GET|PUT /api/v1/organizations/{org}/notification-preferences`.
- **What sends them**:
  - Security (to the person): a sign-in from a browser and system not seen before (`users.sign_in_devices`; the first
    sign-in only remembers it), password changed or reset, email changed (also to the old address), two-step on or off,
    a passkey added or removed.
  - Resources (to whoever asked): a new machine ready or failed, a resize done, any machine action that failed.
  - Billing alerts (to members who can see billing), from CloudBill webhooks: `wallet.balance_low`, `wallet.exhausted`,
    `payment.failed`, `billing_account.suspended`, `enforcement.action_requested`, and `invoice.finalized` (inbox only:
    CloudBill emails documents itself).
  - Team: your role changed (to you); someone joined (to owners and admins).
- **Portal**: a bell in the top bar (unread count checked every minute, the latest six, mark all as read, See all and
  Settings), `/notifications` (all or unread, ten a page), and Account settings → Notifications (switches per
  category and channel for the organization you're in).
- Volumes: their creator hears when one is ready or can't be created, and when an attach, detach, grow or delete fails
  (volumes and networks don't record who started a later operation). Networks: when deleting fails. Later: product
  news sending (admin).

## 15. C3b as built: billing contacts

- CloudBill emails invoices, receipts and payment notices to the customer's **primary contact** and every contact with
  the `billing` role (with none, to the customer's email). Billing profile → **Billing contacts** manages CloudBill's
  customer contacts: add (name, email, optional phone; the first one becomes primary), edit, "Billing emails" on or off
  (the `billing` role; other roles a contact has are kept), make primary, remove (never the primary: make another one
  primary first). The "Billing email" field above is the customer's own email, used only when there are no contacts.
- API: `apiResource('billing-contacts')` (index, store, update, destroy) under the organization; seeing needs
  `billing.view`, changing needs `billing.details` (owner and billing role).

**Billing profile (2026-12-02):** "Billing details" is now **Billing profile** (`/organization/billing-profile/<tab>`;
the old paths redirect), laid out like Account settings: Overview (account number, customer type, country, currency,
how you pay, name on invoices), Name and address, the tax ID (businesses), Billing contacts. The top bar's bell and
wallet balance are a matching pair (same height, border and corners).

## 16. C4 as built: API tokens and docs (2026-12-02)

- **Tokens** (Sanctum personal access tokens, `cpt_` prefix): each for one organization (`personal_access_tokens.organization_id`),
  with abilities `resources:read|write`, `billing:read|write` (write includes read) and an expiry (7, 30, 90, 365 days or
  never). Shown once. `apiResource('api-tokens')` (index, store, destroy) under the organization: everyone sees and revokes
  their own; owners and admins everyone's. A token can only be given what its owner's role allows.
- **Enforcement**: `Membership::of` narrows the member's permissions to the token's abilities (`TokenAbility::allow`) and
  answers 404 for any other organization; `RestrictApiTokens` lets a token reach only `/organizations/{its org}/…` and
  `GET /me`, never members, invitations, notification settings, the current project or tokens. A role change narrows
  tokens at once; leaving the organization deletes the member's tokens there. 120 requests a minute per token
  (`throttle:api-tokens`).
- **Docs**: `/docs/api` (Scramble) is public, lists customer endpoints only (not CloudBill's webhook), documents Bearer
  authentication and the error format.
- **Portal**: Organization → **Developers** (`/developers`): tokens (access, last used, expiry, revoke), New token (name,
  access per area, expiry; the token shown once), base URL, organization ID and a curl example, link to the API reference.

## 17. C5 as built: leaving (2026-12-02)

- **Close an organization** (owner, typing its name): only with no live machines, volumes or networks and nothing due
  (pay later: nothing waiting for the next invoice either). It closes **7 days** later (`organizations.close_after`),
  cancellable until then; members are told; meanwhile `billing.ready` refuses anything new (`organization_closing`) and a
  banner shows on every page. `platform:organizations:close` (hourly) checks again: something new keeps it open and the
  owner hears why; otherwise all members, invitations and API tokens go (`closed_at`). The CloudBill billing account is
  closed at once when the wallet is empty; a remaining balance is refunded by staff (admin → organization → "Refund
  remaining wallet": CloudBill's final refund to the payments that funded it), and the account closes on the next run once
  the wallet is empty (`billing_closed_at`). API: `GET|POST|DELETE /organizations/{org}/closure`.
- **Delete my account** (password): refused while the person owns an open organization (transfer or close it first).
  Otherwise memberships, sessions, API tokens, passkeys, notifications and the photo go; the user row stays anonymised
  ("Deleted user", an undeliverable address, no password, `deleted_at`), so activity keeps its history. The old address
  is told. API: `GET /me/deletion` (what blocks it), `DELETE /me`.
- **Portal**: Organization → **Settings** (`/organization/settings/<tab>`: General — the name; Close organization) and
  Account settings → **Delete account**.
- The owner's "will close" email has a **Cancel closing** button: a signed link (path only), valid until the closing
  date, that cancels and opens Organization settings (the inbox item opens settings, never the link). Not yet:
  statements for closed organizations (support provides invoices).

**Phones (2026-12-02):** every page is checked at 390 px and 360 px wide: nothing may stick out past the screen or make
the page scroll sideways (wide tables scroll inside their own box, or become stacked lists on phones, as Team does).
Long codes (ids, URLs) wrap. On Billing, Organization and Account pages the top bar shows the organization instead of
the project picker: billing is the organization's, all projects together (a project only groups resources).

**Search (2026-12-02):** every list that loads in full (virtual machines, volumes, networks, SSH keys, projects,
subscriptions) has the same search box (`SearchBox`, `lib/search.ts`: every word must appear in one of the row's
fields): beside the filter chips on wide screens, full width under them on phones. Search replaces filter dropdowns.
Invoices and payments load a page at a time, so they need a server-side search first.

## Snapshots (OPEN_ITEMS #8b)

- **Compute → Snapshots**, one tab each: **Machines** (CloudStack VM snapshots, disk-only: all the machine's disks at
  once, running or stopped; revert while stopped, it stays stopped; deleted with the machine) and **Volumes** (one
  volume, attached or not; revert with the volume detached or its machine stopped; kept after the volume is deleted).
  Filters (ready, in progress, failed), name search, 10 a page. A machine's More menu and a volume's menu open the page
  kept to that one (`?of=`). Up to 10 per machine or volume.
- Billed per GB-hour with CloudBill (resource type `storage.snapshot`, quantity = the GB copied: the volume's size, or
  all the machine's disks) from when it is ready until it is deleted. The price is CloudBill's: staff create the
  offering, meter and price there, then link the portal's "Volume snapshots" option to it (admin → Catalog → Options
  and licences); unlinked, snapshots aren't offered.

## Discounts & credits (OPEN_ITEMS #9)

- **Billing → Discounts & credits**: redeem a coupon code (billing managers), see the account's discounts (what each
  gives, how many invoices are left, the code used) and promotional credits (given, left, expiry). Invoices show
  discounts and promotional credit used.
- **At checkout**: the machine, volume and network order summaries have "Have a coupon code?". The code is checked
  with CloudBill against the order (its rules and rounding) and the summary shows the price before and after; a refused
  code says why and the order is priced without it. Placing the order checks the code again, then redeems it before
  CloudBill bills the order, so the first invoice (a year paid monthly: the first instalment; hourly: the month's
  usage statement) is discounted. The discount is the account's for its duration. The wallet check still uses the
  full price.
- CloudBill keeps and applies them (before tax). Staff create discounts, coupons and credits in CloudBill. The portal's
  key has only `coupons:redeem` and `account_discounts:read`: it can't create discounts or credits, or list coupon codes.

## Enforcement (OPEN_ITEMS #10)

CloudBill decides when an account is restricted, suspended or terminated (its policies, CloudBill docs/ENFORCEMENT.md);
the portal carries the request out and reports back (`Modules\Billing\Application\Enforcement`).

- **How requests arrive:** the `enforcement.action_requested` webhook, and every minute `platform:billing:enforcement`
  reads CloudBill's open requests (a missed webhook is caught up). Each is stored in `enforcement_directives` under
  CloudBill's id and claimed with a conditional update, so it is acted on once. A request CloudBill retries after a
  reported failure is acted on again.
- **Restrict / lift_restriction:** `billing_profiles.restricted_at`. The `billing.ready` gate refuses creating, starting,
  resizing and billing changes (`409 account_restricted`, saying why). Running services keep running.
- **Suspend / resume:** `billing_profiles.suspended_at`; the same gate (`account_suspended`), and every running machine
  is stopped and marked `machines.stopped_for_enforcement`. Disks, addresses and data stay. The request is
  `in_progress` until nothing runs, then `completed`. A resume starts exactly the marked machines; the ones their owner
  had stopped stay stopped. Not settled within 2 hours: reported `failed`, and CloudBill retries or escalates it.
- **Terminate** (CloudBill only sends it after a staff approval): stopped like a suspension, `terminate_requested_at`
  set, reported `in_progress` and left `awaiting_staff`. **The portal never deletes anything on its own**; staff do.
- **Rejected:** a billing account no organization has, or a request for a single resource.
- **Crash safety:** a request claimed but left unfinished for 15 minutes is reported `failed`, so CloudBill retries it.
- Machines are reached through `Modules\Billing\Contracts\MachinePower`, implemented by Compute (`EnforcedPower`),
  because Compute already depends on Billing.
- Customers are told by notification (restricted, suspended, being closed, active again), from the webhook.
- **What the customer sees** (10b): `GET …/billing/account-status` (every member) gives `active`, `at_risk` (an open
  CloudBill case with a restriction ahead), `restricted`, `suspended` or `closing`, the reason, and the next worse step
  with its date (CloudBill's `next_restriction`, cached a minute and dropped whenever a request is carried out). A
  banner on every page says why, what it means, what comes next and when, with the way to settle it (pay invoices or
  add funds); create, start, resize and take-snapshot buttons are disabled; the Billing overview's Account box has a
  Status line.
- **Collections** (10c): CloudBill's reminder campaign (dunning) emails through CloudBill's own channels; each reminder
  also comes as `dunning.reminder_sent` and lands in the billing members' inbox only ("INV/… is due in 4 days",
  "… is overdue by 3 days"), linked to the invoice. Open invoices show "overdue by N days" (counted in the account's time
  zone, as CloudBill does) next to their Pay button.
- **Staff view** (10d, portal admin → Organizations): an Enforcement column and filters (restricted or suspended;
  termination waiting for staff), and on each organization its state, reason, since when, the machines a suspension
  stopped and CloudBill's latest requests with how each went. A termination waiting for staff has two actions:
  **Delete everything** (type the name; machines first, then snapshots and data volumes, then networks, through
  `Billing\Contracts\ResourceTeardown` implemented in the app layer by `App\Support\OrganizationTeardown`; carried on
  every minute until nothing is left, then reported completed) or **Keep the organization** (reported rejected with the
  staff note; no longer closing, and unsuspended with its machines started again unless a suspension of CloudBill's own
  still holds). A termination CloudBill cancels or supersedes meanwhile is let go the same way.

## Trial credit (OPEN_ITEMS #12, CloudBill ADR-0060)

- When an identity check passes (at once, or when staff approve one under review), the portal asks CloudBill for the
  trial credit (`POST …/trial-credit {identity_key}`). The key is an HMAC (app key) of the method and the verified
  subject (the PAN; for Aadhaar, the provider's stable person reference). Only that hash is kept (`kyc_checks.identity_hash`);
  the number never leaves the KYC step. CloudBill grants it once per key and per account, for its own amount and days
  (`trial_credit.amounts`, `trial_credit.days`; locally ₹500 / $10, 14 days).
- `billing_profiles.trial_credit_status`: granted, refused (final: used before or not offered) or pending (CloudBill
  unreachable; `platform:billing:trial-credits` asks again hourly). The same sweep reminds members 3 days before a
  trial with credit left ends.
- Prepaid charges use the trial credit before the wallet, and it makes the account ready with no top-up. The balance
  carries `trial` {amount, currency, expires_at}: shown on the wallet chip, the Billing overview and the dashboard, and
  counted in "days left". An account with trial credit is never shown as critical.
- Notices: trial granted (inbox and email), used up, and ended (from CloudBill's `promotional_credit.*` events).
  Credit given back by a lowered charge is silent.
- Limitation: a person who verifies once with PAN and once with Aadhaar looks like two people, because the two can't be linked.
