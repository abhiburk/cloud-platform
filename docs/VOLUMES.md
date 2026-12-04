# Volumes (slice 3c)

Storage is a module of its own; it talks to the cloud through Infrastructure and to CloudBill through Billing, and
follows the same rules as machines (docs/MACHINES.md).

Extra public IPs were built and then taken out (2026-12-01): in CloudStack, public addresses belong to a guest network
(acquired on the network, then pointed at machines with static NAT or port forwarding), so they come with the
networking slice, together with the machine's own address.

## Volumes

```
order ─► checks ─► provider createVolume ─► available ─► (attach, if ordered with a machine) ─► attached
available ⇄ attached (attach / detach, same region, running or stopped machine)
available ─► deleting ─► deleted
```

- 10–2,000 GB, in one region; attaches to at most one machine there (shown inside it as /dev/vdb, /dev/vdc…).
- **Billed while it exists, attached or not**: registered with CloudBill (`storage.volume`, quantity = GB) once the
  disk exists, terminated when deleted. A failed create is never billed.
- **Storage class** (SSD, HDD…; admin → Catalog → Storage classes): chosen on Create volume among the classes with a
  disk offering in the region (the region's first by default); the volume is created with that offering and billed
  with the class's prices.
- **Storage plans and volume sizes.** A *storage plan* (admin → Products → Storage plans; code: storage class, `kind volume`) is a kind of disk (SSD, HDD, NVMe…) with its per-GB price and a custom-size disk offering per region: customers pick any size. A *volume size* (Storage plans → Volume sizes; code: `VolumePlan`) is a ready-made size of a storage plan.
- **Volume sizes** (admin → Products → Storage plans → Volume sizes): fixed sizes of a storage class ("SSD 50 GB"), each mapped per region
  to a fixed-size CloudStack disk offering (Suggest matches picks the offering of that size). Create volume shows the
  class's plans and "Custom size"; a plan's volume is made with the plan's offering and priced as its class per GB.
- **Resize** (grow only): to a larger plan of its class (CloudStack `changeOfferingForVolume` with the plan's offering),
  or to a larger custom size (a plan's volume moves to the class's custom-size offering with the size; a custom one is
  `resizeVolume`d). Not to another storage class (that would change its price).
- **Recurring snapshots** (volume menu → Recurring snapshots…): CloudStack snapshot policies, one per interval (hourly at
  a minute; daily at a time; weekly on a weekday; monthly on day 1–28), in a timezone, keeping the newest 1–8. CloudStack
  takes them; `platform:volumes:sync` (every minute) and opening the dialog record each as a snapshot (`schedule_id`),
  billed per GB-hour like a manual one (`storage.snapshot`), and end those CloudStack rotated out (billing stops).
  Deleting a schedule keeps the snapshots it took. Creating one needs the wallet to cover a snapshot, like a manual one.
- **Volume from a snapshot** (Snapshots → Volumes → Create volume; `POST /snapshots/{id}/volume {name}`): CloudStack
  `createVolume snapshotid=`, a new volume of the snapshot's size and its volume's storage class, region, project and
  cloud account, billed (hourly) as a new volume from when it exists.
- **Only what a Domain Admin may do** (the connection's role): no rename or delete protection (`updateVolume` is
  root-only) and no snapshot download (`extractSnapshot` is root-only).
- **Billing**: Hourly (per GB-hour on `storage.volume.hours`), Monthly or Yearly (the fixed-term offering, per GB),
  chosen in the order summary, like machines. Prices come from the "SSD block storage" option (admin → Catalog →
  Options and licences, priced per GB).
- Only a detached volume can be deleted.
- **Limit**: total GB per organization (`PLATFORM_MAX_VOLUME_GB`, 2,000 by default; staff: Change limits).

## When a machine is destroyed

The provider detaches its volumes. Compute raises `MachineDestroyed`; Storage listens and marks them available. They
**keep being billed** until deleted (the portal says so in the destroy dialog and on the machine page).

## Jobs and billing

Like machines: provider jobs settle when a record is read and every minute (`platform:volumes:sync`); CloudBill calls
carry deterministic event ids and are retried until they succeed. The machine page lists volumes on their way to it
(created with "attach to"), so reading it moves them on. *Shortcut:* billing starts when the portal settles the job (up to a minute late when nobody is
watching), in the customer's favour.

## API (Laravel resource routes)

| | |
|---|---|
| `GET /organizations/{org}/volumes[?virtual_machine_id=]` | list + storage in use |
| `POST /organizations/{org}/volumes` (`billing.ready`) | create `{name, region_id, size_gb, billing_cycle, virtual_machine_id?}` |
| `POST /organizations/{org}/volumes/estimate` | CloudBill's total for a size and billing |
| `GET /organizations/{org}/volumes/{volume}` | one volume |
| `POST …/volumes/{volume}/attach` `{virtual_machine_id}`, `POST …/volumes/{volume}/detach` | |
| `DELETE …/volumes/{volume}` | delete (detached only) |

Portal pages: `/volumes`, `/volumes/create` (`?virtual_machine=` preselects the machine, as the machine page's "Add a
volume" does). Volumes and machines share one list style: cards with the same status badge, filter tabs and a "⋯"
actions menu; detach and delete ask first.

## Not yet

Changing a volume's billing later and snapshots (docs/OPEN_ITEMS.md). Volumes grow; they never shrink.

## Machine snapshots with memory

`POST /snapshots` with `virtual_machine_id` and `snapshot_memory: true` (running machines only) also keeps the
machine's memory (CloudStack's `snapshotmemory`). Its size, and so its per-GB price, adds the machine's RAM; reverting
to it (while stopped) resumes the machine running. The machine page takes either kind from More: "Snapshot machine…"
(with the memory switch while running) or "Snapshot a disk…" (its own disks only).

## Backups page

Storage → Backups (`GET /backups`) lists every backup of the organization's machines (the member's projects), newest
first. From a ready backup: **Restore** (the machine stopped; its disks go back), **Restore volume** (`GET
/backups/{id}/disks`, then `POST /backups/{id}/restore-volume {volume_id, virtual_machine_id}`: CloudStack
`restoreVolumeFromBackupAndAttachToVM`, one disk of the backup becomes a new volume attached to a running or stopped
machine of the same region and cloud project; when the job ends Storage records it (`Volumes::adopt`) in the region's
first storage class, billed hourly from then), and **Delete**. Backups are turned on per machine (its Backups tab).

*Not built:* a new machine from a backup (`createVMFromBackup`): it is a machine order (size, network, prices,
licences) and belongs in Create machine as another source, later.
