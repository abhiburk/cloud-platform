# Machine autoscaling (autoscale groups)

Status: **in progress (2026-12-06).** A2 of the plan in OPEN_ITEMS.md.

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

- **Compute → Autoscale groups**: groups as cards or a table (name, members now and min–max, load balancer address,
  status, cost).
- **Create**: region, network (offerings that support autoscaling), public IP (an extra IP of that network), the
  load balancer (public and private port, algorithm), the machine (fixed plan, image without a licence, SSH key,
  boot disk), **min and max members** (1–10), **scale up** when CPU or memory is above X % for N minutes, **scale
  down** when below Y % for M minutes, and the price as it changes.
- **Group page** (as a machine's): side panel (address, members, rules, cost) and tabs **Members** (each machine:
  state, IP, joined; a console), **Rules** (min/max, policies: edit), **Billing**, **Activity**; actions **Pause /
  Resume** scaling, **Delete** (members destroyed; typed name).
- Limits: the members count as machines, vCPU and memory at the **maximum** (it may grow that far); groups per
  organization (`compute.autoscale_groups`, default 3).

## Billing (CloudBill, hourly)

Each member is billed as a machine on the group's plan (`compute.instance` under the member's id) and, for plans
without a disk, its boot disk (`storage.volume`, GB), from when it joins until it is destroyed: exactly the machines
the group ran, as Kubernetes nodes. The load balancer is billed as any load balancer (Cloud services → Load
balancers). No group fee.

## Steps

| # | What |
|---|---|
| 1 ✓ | Connector + simulator: counters, conditions, policies, profile, group (create, enable, disable, update, delete), members. |
| 2 ✓ | Data, sync and the API: groups, members joining and leaving, limits, tasks, activity. |
| 3 ✓ | Billing: members (and boot disks) from when they join; prices; a simulated load for development. |
| 4 ✓ | Portal: list, create, group page, actions. |
| 5 | Docs, end-to-end step, live QA check where capacity allows. |
