# Platform settings, emails, announcements and sign-up protection (plan)

Status: **built (2026-12-05).** Steps 1–6 ✓. Before Kubernetes. The portal admin should work the way CloudBill's admin does
(same layouts and the same Settings page pattern); only the colours differ.

## Where we are

| Area | Today |
|---|---|
| Settings | None. Branding is its own page; everything else is in `.env`. |
| Email templates | A list with a plain-text editor: no preview, no test send, no variable list. About 20 of the ~50 templates are only `Hello {{name}}, {{body}}` with the text written in code. |
| Emails outside templates | Password reset, email verification, team invitation, identity check result and billing status are written in code (`MailMessage`): staff can't edit them. |
| Branding | Name, theme, logo, tab icon, sign-in panel, contact and company details. |
| Announcements | None. |
| Mail server | `.env` only (`MAIL_*`). |
| Sign-up protection | Email verification and rate limits only. No captcha, no blocked domains, no country rules. |

## 1. Settings page (as in CloudBill)

One **Settings** page (Settings menu group), built like CloudBill's:
- sections by topic, each with a short intro;
- every setting explained in plain words: what it means and when to change it. A test fails when a setting has no explanation;
- a header showing how many settings differ from the defaults;
- one sticky **Save changes** button, with every change audited;
- owners and admins can change settings; other roles can only read them.

Storage: a `platform_settings` table (key, JSONB value, who changed it and when) with a registry in code (default, validation, explanation), cached and cleared on save. **Secrets** (SMTP password, captcha secrets) are encrypted. They are never shown again ("Set · replace") and never written to the audit log.

Sections: **Sign-up and access** (items 4–6), **Email delivery** (item 3) and **Customer notices** (defaults for item 7). Branding stays its own page, linked from Settings.

## 2. Email templates (as in CloudBill)

**Editor**
- a rich editor (bold, links, lists, buttons);
- a variables panel for each template (click to insert, with sample values);
- a live preview in the branded layout;
- **Send test to me**, and **Reset to default**;
- "Customised" and "Default" badges (already there).

**Branded layout**
- the logo and theme colour at the top;
- a footer with the company name and address, support email, links to the terms and privacy pages, and why the customer is getting the email (with a link to email preferences where they apply);
- a plain-text version sent alongside the HTML.

**Every email the portal sends gets a template**
- A test fails if code sends an email without one.
- The emails written in code move to templates: email verification, password reset, team invitation, identity check result, billing status changed, staff alerts and staff ticket notices.

**New emails**
- welcome (after the email is verified);
- sign-in from a new device;
- email change confirmation (to the new address);
- the announcement emails (item 7).

**Real wording for every template**
- Each one gets real text instead of `{{body}}`: what happened, what it means, what to do next (with a button), and where to see it in the portal.
- Each one gets its own variables (machine, region, plan, IP, amount, due date, ticket and so on).
- Staff can still rewrite any of it.

## 3. Email delivery (SMTP), overriding `.env`

**Fields**
- **Use these settings** (off means `.env` is used);
- host, port, encryption (TLS / SSL / none), username and password (encrypted);
- from address, from name and reply-to address.

**Using the settings**
- **Send test email** must succeed before the settings can be switched on, so a typo can't stop all email.
- The mailer is built from the settings for each email. Queue workers pick up a change without a restart.
- If sending fails with the saved settings, the email retries as usual and staff get an alert (no silent fallback to `.env`).

Only SMTP to start, since every provider (SES, Mailgun, Postmark, Google, Zoho) offers it. API mailers can come later.

## 4. Country restrictions

**Mode:** allow every country CloudBill can bill (today's behaviour), **only these countries**, or **all except these**.

**Where it's checked**
- at sign-up (the country chosen);
- when an organization's billing country changes.
- The message to the customer is clear ("We don't offer service in X yet"), and the wording is editable.

**Visitor's location (optional)**
- If the portal sits behind Cloudflare, an option to also check the visitor's country from the `CF-IPCountry` header.
- Off by default. A geolocation database (MaxMind) can come later.

Existing customers are never cut off. The page shows how many existing organizations are in a blocked country.

## 5. Blocked email domains

**Default list:** about 100 popular disposable email domains, pre-filled (mailinator.com, guerrillamail.com, 10minutemail.com, temp-mail.org, yopmail.com, trashmail.com, maildrop.cc, sharklasers.com, getnada.com, dispostable.com and others).

**Managing the list:** staff add and remove domains. **Reset to defaults** restores the default list without removing domains staff added.

**Matching:** a blocked domain also blocks its subdomains, and matching ignores upper and lower case.

**Business email only:** an option, off by default, to block free email providers (gmail.com, yahoo.com, outlook.com and others), for business-only portals.

**Where it's checked:** sign-up, email change and team invitations. Existing users are not affected.

## 6. Captcha

**Providers:** Cloudflare Turnstile, Google reCAPTCHA v2 (checkbox), Google reCAPTCHA v3 (score, with a minimum score) and hCaptcha.

**Settings for each provider**
- a site key and a secret (encrypted);
- one provider is marked **Default** (in use), and **Off** is also a choice;
- **Test** checks the keys with the provider before saving.

**Where it's used**
- sign-up and forgot password: always;
- sign-in: after 3 failed attempts from the same address or for the same email;
- the staff sign-in: optional.

**If the provider can't be reached:** sign-up is refused with a "try again" message (fail closed). A setting can switch this to letting people through (fail open).

**Portal side:** the sign-in and sign-up screens load the active provider's widget. The server checks every token.

## 7. Scheduled announcements (maintenance and incidents)

An **Announcements** screen in the admin (Customers group).

**What an announcement has**
- **Kind:** planned maintenance, incident, or information.
- **Text:** a title and a message.
- **Times:** the event window (start and end), and when the banner starts showing (default: 3 days before).
- **Audience:** everyone, customers with resources in chosen regions, or chosen organizations.
- **Channels:**
  - a **banner** in the portal (dismissible, except for incidents in progress);
  - an **inbox** notification;
  - an **email** when it's published, and an optional reminder (default: 24 hours before).

**Life cycle**
- Statuses: draft → scheduled → in progress → ended, or cancelled.
- Editing or cancelling an announcement that was already sent emails an update ("Maintenance moved" or "Maintenance cancelled").

**Behaviour**
- **Times:** each customer sees times in their own time zone.
- **Emails are always sent:** these count as service notices, so email preferences can't turn them off.
- **No repeats:** each person gets each email once (idempotent per announcement, person and step), even when the scheduler runs twice.

**Staff tools:** a preview of the banner and the email, and "Send test to me". The list shows who it went to and how many emails were sent.

## 8. Branding: what to add

The **dark-mode logo** and the **admin panel** are the ones that matter now; the others are small.

- **Logo for dark backgrounds** (optional; the dark theme and emails use it when set).
- **The admin panel follows Branding:** "{name} admin", the logo and the tab icon (today these are hard-coded).
- **Email look:** header colour from the theme, and the logo size.
- **Links:** website and status page URLs (shown in the footer, in emails and in announcements). Social links are optional.
- **Sender name** comes from Email delivery (3); the brand name is the default.

Not added: free colour pickers (themes stay curated, as decided) and a "Powered by" line.

## 9. Admin consistency with CloudBill

A pass over the portal admin against CloudBill's patterns:
- **Lists:** described and grouped.
- **Detail pages:** a summary followed by related tables.
- **Forms:** long selects take the full width.
- **Dashboard:** a "Needs attention" box covering failed emails, scheduled announcements, quota requests, open tickets and failed jobs.
- **Explanations:** every setting is explained.
- **Notifications:** staff get in-app notifications for what needs them.

Fix the differences found; render-check every changed page.

## Order (each item tested, documented and shipped on its own)

| # | What | Why this order |
|---|---|---|
| 1 ✓ | Settings foundation + Email delivery (1, 3) | Everything else stores its settings here; test sends need the mailer. |
| 2 ✓ | Email templates: editor, branded layout, all emails as templates, real wording (2) | The biggest customer-facing gain; announcements reuse it. |
| 3 ✓ | Sign-up protection: blocked domains, country restrictions, captcha (4–6) | Abuse protection before opening sign-ups. |
| 4 ✓ | Announcements (7) | Needs templates and the settings. |
| 5 ✓ | Branding additions (8) | Small. |
| 6 ✓ | Consistency pass + docs (9) | Last, over everything above. |

## Decisions (recommended defaults; change any)

1. SMTP only at first; API mailers later.
2. Captcha: Cloudflare Turnstile as the suggested default (free, no puzzles for most people). It is used on sign-up and forgot password always, and on sign-in after 3 failures. If the provider can't be reached, sign-up fails closed.
3. Country check: the chosen country, plus the Cloudflare header only when switched on. Existing customers are never blocked.
4. Blocked domains: the disposable list on; "business email only" off.
5. Announcement emails ignore email preferences (they are service notices); the banner shows 3 days before, with a reminder 24 hours before.
6. Only owners and admins can change settings and publish announcements; support can draft announcements.

## Kubernetes: after this

Do these first.
- **Launch needs them, Kubernetes doesn't.** Abuse protection, reliable email and maintenance notices are needed for any launch.
- **Kubernetes builds on them.** Its cluster emails, maintenance notices and settings would use this work.
- **Kubernetes depends on CloudStack.** It needs the CloudStack Kubernetes Service available to the Domain Admin keys, which we haven't checked yet (`listApis name=createKubernetesCluster`). A short check can run alongside this work, so the Kubernetes plan starts from facts.

## As built

**Step 1 (settings, email delivery)**
- `platform_settings` (key, JSONB value, who, when). The definitions live in `Modules\Site\Application\SettingsRegistry`, and `Settings` reads and writes them. Values are cached and the cache is cleared on save. Secrets are encrypted, also in the cache.
- Every save is one admin audit entry ("Settings"), with secrets shown as `(hidden)`.
- Admin → Settings → Settings (admins only), built like CloudBill's page.
- Email delivery: `Modules\Notifications\Infrastructure\PlatformTransport` is the default mailer (`platform`). It reads the settings on every email and otherwise uses the `.env` mailer (`mail.env_mailer`). From and reply-to are applied in `MessageSending`.
- "Send test email" sends through the details in the form; only details that went through can be switched on (fingerprint).
- A failure with the saved server alerts admins in the admin, at most once an hour.

**Step 2 (email templates)**
- 66 templates in `EmailCatalog`, each with real wording and its own variables. They include:
  - verify email, password reset, welcome, the six security emails and team invitation;
  - identity confirmed / not confirmed, billing ready / pay later unavailable;
  - VPC failed, and the two staff emails.
- Defaults are written as short text (paragraphs, `**bold**`, `- ` lists, `{{variables}}`) and converted to rich text.
- `email_templates` rows hold only staff's wording; empty means the default (migration `2026_12_31_000200` emptied rows still matching the old defaults).
- `EmailTemplates::mail()` puts every email in the branded layout (`emails.branded`):
  - logo and theme colour, the button with its link spelled out underneath;
  - a footer saying why it was sent, the support email, the company name and address, and the terms and privacy links;
  - a plain-text version alongside.
- Variables are always text: values are escaped and staff's HTML is sanitised.
- Editor: a rich editor with a merge-tag panel, subject variables, Preview, Send test to me and Reset to default. Saving the default wording unchanged stores nothing.
- Password reset (customers and staff), email verification, the invitation, identity check and billing status emails and staff alerts now use templates. A test fails if code builds an email by hand or names a template that doesn't exist.
- The welcome email is sent once, at the first confirmation (`users.welcomed_at`; existing confirmed users are marked as welcomed).

**Step 3 (sign-up protection)**
- Two new groups on the Settings page: **Sign-up and access** and **Captcha**.
- `Modules\Site\Application\SignUpRules`:
  - blocked domains (`DISPOSABLE_DOMAINS`, 100 by default; subdomains match) and business email only (`FREE_PROVIDERS`);
  - countries served (all, allow-list or block-list) with a message staff can edit, and the optional Cloudflare `CF-IPCountry` check (unknown `XX` and Tor `T1` are not refused).
- The rules apply at sign-up, when the sign-in email changes (new addresses only), on team invitations and at billing setup (the country).
- `Modules\Site\Application\Captcha` (Turnstile, reCAPTCHA v2 and v3 with a minimum score, hCaptcha):
  - the provider in use needs both keys, and secrets are encrypted;
  - "Test the secret key" tells a wrong secret from a wrong token;
  - failed attempts are counted per email and per address for 30 minutes and cleared on sign-in;
  - when the provider is down, attempts are refused unless "let people through" is on.
- `App\Http\Middleware\RequireCaptcha` sits on Fortify's routes:
  - `register.store` and `password.email` always, `login.store` after N failures;
  - the token is `captcha_token`, and a refusal is a 422 on `captcha`.
- Portal: `components/auth/CaptchaWidget.vue` loads the provider's script and draws the check (v3 is invisible). It's on sign-up and forgot password, and on sign-in once the server asks. `GET /api/v1/site` returns `captcha` (provider, site key, sign_in_after, never the secret).
- Not built: the captcha on the staff sign-in.

**Step 4 (announcements)**
- Admin → Customers → Announcements (`AnnouncementResource`):
  - kind (maintenance, incident, information), title, rich-text message, starts and ends, when the banner shows from (3 days before by default);
  - audience: everyone, organizations with resources in chosen regions (machines, volumes, networks, VPCs not gone), or chosen organizations;
  - channels: banner, inbox, email, and a reminder (24 hours before by default).
- Life cycle and roles:
  - it is saved as a draft, then **Publish** (showing how many people it reaches). Editing a published one can tell everyone (`updated:N`), and **Cancel** tells them too.
  - Preview shows the email. Admins and operations publish; support drafts; finance doesn't see it.
- `Modules\Notifications\Application\Announcements`:
  - recipients are verified members; each person gets each step once (`announcement_deliveries`, claimed before sending);
  - times are in each person's time zone;
  - `platform:announcements:send` (every 5 minutes) sends due reminders and finishes interrupted sends.
- A new notification category, **Service notices**, is locked on like Security, so email preferences don't stop these.
- Templates: `announcement.published`, `.reminder`, `.updated` and `.cancelled`. The message goes in as sanitised HTML.
- Portal:
  - `GET /api/v1/organizations/{id}/announcements` returns the banners showing now;
  - `components/notifications/AnnouncementBanner.vue` shows them on every page, colour by kind, with details;
  - a banner can be dismissed per version, except an incident in progress.

**Step 5 (branding)**
- Branding has three new fields: **Logo on dark backgrounds**, **Website** and **Status page**.
- The portal shows the dark logo in dark mode and on the dark sign-in panel. "Service status" is in the account menu, and website and status links are under the sign-in pages.
- Emails link the website and the status page in the footer.
- The admin follows Branding: "{name} admin", the logo (and the dark logo in dark mode), and the tab icon.
- Not added: social links, the email logo size, and free colour choice (themes stay curated).

**Step 6 (consistency with CloudBill's admin)**
- Every list already had its description.
- New forms put long selects at full width.
- "Needs attention" gained:
  - announcements under way;
  - for admins in production, "Emails are not being sent" (no mail server: `log` or `array`) and "Sign-ups have no robot check".
- `platform:admin:notify` (every 5 minutes), as in CloudBill's `cloudbill:admin:notify`:
  - puts new identity checks, quota requests, orders, failed machines and terminations to confirm in the bell of the staff whose role sees them;
  - never sends history (the first run only sets the starting point). Tickets already notify on their own.

**Later (2026-12-05): notification channels and templates, as CloudBill's**
- **Settings → Notification channels:**
  - Email is built in: it goes through Settings → Email delivery and can't be edited here.
  - Staff add SMS, WhatsApp or push channels with the **HTTP relay** adapter or the **log** adapter (for trying it out). The relay is a signed POST to the operator's gateway: `{id, channel, to, body, template, sender_id}`, header `Platform-Signature: t=…,v1=HMAC-SHA256(secret, t.body)`, the same shape as CloudBill's relay.
  - Settings are encrypted and never shown again. Each channel has a page listing the messages it sent, and "Send a test".
- **Notification templates** (renamed from Email templates; address `/admin/notification-templates`):
  - CloudBill's Key · Channel · Language row; choosing a text channel loads a plain-text body (`channel_templates`), and an empty text stops that message on that channel;
  - the list shows each message's channels.
- **Sending:**
  - when someone gets a message by email (their preference, or security and service notices), they also get its SMS or WhatsApp text at their mobile, or its push text under their account id;
  - this happens only where staff wrote that text and the channel is active, in their language or else English;
  - it's queued (`SendChannelMessage`) and recorded in `channel_deliveries`;
  - announcements do the same.
