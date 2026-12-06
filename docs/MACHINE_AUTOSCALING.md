# Machine autoscaling (autoscale groups)

Status: **built (2026-12-06).** A2 of the plan in OPEN_ITEMS.md.

## Research (QA, CloudStack 4.21, Domain Admin keys, 2026-12-06)

- **Commands available:** `listCounters`, `createCondition`, `createAutoScalePolicy`, `createAutoScaleVmProfile`,
  `createAutoScaleVmGroup`, `enable`/`disable`/`update`/`deleteAutoScaleVmGroup`, `listAutoScaleVmGroups`.
- **Counters** (the virtual router's): average **CPU %** and average **memory %** of the group's machines. Others
  need a NetScaler (not offered).
- **Networks:** an isolated network or VPC tier whose offering's load balancer is the virtual router with
  `VmAutoScaling=true` (QA: the default isolated offering with source NAT, the VPC tier offering).
- A group balances a **load balancer rule** (public IP and port → the members' port) and creates members from a
  **VM profile** (zone, plan, template, network, SSH key), between a **minimum and maximum**; **policies** scale up
  or down when their **conditions** (counter, operator, threshold) hold for a **duration**, then wait a **quiet
  time**. Members are ordinary machines CloudStack creates and destroys in the account.

## What customers get

- **Compute → Autoscale groups** (also in Quick create): groups as cards or a table (machines now of min–max, the
  load balancer's address, what it costs now).
- **Create**: a ready isolated network or VPC tier, a public IP of it without static NAT, the public port, the
  machines' port and the balancing; a fixed plan (with its hourly price), an image without a licence, a boot disk
  for plans without one, an SSH key; minimum and maximum machines (1–10); **add a machine** when the average CPU or
  memory is above X % for N minutes, **remove one** when below Y % for M minutes; the price at the minimum and
  maximum. A yellow note says to keep data off the machines (they come and go).
- **Group page** (as a machine's): toolbar with Refresh, then **Pause / Resume**, ⋯ **Delete** (typed name; its
  machines are destroyed, its load balancer removed); side panel (address, details, cost now and at min/max, spend
  since the last invoice); tabs **Machines** (each member's state, private IP, when it joined, a console; those
  removed in the last 7 days), **Rules** (size and rules, saved together), **Billing**.
- **Limits**: `compute.autoscale_groups` (3 per tier); a group's machines count as machines, vCPUs and memory at its
  **maximum**, since it may grow that far.

## How it works

- **Two steps.** Create makes the group's load balancer at once (`LoadBalancers::create` with no machines: an
  ordinary one, billed as such). `platform:autoscale:sync` (every minute) waits for it to be active, then makes the
  group in the cloud: two conditions (the virtual router's CPU or memory counter), the scale-up and scale-down
  policies, the machine profile (zone, offering, template; network, SSH key pair and root disk as
  `otherdeployparams`) and the group, waiting for each job. Pieces made before a failure are removed. The create is
  claimed in one statement, so two syncs never make it twice; one that died midway fails after 15 minutes.
- **Members.** The same sync reads the group's machines (`listVirtualMachines autoscalevmgroupid=…`): new ones join
  (`autoscale_members`), missing ones are marked removed. It also mirrors Pause (disabled) from the cloud.
- **Changes** (rules, pause/resume, delete) run after the response (`Background::run`); the group shows Updating or
  Deleting meanwhile, and a failure is kept on the group. CloudStack changes a group only while disabled, so an edit
  disables it, updates conditions, policies and the group, then enables it again.
- **Delete** removes the group with `cleanup=true` (its machines are destroyed), then its policies, conditions and
  profile, then the load balancer.
- **Development**: the simulator keeps groups in `sim_autoscale_groups`, starts the minimum at once, and
  `platform:simulator:autoscale` (every 15 minutes, local only) moves active simulated groups' machines between
  their minimum and maximum, as load would (logged in `storage/logs/autoscale-simulation.log`).

## Billing (CloudBill, hourly)

Each member is registered as a machine on the group's plan (`compute.instance`, the plan's hourly offering) and, for
plans without a disk, its boot disk (`storage.volume`, GB), **under the member's id**, from when it joined until it
was removed (`AutoscaleBilling`, run by the sync, retried until CloudBill has it). The bill is exactly the machines
the group ran, hour by hour. The load balancer is billed as any load balancer (Cloud services → Load balancers).
There is no group fee.

- Costs/spend: a member's charges add up under its group (kind `autoscale`).
- Subscriptions: one line per group ("2–4 machines · Starter"), ending when its last machine's billing ends.
- The API's `cost` (CloudBill's quote for the account): a machine (and its disk) an hour, the group now, and at its
  minimum and maximum, an hour and about a month (730 h).

## API

`/api/v1/organizations/{org}/autoscale-groups`: `GET options`, `GET` (list), `POST` (create, needs billing ready),
`GET {id}` (with members), `PUT {id}` (size and rules), `POST {id}/pause|resume`, `DELETE {id}` (`confirm_name`),
`POST {id}/members/{member}/console`.

## Steps

| # | What |
|---|---|
| 1 ✓ | Connector + simulator: counters, conditions, policies, profile, group (create, enable, disable, update, delete), members. |
| 2 ✓ | Data, sync and the API: groups, members joining and leaving, limits, tasks, activity. |
| 3 ✓ | Billing: members (and boot disks) from when they join; prices; a simulated load for development. |
| 4 ✓ | Portal: list, create, group page, actions. |
| 5 ✓ | Docs; live QA check (see below). |

## Live QA check (CloudStack 4.21, 2026-12-06)

Run at the connector level in an organization's account (a fresh network, IP and load balancer, all removed after):
the group was created in about 10 s; its machine (QA Small, Debian 12) joined and ran within about 40 s; rules read back
as sent; a change of size and of metric (CPU → memory) applied; pause/resume and delete worked; nothing was left.
What the check taught:

- The conditions and the VM profile must be created in the **load balancer's account** (else "belong to different
  accounts"): `createCondition` and `createAutoScaleVmProfile` get the organization's account or project.
- A Domain Admin lists another account's machines only with `listall=true`.
- A condition's counter can't be changed: a new metric means a new condition swapped into the policy.
- The portal's QA networks from before the daily QA reset no longer exist in the cloud; `platform:cloud:reconcile`
  marks them gone. A load balancer on such an IP fails with "invalid IP address ID".
