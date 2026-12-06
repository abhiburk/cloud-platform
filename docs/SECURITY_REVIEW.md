# Security review

## 2026-12-06 (B4, before production)

Scope: the portal, its admin and its API, everything added through December (Kubernetes, settings, emails,
announcements, notification channels), and the deployment.

| Area | Checked | Result |
|---|---|---|
| Dependencies | `composer audit`; `npm audit` | No advisories in what ships. 5 moderate advisories in test tooling only (`@vue/test-utils` → js-beautify → glob/minimatch); npm's fix is a downgrade: accepted, not shipped. CI audits shipped packages (high and above) on every push. |
| Authorization | every organization-scoped API method | Each checks the member's role (`Membership::of(...)->can(...)` or a helper doing it) and project scope where resources belong to projects; the closure link from email is a signed URL. No gaps. |
| Tenant isolation | lookups by id | Records are found within the organization (`where('organization_id', …)`), then project-scoped. |
| XSS | `v-html`, Blade `{!! !!}`, emails | Announcements and staff replies go through Filament's renderer (scripts, iframes, event handlers and `javascript:` links removed: tested); legal documents through `Str::sanitizeHtml`; help guides render Markdown with HTML stripped; email merge-tag values (customer-controlled names) are escaped (tested). The plain-text email view prints text, not HTML. |
| SQL injection | raw SQL with PHP variables | None. |
| Mass assignment | models filled from whole requests | None: services take validated fields. |
| Secrets | tracked files | None committed (`.env`, `deploy/.env` ignored; cloud keys stored encrypted with `APP_KEY`). |
| Webhooks | CloudBill's | Signed (`CloudBill-Signature`), timestamp tolerance, fail closed without a secret. |
| Sign-in | rate limits, admin 2FA | Login, two-factor and passkeys rate-limited; admin requires two-factor outside development (preflight fails if switched off). |
| Proxies | client address behind TLS proxy | **Fixed:** `TRUSTED_PROXIES` (none by default; Docker's ranges in `deploy/.env.example`); without it per-address rate limits were shared by everyone. Preflight warns when unset. |
| Deployment | images, nginx | nginx denies dotfiles (`/.env` 403: tested), `.php` other than `index.php` 404, HSTS and security headers; containers run as `www-data`; `.dockerignore` keeps `.env` and local builds out. |

Still open (not code): a penetration test by someone outside the team before going live.
