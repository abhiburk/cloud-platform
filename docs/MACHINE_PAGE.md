# The virtual machine page (design chosen 2026-12-01; part 1 built)

Design "B3" on the canvas https://claude.ai/artifact/JRtkW5ScMCzceQ8dvKesgN (artboard *B3 · Profile panel, actions in a
top toolbar*), modelled on what CloudStack shows for an instance (details, metrics, volumes, NICs, snapshots, events),
in the portal's own style.

## Layout

- **Toolbar** above the tabs, top right: power buttons (Start or Stop, Reboot), Resize, then **More ▾** with everything
  else (Change billing, Add a volume, Destroy… last, in red). New actions go into More, so the row never grows.
- **Side panel** (the same on every tab): the image's icon with the region's flag, name, status; *Connect* (SSH command,
  public and private IP, each copyable); Region (flag) and Image (icon); size, boot disk, network, project, SSH key, ID,
  created; price and spend since the last invoice.
- **Tabs**, each with its own address (`/virtual-machines/:id/:tab`): Disks (default), Networking, Billing, Activity.

## Part 1 as built

- `catalog_regions.country_code` (ISO 3166-1 alpha-2, set by staff in Admin → Catalog → Regions, stored upper case) and
  `catalog_images.icon_path` (PNG or WebP uploaded in Admin → Catalog → Images; no SVG, which could carry script).
  The machine JSON carries `region.country_code` and `image.icon_url`.
- Flags come from `flag-icons` (MIT, every country): the bundle holds each flag's URL and the browser loads only the one
  shown. An image without an icon shows its first letters (blue for Windows).

## Part 2 (next): metrics

The simulated CloudStack reports CPU, memory, disk and network figures per machine as CloudStack does
(`listVirtualMachinesMetrics` / usage history); the portal keeps a history. Then: *Usage now* bars in the side panel and a
**Metrics** tab (first) with four charts (CPU, memory, disk read/write, network in/out) and a time range (1 h, 24 h, 7 d,
30 d). Snapshots, a console and settings tabs come with their own features.
