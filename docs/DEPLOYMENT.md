# Deploying the cloud platform (staging and production)

Local development runs on Laravel Herd and DBngin (no Docker). Staging and production run the images in `deploy/`
with Docker Compose. CloudBill is deployed separately (its own `deploy/`, docs/PRODUCTION_DEPLOYMENT.md there).

## What runs

| Service | Image | Does |
|---|---|---|
| `app` | `deploy/Dockerfile` target `app` (PHP-FPM, PHP 8.5) | the portal API, the Vue portal's page, the admin (Filament) |
| `web` | target `web` (nginx with `public/`) | serves the built portal (`/app`), admin assets, images and uploads (`/storage`); the rest goes to `app` |
| `queue` | `app` image, `queue:work` | queued emails, staff alerts, channel messages |
| `scheduler` | `app` image, `schedule:work` | every-minute sync of machines, volumes, networks, clusters; billing retries; cloud health (`routes/console.php`) |
| `release` | `app` image, one-off | `migrate --force`, then `platform:preflight` |
| `postgres` | postgres:17 | staging only; production uses a managed, backed-up PostgreSQL |

Queues, cache and sessions use PostgreSQL (database drivers): no Redis. Uploads (logos, avatars, attachments) live in
the `storage-app` volume shared by every container; back it up with the database.

## First deployment

```sh
cp deploy/.env.example deploy/.env          # fill in: APP_KEY, APP_URL, DB_PASSWORD, mail, CLOUDBILL_*
docker compose -f deploy/docker-compose.yml --env-file deploy/.env build
docker compose -f deploy/docker-compose.yml --env-file deploy/.env run --rm release
docker compose -f deploy/docker-compose.yml --env-file deploy/.env up -d
```

Then create the first staff member (a one-time password is printed once):

```sh
docker compose -f deploy/docker-compose.yml --env-file deploy/.env exec app php artisan platform:staff you@example.com --name="Your Name"
```

and, in the admin (`/admin`): add the cloud (Infrastructure → Clouds, Check), import its regions, plans and images,
publish the catalog to CloudBill and price it there.

TLS ends at your load balancer or ingress in front of `web` (port `PLATFORM_HTTP_PORT`, default 8090). nginx sends
HSTS, so serve the portal over HTTPS only.

## Every release

1. Build the new images (CI has checked the commit: `.github/workflows/ci.yml`).
2. `docker compose … run --rm release`: migrations, then the preflight. **Don't switch traffic if it fails.**
3. `docker compose … up -d` (app, web, queue, scheduler restart on the new images). The queue worker finishes its
   current job first (`stop_grace_period`).

## The preflight (`php artisan platform:preflight`)

Fails on: not production, debug on, no app key, `APP_URL` not https, session cookie not secure, database down or
migrations pending, CloudBill not configured or not answering `GET /me` with the key, no webhook secret, mail going to
the log, the portal or admin assets not built, storage not writable or not linked, **an offered region on the
simulated cloud**. Warns on: no captcha provider, no real cloud connected. Outside production:
`--allow-non-production`.

## The end-to-end journey (`php artisan platform:e2e`, development)

Both apps' test suites fake the other; this checks they still agree. Against the CloudBill the portal is configured
for, on the simulated cloud: sign-up, billing set up (postpaid INR), identity verified, a test card saved and CloudBill
ready; a machine, a volume and a Kubernetes cluster run and are registered in CloudBill; CloudBill lists them active;
then they are deleted and end there (`--keep` leaves them running). About a minute. Needs
`php artisan platform:simulator:install` once. It creates a CloudBill customer named "E2E …" each run (billing records
are never deleted). Run it before a release that touches billing, sign-up or resources.

## Health

- `GET /up`: the app answers (container health check).
- `GET /api/v1/health`: the database, CloudBill and the cloud provider (for monitoring and alerts; 503 when one is
  down). Its "infrastructure" check uses the configured default provider (`INFRASTRUCTURE_PROVIDER`); the real
  clouds are the connections, checked under Infrastructure → Clouds and by `platform:cloud:health` every 5 minutes.

## Backups

The PostgreSQL database and the `storage-app` volume, together. Secrets (`deploy/.env`, cloud keys stored encrypted
with `APP_KEY`) must be kept safely: without `APP_KEY` the stored cloud keys can't be read.
