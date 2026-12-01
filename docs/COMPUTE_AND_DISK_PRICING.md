# Compute and disk priced separately (plan 2026-12-01; D1 and D2 built)

Today a size (Starter: 1 vCPU, 2 GB, **40 GB disk**, ₹1.50/h) sells CPU, memory and the boot disk as one price. A disk
can grow but never shrink, so a machine could never move to a smaller size without losing disk. CloudStack keeps them
apart, and so will we.

## CloudStack's model

| CloudStack | What it is | Portal |
|---|---|---|
| Compute offering | vCPU + RAM only | **Size** (priced per hour / month / year) |
| ROOT volume | the boot disk, made from the template; `deployVirtualMachine rootdisksize=` sets its size (≥ the template's minimum); `resizeVolume` grows it (never shrinks) | **Boot disk**: chosen at create (GB), grown later |
| DATA volume + disk offering | extra disks | **Volumes** (exist today) |
| `scaleVirtualMachine` / `changeServiceForVirtualMachine` | change the compute offering (stopped, or live with dynamic scaling) | **Resize** a machine, up or down |
| Usage: running VM, volume (per GB) | separate usage records | separate CloudBill resources |

## Decisions (recommended)

1. **Sizes become vCPU + RAM only.** New CloudBill offerings without disk; their price drops by the disk they used to
   include (e.g. Starter ₹1.50/h with 40 GB → about ₹1.06/h + 40 GB × ₹0.011). Staff set the final prices in the
   admin, as today.
2. **The boot disk is a volume.** Created with the machine (type `root`), at the volume price (₹0.011 per GB-hour, or
   the SSD term price per GB on monthly/yearly machines — the machine's cycle), registered in CloudBill as
   `storage.volume`. Size chosen on the create page: from the image's minimum (Linux 20 GB, Windows 40 GB) to 2,000 GB,
   default 40 GB. It cannot be detached or deleted on its own: it goes when the machine is destroyed.
3. **Create machine** gets a *Boot disk* slider and an *Extra volumes* list ("Add a volume": size, created and attached
   with the machine — today's volume flow, in the same order). The summary prices each part from CloudBill.
4. **Grow the boot disk** from the machine page (any time; grow only, as CloudStack). **Resize the machine** to
   another size, up or down (it must be stopped, as CloudStack without dynamic scaling); CloudBill gets an
   offering change (prorated, ADR-0049 §6).
5. **Existing machines keep their combined price** until destroyed (their CloudBill offering stays); only new machines
   use the split. Old sizes stay hidden from new orders.

## Slices

| Slice | Scope |
|---|---|
| D1 ✓ | simulator: compute offerings without disk, `rootDiskGb` on deploy, ROOT volumes; catalog sizes without disk + new prices; boot disk volume billed per GB; create page: boot disk + extra volumes |
| D2 ✓ | grow boot disk and volumes; resize machine (stopped) up or down, with CloudBill offering change |

## D1 as built

- **Simulator:** compute offerings `c1-2`, `c2-4`, `c4-8`, `c8-16`, `m8-32` have no disk; `DeployVirtualMachine::rootDiskGb`
  makes a ROOT volume (device 0, at least the template's minimum), reported as `VirtualMachine::rootVolumeId`; it cannot
  be detached and is destroyed with the machine. The old offerings (`starter` … `memory`, disk included) stay for
  existing machines; staff hid their sizes from new orders.
- **Order:** `boot_disk_gb` (from max(image minimum, `PLATFORM_MIN_BOOT_DISK_GB` = 20) to 2,000) and `volumes` (up to 4
  sizes, 10–2,000 GB). Each disk is priced as a volume on the machine's cycle; all of it is in the estimate, the wallet
  check and the storage limit (boot disks count). Nothing is created or billed before the machine runs.
- **When it runs** (`MachineDeployed`): Storage records the boot disk (`volumes.kind = boot`, `/dev/vda`, attached,
  billed as `storage.volume` from then) and creates and attaches the ordered volumes. Destroyed (`MachineDestroyed`): the
  boot disk is deleted and its billing ends; data volumes stay, detached.
- **CloudBill (local):** offerings `compute.std.<size>` (hourly, meter `compute.instance.hours`) and `.term` (monthly,
  annual): Starter ₹1.06/h · ₹679/mo, Basic ₹2.56 · ₹1,679, Standard ₹5.12 · ₹3,359, Performance ₹10.24 · ₹6,719,
  Memory ₹12.80 · ₹8,399 (yearly = 10 months).
- **Portal:** Size cards show vCPU and memory; a *Disks* section (boot disk slider, extra volumes); the summary lists
  them; machines, the machine page and volume lists show the boot disk (no detach or delete on it).

## D2 as built

- **Provider:** `resizeVolume(id, sizeGb)` (grow only, a ready volume, attached or not) and
  `scaleVirtualMachine(id, offering)` (stopped machines; a machine with a ROOT volume only moves between offerings
  without a disk), both async jobs.
- **Grow a disk** (`POST /volumes/{volume}/resize {size_gb}`): boot or data, available or attached, larger only, within
  the storage limit; a fixed term needs the wallet to cover the new size's period. Status `resizing` until done; then
  CloudBill gets an `updated` event with the new `quantity` (event `resized:storage.volume:{id}:{gb}`, retried by
  `platform:volumes:sync` while `billed_size_gb` differs). A grown boot disk is the machine's disk size too.
- **Resize a machine** (`POST /virtual-machines/{virtual_machine}/resize {size_id}`): stopped, to an offered size without a
  disk, bigger or smaller, within the vCPU limit (and the wallet for a fixed term). Status `resizing`, then stopped on the
  new size; the machine's prices follow and CloudBill gets the offering change (and a per-vCPU licence's new quantity)
  through the versioned billing change, retried until accepted. Machines whose size includes a disk keep their size.
- **Portal:** *Grow…* on every disk (the only action on a boot disk); *Resize* on the machine page (sizes with their
  price, "stop the machine first" while running).
