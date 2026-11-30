# Cloud Platform (Jeev Cloud)

Customer portal and admin for a cloud operator, billed through [CloudBill](../cloud-bill).

- Backend: Laravel 13 API (`/api/v1`), Fortify auth under `/auth`, Sanctum session cookies, PostgreSQL.
- Frontend: `frontend/` — Vue 3, TypeScript, Vite, Vue Router, Pinia, TanStack Query, Tailwind 4, shadcn-vue.
- Docs: `docs/SLICE_0_DESIGN.md`, `docs/ONBOARDING_JOURNEY.md`.

## Local setup (Herd + DBngin)

```sh
composer install
cp .env.example .env && php artisan key:generate   # then set DB_* and CLOUDBILL_* in .env
php artisan migrate
cd frontend && npm ci && npm run build              # served at http://cloud-platform.test
npm run dev                                         # or develop at http://localhost:5173 (proxies the API to Herd)
```

## Local CloudBill connection (one-time)

1. `herd secure cloud-platform`: CloudBill only sends payers back to https addresses.
2. In CloudBill (tenant `jeev-demo`): an integration `cloud-platform` with a key in `CLOUDBILL_API_KEY`, its
   `return_url_hosts` set to `cloud-platform.test`, and `CLOUDBILL_WEBHOOKS_ALLOW_PRIVATE_TARGETS=true` in CloudBill's
   `.env` (local only).
3. Register the webhook endpoint `https://cloud-platform.test/api/v1/webhooks/cloudbill` through CloudBill's API and
   put its signing secret in `CLOUDBILL_WEBHOOK_SECRET`. Webhooks arrive when CloudBill's queue worker runs
   (`outbox` and `webhooks` queues); the onboarding screens also re-read readiness while they wait.
4. Top-ups use CloudBill's hosted page in Razorpay test mode (card 4111 1111 1111 1111, or UPI success@razorpay); the
   page confirms with Razorpay when the payer comes back, so no webhook is needed locally. Saving a card can be
   simulated with "Simulate a saved card" (never available outside `APP_ENV=local`).
   Simulated identity checks: a PAN ending in X is rejected, ending in P goes to review; OTP 000000 fails, 111111 reviews.

## Useful commands

```sh
php artisan platform:simulator:seed          # zones, templates and sizes of the simulated CloudStack
php artisan platform:staff you@example.com   # admin-panel staff account (prints a one-time password)
```

CloudBill: create an integration and key on the CloudBill side (`cloudbill:integration:create`, `cloudbill:credential:issue`)
and put the key in `CLOUDBILL_API_KEY`. `GET /api/v1/health` shows database, CloudBill and infrastructure status.
API docs: `/docs/api`. Admin panel: `/admin`.

## Checks

```sh
php artisan test && vendor/bin/phpstan analyse && vendor/bin/pint --test
cd frontend && npm run lint && npm run type-check && npx vitest run
```
