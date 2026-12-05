# Portal improvements after the settings work (plan)

Status: **built (2026-12-05)**, item 4 skipped. Suggested after docs/PLATFORM_SETTINGS_PLAN.md; built one at a time, then
CloudBill's list. Kubernetes comes after these.

| # | What | Status |
|---|---|---|
| 1 | **Activity log**: who in an organization created, changed or deleted what | ✓ |
| 2 | **Built-in status page** from announcements and cloud health | ✓ |
| 3 | **Emails in more languages** (templates per language, the person's locale) | ✓ |
| 4 | **Customer webhooks and a CLI / Terraform provider** | skipped (2026-12-05: not needed yet) |
| 5 | **Finish the "coming" emails** (backups, public IP, load balancer) | ✓ |

## 1. Activity log (as built)

- **What's recorded:** create, change and delete of an organization's resources, members, invitations, projects, API tokens, orders, tickets and billing profile. `Modules\Organizations\Application\ActivityLog` listens on those models.
- **Only people:** a signed-in member, an API token (named), or staff acting as the customer ("Asha (staff, as Ravi)"). Background work (syncs, schedules, CloudBill) isn't recorded.
- **Changes:** old → new values for plain fields (name, status, role, size, ports…). Other fields show only that they changed, and secrets never appear.
- **Storage:** `organization_activity`, pruned after a year (`model:prune`, daily).
- **API:** `GET /api/v1/organizations/{id}/activity` (owners and admins: `members.manage`), newest first, 50 at a time with a cursor. Filters: `type` (kind of item), `user`, `q` (item name).
- **Portal:** Organization → Activity (shown only with that permission). A table on desktop and blocks on phones, with a filter by kind, a search, and "Show older activity".

## 2. Status page (as built)

- **Public page:** `/status` in the portal, no sign-in needed. It shows the overall state, each enabled region, what's under way, what's planned (next 30 days) and the past 14 days. It refreshes every minute.
- **Region state** (`Modules\Site\Application\StatusPage`):
  - **Incident** or **Maintenance**: a published announcement for everyone or for that region is in progress.
  - **Degraded**: the portal can't reach the region's cloud (cloud health). Running resources aren't affected.
  - **Operational** otherwise.
- **Privacy:** announcements for named organizations never appear.
- **API:** `GET /api/v1/status`, cached for a minute and refreshed when an announcement is saved.
- **Links:** "Service status" in the account menu, under the sign-in pages and in every email. It goes to Branding's status page when one is set, else `/status`.

## 3. Emails in more languages (as built)

- **Settings → Languages:** the languages offered besides English (`SettingsRegistry::LANGUAGES`: Indian languages and the common international ones).
- **Customers:** choose their email language in Account → Time zone and language (shown only when more than English is offered; `users.locale`). `User::preferredLocale()` gives it to Laravel, which renders a notification in it.
- **Staff:** in Email templates, the editor's **Language** (Email · Language · Key row, as in CloudBill) loads that language's translation, or the English text to translate. Saving stores it in `email_template_translations`. Saving the English text unchanged stores nothing, and an email without a translation goes in English.
- **List:** a Translations column shows which languages each email has.

## 5. The "coming" emails (as built)

- **Backup completed:** sent to the machine's creator for each backup found on a daily, weekly or monthly plan (never hourly: an email an hour helps nobody), and after "Back up now".
- **Backup failed:** sent when "Back up now" fails.
- **Public IP assigned:** sent to whoever acquired an extra IP. A machine's own IP is already in its "machine ready" email.
- **Load balancer:** "ready" when it is created, and a new "Load balancer not created" when that fails. Both are sent to whoever created it, with a link to its public IP's page.
- **Kubernetes ready** stays "coming" until Kubernetes is built.
