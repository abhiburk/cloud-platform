# Images: an organization's own templates and ISOs

CloudStack's Images → Templates / ISOs, for customers (portal: Images → My templates, My ISOs).

## What a customer can do

- **Register from URL** (`registerTemplate` / `registerIso`): the cloud downloads the file. A template needs its
  format (QCOW2, RAW, VHD, VHDX, OVA, VMDK) and is made for the region's zone hypervisor (`listHypervisors`); a region
  whose cloud reports none can't take templates.
- **Upload from the computer** (`getUploadParamsForTemplate` / `ForIso`): the portal gets an upload address, signature,
  metadata and expiry, and the browser POSTs the file straight to the cloud's storage (secondary storage VM) with the
  `X-signature`, `X-metadata` and `X-expires` headers, as the ACS UI does. The storage VM must be reachable from the
  customer's browser (QA's is on a private network). Until the file arrives the image waits ("Waiting for the file");
  CloudStack refuses to delete it until its upload window ends (about an hour).
- **Edit** (name, description, OS type: `updateTemplate` / `updateIso`) and **delete** (`deleteTemplate` / `deleteIso`;
  machines made from it keep running).
- **Make machines** from them: Create machine → My images. A template works like any image (its sign-in: SSH key from
  the cloud and/or a password, the username given). An ISO machine boots from the ISO onto an empty boot disk (the
  region's first storage class's custom-size offering, `diskofferingid` + `size` + `hypervisor` on deploy), on a size
  without a disk of its own; no SSH key or password is set (installed from the console). Own templates can also be used
  to reinstall a machine of the same project, and own ISOs attached to one (with staff's offered ISOs).

All of these calls are available to the connection's Domain Admin keys (checked with `listApis`).

## Icons

A template or ISO is shown with an operating system's icon (admin → Operating systems): the one whose name its cloud OS
type mentions (the longest match, e.g. "Ubuntu 24.04 LTS" → Ubuntu), or one the customer picks ("Shown as" when
registering or editing). No match: a plain icon. Create machine lists them under **My images**, shown whenever the
organization has a ready one.

## How it is kept

Private images are rows of `catalog_images` with `organization_id` (and `project_id`, `kind`, `status`: registering →
ready | failed; deleted), mapped to their cloud id in their one region (`product_offerings`, type image). They are made
in the organization's cloud account or project, so only it can use them. They never appear in the public catalog, the
admin's Images, sales readiness, or the template import (`CatalogSync::importImages` skips their cloud ids).
`platform:volumes:sync` (every minute) and the list move them on.

## Billing

Their storage is billed per GB-hour (`storage.image`, quantity = their size) from when they are ready until deleted,
when staff price **Template and ISO storage** (admin → Catalog → Options, kind `image_storage`). Unpriced, they are free.
Limit: 20 per organization.

**Shown before adding one** (as every purchase): Register / Upload and Create template show its storage price: the
per-GB rate for the account (`GET /images` `meta.per_gb`, CloudBill's quote; `meta.billed` false: "No charge"), about a
month per GB, the size when known (a template from a disk: at most the disk's size; registered or uploaded: once the
cloud has the file), and when it is billed and charged. My templates / My ISOs say it under the list.

## API

| | |
|---|---|
| `GET /organizations/{org}/images[?kind=template\|iso&region_id=]` | the organization's own, with `meta.formats` |
| `GET /organizations/{org}/os-types?region_id=` | the cloud's OS types |
| `POST /organizations/{org}/images` | `{kind, region_id, project_id?, name, description?, os_type_id, format?, url?, checksum?, password_enabled?, ssh_key_enabled?, default_username?}`; without `url`: `data.upload` = `{url, metadata, signature, expires}` |
| `PATCH /organizations/{org}/images/{id}` | `{name, description?, os_type_id}` |
| `DELETE /organizations/{org}/images/{id}` | |

## Templates from a boot disk

**Create template** (CloudStack `createTemplate`) on a snapshot of a boot disk (Snapshots → Volumes) or on a stopped
machine's boot disk (its disk menu): `POST /snapshots/{id}/template` or `POST /volumes/{id}/template` with `{name,
description?, os_type_id, ssh_key_enabled?, password_enabled?, default_username?, operating_system_id?}`. The template
is made in the cloud account or project owning the disk, in its region, and is one of the organization's own templates
(source `snapshot` / `volume`): ready once the cloud has made it, billed for its storage, used to make or reinstall
machines. A data disk doesn't boot, so it can't become a template; the machine must be stopped for its disk. If the
cloud fails to make it (e.g. its secondary storage VM is down: "No remote endpoint…"), it shows as failed with why.

*Not built:* a machine from a backup (later, as a Create machine source).
