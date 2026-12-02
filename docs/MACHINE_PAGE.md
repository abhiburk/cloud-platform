# The virtual machine page (design chosen 2026-12-01; part 1 built)

Design "B3" on the canvas https://claude.ai/artifact/JRtkW5ScMCzceQ8dvKesgN (artboard *B3 · Profile panel, actions in a
top toolbar*), modelled on what CloudStack shows for an instance (details, metrics, volumes, NICs, snapshots, events),
in the portal's own style.

## Layout

- **Toolbar** above the tabs: Refresh on the left; on the right power buttons (Start or Stop, Reboot), Resize, then **More ▾** with everything
  else (Change billing, Add a volume, Reset password… for Windows (stopped only; the new password is shown once
  and never kept, CloudStack resetPasswordForVirtualMachine), Destroy… last, in red). New actions go into More, so the row never grows. One line
  (scrolled sideways on phones), always a button high: nothing below moves while actions come and go.
- **Side panel** (the same on every tab): the image's icon, name, status (and, when stopped, that it is still charged);
  SSH command, public and private IP (label over value, each copyable); Region (flag) and Image (icon); size, boot disk, network, project, SSH key, ID,
  created; price and spend since the last invoice.
- **Tabs**, each with its own address (`/virtual-machines/:id/:tab`): Metrics (default), Disks, Networking, Billing,
  Activity. **Billing** lists every part with its price and spend since the last invoice: the machine, its public IPv4,
  its licence, the boot disk and each volume, and a total (added as exact decimals, `lib/money.ts`).
- Side panel parts are titled alike (Connect, Usage now, Details, Cost); toolbar buttons look like the cards (white face, the usual border) so
  they stand out on the page background. Chart colours come from the theme (`--chart-1…5`, dark enough on white).

## Part 1 as built

- `catalog_regions.country_code` (ISO 3166-1 alpha-2, set by staff in Admin → Catalog → Regions, stored upper case) and
  `catalog_images.icon_path` (PNG or WebP uploaded in Admin → Catalog → Images; no SVG, which could carry script).
  The machine JSON carries `region.country_code` and `image.icon_url`.
- Flags come from `flag-icons` (MIT, every country): the bundle holds each flag's URL and the browser loads only the one
  shown. An image without an icon shows its first letters (blue for Windows).

## Part 2 as built: metrics

- **Provider:** `CloudProvider::virtualMachineMetrics(id)`, CloudStack's `listVirtualMachinesMetrics` for one machine:
  `cpuused`, `memorykbs` / `memoryintfreekbs`, disk and network counters in KB since boot (`diskkbsread/write`,
  `networkkbsread/write`) and the ROOT volume's `physicalsize`; null unless running. The simulator works the figures out
  from the time and the machine (a level of its own, waves over hours, a busy hour a day), without storing anything.
- **Readings:** `platform:machines:metrics` every five minutes reads each running machine into `machine_metrics`
  (one row per machine and minute, so a repeat run adds nothing). Disk and network rates come from the counters'
  change since the previous reading; after a reboot, when counters start again, that reading has no rates. Readings older
  than 30 days are dropped by the same command. Stopped machines are not read.
- **API:** `GET /virtual-machines/{virtual_machine}/metrics?range=1h|24h|7d|30d` (default 24h; members who can see
  resources): `latest` (null unless a reading is under 15 minutes old and the machine runs) and `points`, averaged per
  bucket (5 min, 15 min, 2 h, 6 h) with the CPU's busiest reading per bucket.
- **Page:** a **Metrics** tab (first): CPU (average and busiest), memory, disk (write, read) and network (in, out),
  gaps where the machine wasn't running, the theme's chart colours. The side panel's **Usage now** shows CPU, memory and
  boot disk bars from the latest reading.

Later tabs: snapshots, a console and settings, each with its own feature.
