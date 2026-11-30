# Cloud Platform — project instructions

The customer portal and back office of a single cloud operator (Jeev Cloud). It sells and runs VMs, volumes and IPs
and uses **CloudBill** (`~/Herd/cloud-bill`) as its billing engine, through CloudBill's REST API and webhooks only.

Read first: `docs/SLICE_0_DESIGN.md` (stack, modules, CloudBill mapping, UI rules, slices) and
`docs/ONBOARDING_JOURNEY.md`. CloudBill's contract: `~/Herd/cloud-bill/docs/INTEGRATION_CONTRACT_V1.md`.

## Rules

- Only the `Billing` module calls CloudBill (`Modules\Billing\CloudBill\CloudBillClient`); only `Infrastructure` talks
  to the cloud provider. Never compute prices, tax, invoices or balances here — show CloudBill's answers.
- Money from CloudBill is a decimal string with a currency; never floats, never recalculated.
- Creating writes to CloudBill send an `Idempotency-Key`; usage/resource events carry deterministic `event_id`s.
- What a form asks comes from CloudBill at runtime (billing-setup options, settings, readiness) — never hard-coded.
- UUID keys and `timestamptz` everywhere (the DB session runs in UTC).
- Frontend: `frontend/` (Vue 3 + TS, shadcn-vue). Components read theme variables only (`src/themes/`); card headers
  use `SectionHeader` (title, hint, chip). No step numbers, no timeline rails, no labels on card borders.
- Local: Herd + DBngin, no Docker. Never run destructive migrations on a dev database with data.
- Every change ships with tests (Pest, `php artisan test`), PHPStan (level 8), Pint, and `npm run lint` + `npm run type-check` in `frontend/`.
- Commit only when asked; push only when asked.
