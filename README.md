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
