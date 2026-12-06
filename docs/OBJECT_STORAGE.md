# Object storage (S3-compatible buckets)

Status: **built (2026-12-06).** A1 of the plan in OPEN_ITEMS.md.

## Research (QA, CloudStack 4.21, Domain Admin keys, 2026-12-06)

| Command | Domain Admin | Notes |
|---|---|---|
| `createBucket` (async) | ✓ | `name`, `objectstorageid` (the pool), `quota` (GB, **required**), `policy` (private/public), `versioning`, `encryption`, `objectlocking` |
| `listBuckets` | ✓ | `size` (bytes used), `quota`, `policy`, `versioning`, `encryption`, `objectlocking`, `url` (the S3 endpoint and bucket), `state`, `accesskey` / `usersecretkey` |
| `updateBucket` | ✓ | quota, policy, versioning, encryption |
| `deleteBucket` | ✓ | immediate (`success`) |
| `listObjectStoragePools` | ✓ | QA: one, "Simulator Object Storage" (CloudStack's simulator provider) |
| `addObjectStoragePool` | ✗ (root) | staff add pools (MinIO, Ceph) in CloudStack as root |

The S3 **access key and secret belong to the CloudStack account** (one pair for all its buckets): customers'
buckets are made in their organization's own account (as machines), so each organization has its own keys. Checked
live: a bucket created, read and deleted (`cp-research-…`).

## What customers get

- **Storage → Object storage**: buckets as cards or a table (name, region, used / quota, access, created, cost).
- **Create bucket**: region (where object storage is offered and its pool set on the connection), name (S3 rules:
  3–63 lowercase letters, digits, hyphens; unique per organization), quota (GB, required: CloudStack needs one; 100 by default), access (private or
  public read), versioning.
- **Bucket page** (as a machine's): side panel (endpoint, bucket, region, used / quota, created, cost) and tabs
  **Overview**, **Access** (the S3 endpoint, access key and secret, shown on request and copyable; how to use it
  with the AWS CLI, s3cmd and rclone), **Settings** (quota, access, versioning), **Billing**, **Activity**; Delete
  (typed name).
- Limits: buckets per organization (quota `storage.buckets`, default 10).

## Billing (CloudBill, hourly)

| What | Offering | Meter |
|---|---|---|
| Data stored | `cloud.storage.object` (Cloud services → Object storage, unit `gb`: a priced item measured as "Object storage GB-hours") | `storage.object.gb_hours` (sum; summed meters name no resource type in CloudBill), usage on resource type `storage.bucket`, one per bucket |

Each hour the sync reads every bucket's size; the hour's usage is its size in GB (decimal, never floats). Sent as a
usage event (`bucket:{id}:{YYYYMMDDHH}`, idempotent) on the bucket's resource, registered when the bucket is ready
and ended when it is deleted. Empty buckets cost nothing. A quota limits size, not price.

## Steps

| # | What |
|---|---|
| 1 ✓ | Connector + simulator: object stores, buckets (create, read, update, delete, size, keys). |
| 2 ✓ | Data and sync: `buckets`, the organization's keys, quota `storage.buckets`; size read hourly. |
| 3 ✓ | API: options, list, create, show, update, delete, credentials; tasks and activity. |
| 4 ✓ | Billing: meter and offering, hourly usage, prices shown (estimate per GB). |
| 5 ✓ | Portal: list, create, bucket page (as machines'), Access with S3 tools. |
| 6 ✓ | Docs, end-to-end step, live QA check. |

## As built

- **Turning it on (staff):** add an object store in CloudStack (root; its URL must be the **public** S3 address
  customers use: QA's simulator store reports `http://10.1.10.10:8080`); Cloud services → Object storage on, and
  for a price, unit `gb` with a priced item measured as "Object storage GB-hours" (unpriced: storage is free). A
  region uses the store chosen in its service settings, else the cloud's only one.
- **API** (`/api/v1/organizations/{org}/buckets`): `GET /options` (regions, price per GB an hour and month),
  `GET /`, `POST /` (billing.ready), `GET|PUT|DELETE /{bucket}`, `POST /{bucket}/credentials` (resources.manage).
- **Jobs:** `platform:buckets:sync` every minute (creating), `--sizes` at :55, `platform:buckets:bill` at :05.
- **Code:** `modules/ObjectStorage` (Buckets, BucketBilling, BucketQuotas); connector methods in
  `CloudStackCloud` and `SimulatedCloudStack` (`simulateBucketSize` for development). Portal:
  `views/objectStorage`, `lib/objectStorage.ts`.
- **Checked live (QA, 2026-12-06):** through the portal's code, a bucket made in an organization's account, ready,
  keys given, quota and versioning changed, deleted. `platform:e2e` includes a bucket when object storage is offered.
- **Lesson:** CloudBill refuses a summed meter that names a resource type; a test now checks the meters, and meter
  creation's idempotency key includes the definition, so a corrected meter isn't rejected as a reuse.
