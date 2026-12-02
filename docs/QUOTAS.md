# Quotas (limits)

The portal limits what an organization can have, in its own records, never through the cloud provider's own quota
system. That way limits work the same on CloudStack today and on OpenStack or Proxmox later. Providers keep their
own quotas set very high, as a safety net only. Module: `modules/Quotas`.

## Layers

The **lowest** limit that applies refuses an order, and the refusal names that layer.

| Layer | Set by | Stored in | Refusal says |
|---|---|---|---|
| Tier (Starter, Standard, Business…) | Staff: admin → Quota tiers | `quota_tiers`, `quota_tier_limits` | "…of your organization's 20 vCPUs" |
| Organization override | Staff: admin → Organization → Limits, or approving a request | `quota_overrides` | same, the override in place of the tier's |
| Region (on a tier or an override) | Staff | same tables, with `region_id` | "…of the 4 machines your organization can have in Pune 1" |
| Project | Customer owner and admins | `project_quotas` | "…of Staging's 2 machines" |

- A row without a region limits all regions together. A row with a region limits that region alone; both apply.
- A resource with no row has no limit at that layer.
- Lowering a limit never stops or deletes anything. It only blocks new orders.
- Moving resources between projects checks only the target project's caps (`projectOnly`), because the
  organization's total doesn't change.

## Tiers

- **Starter** is the default for new organizations: 3 machines, 6 vCPUs, 12 GB memory, 200 GB disk, 5 volumes,
  5 snapshots (200 GB), 2 networks, 2 IPv4 addresses.
- Starter **moves up to Standard** once CloudBill says billing is ready (`Billing\Events\BillingReady`, from
  `Readiness`). Any tier can name where it moves up to; Standard and Business stay where they are.
- **Standard** keeps the limits from before quotas existed (10 machines, 20 vCPUs, 2,000 GB disk, 5 networks), plus
  80 GB memory, 20 volumes, 20 snapshots (2,000 GB) and 10 IPv4 addresses.
- **Business** is assigned by staff.
- An organization keeps its tier when staff change the default; new organizations get the new default.
- When quotas were introduced, existing organizations were put on Standard. Their earlier own limits became
  overrides, and project limits moved to `project_quotas`. The old `compute_limits` table and the `projects.max_*`
  columns were then dropped (`2026_12_21_000200`).

## Resources

Each module registers its resources in its service provider (`QuotaRegistry::register`). A `QuotaResource` has:

- a key
- a label
- a noun, used in refusal messages
- a unit: `count`, `gb` or `cores`
- a group
- whether it can be limited per region
- a counter: `(organization, ?project, ?region) → int`, read from the portal's own tables

| Key | Unit | Counted from |
|---|---|---|
| `compute.machines` | count | machines not destroyed or failed |
| `compute.vcpus` | cores | their sizes' vCPUs |
| `compute.memory_gb` | GB | their sizes' memory, rounded up per machine |
| `storage.disk_gb` | GB | volumes (boot and data), plus disks ordered by machines still being built |
| `storage.volumes` | count | data volumes, plus extra volumes ordered by machines being built |
| `storage.snapshots` | count | snapshots not deleted or failed; region from their volume or machine |
| `storage.snapshot_gb` | GB | their size |
| `network.networks` | count | networks not deleted |
| `network.public_ipv4` | count | machines with a public IPv4 address |

**Adding a resource** (VPCs, backups, load balancers, GPUs…): register it in the owning module's service provider,
then call `Quotas::check()` wherever it is ordered or grown.

```php
$registry->register(new QuotaResource('backup.gb', 'Backup storage', 'GB of backups', QuotaUnit::Gigabytes, 'Backups', true,
    fn (string $org, ?string $project, ?string $region): int => /* sum from the backups table */, 100));

$this->quotas->check($organization->id, $projectId, $regionId, ['backup.gb' => $sizeGb], 'size_gb');
```

Staff screens and the customer's Limits page list it from then on. `tests/Feature/Quotas/QuotasTest.php` does exactly
this with a made-up `backup.gb` resource.

## Checking

`Quotas::check(org, project, region, [key => amount added], field)` throws a validation error on `field`.

- It is called inside the order's transaction, after taking the organization's row lock (the same lock every order
  takes), so two orders at once cannot pass a limit together.
- Amounts of zero or less are not checked, for example a smaller resize.

Orders checked:

- **Machines:** creating one (machines, vCPUs, memory, disk, volumes, IPv4) and resizing one (vCPUs, memory)
- **Volumes:** creating and growing one (disk, volumes)
- **Snapshots:** taking one (snapshots, snapshot GB)
- **Networks:** creating one
- **Moving between projects:** a network with everything on it, or a volume

## Customers

`GET /organizations/{org}/quotas` (members who can view resources) returns:

- the tier
- every resource's use and limit in total, and its regions with limits of their own
- the organization's requests for more

The other endpoints:

- `GET` / `PUT /organizations/{org}/projects/{project}/quotas`: a project's use and caps (the project's Limits tab). Owner and admins change them.
  The body is a list, because resource keys contain dots: `{limits: [{resource, limit|null}]}`.
- `POST /organizations/{org}/quota-requests` `{resource, region_id?, requested_limit, reason}` (owner and admins):
  only above today's limit, and one waiting per resource and region. `DELETE …/{id}` withdraws a request.

Staff approve a request in admin → Limit requests, at the number asked for or another; it becomes an override. Or
they decline it with a note. The organization's admins are notified either way.

**Notices** (`platform:quotas:alerts`, every 15 minutes):

- At 80% of a total limit: an inbox notice.
- At 100%: inbox and email.
- Each is sent once. When use falls back below a level, that level can notify again.
