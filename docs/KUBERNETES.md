# Kubernetes clusters

Status: **built (2026-12-06).** Steps 1–7 ✓. CloudStack Kubernetes Service (CKS), CloudStack 4.21–4.23, through the connection's
Domain Admin keys. Billing in CloudBill (ADR-0064): the platform publishes what it measures, staff price it.

## Research

**The API** (Kubernetes Service section, API reference 4.23). Checked on QA with the connection's Domain Admin keys
(`listApis name=…`, 2026-12-05):

| Command | Domain Admin | Used for |
|---|---|---|
| `listKubernetesSupportedVersions` | ✓ | versions offered (staff choose which to sell) |
| `createKubernetesCluster` (async) | ✓ | create: name, zone, version, worker plan (`serviceofferingid`, or per node type with `nodeofferings`), `size`, `controlnodes` (HA: 3), `keypair`, `networkid`, `noderootdisksize`, `etcdnodes` |
| `listKubernetesClusters` | ✓ | state, endpoint, `virtualmachines`, network, public IP, versions, sizes |
| `startKubernetesCluster` / `stopKubernetesCluster` (async) | ✓ | start / stop |
| `scaleKubernetesCluster` (async) | ✓ | workers (`size`), worker plan (`serviceofferingid`), remove chosen nodes (`nodeids`), autoscaling (`autoscalingenabled`, `minsize`, `maxsize`) |
| `upgradeKubernetesCluster` (async) | ✓ | to a newer version |
| `getKubernetesClusterConfig` | ✓ | the kubeconfig (Access tab: download) |
| `deleteKubernetesCluster` (async) | ✓ | delete (its VMs, and the network and IP CloudStack made for it) |
| `addNodesToKubernetesCluster`, `removeNodesFromKubernetesCluster`, `add/removeVirtualMachinesToKubernetesCluster` | ✓ | external / ExternalManaged clusters: **not offered** (CloudManaged only) |
| `updateKubernetesClusterAffinityGroups` | ✗ | not offered |
| `addKubernetesSupportedVersion` | ✗ (root) | staff add versions in CloudStack as root; the admin lists them |

There is **no update/rename command**: "Edit" covers what CKS can change on a running cluster (workers, worker plan,
autoscaling, version). Name, HA and the SSH key are chosen at create.

**What a cluster is made of** (as the CloudStack UI shows it): control-plane and worker VMs; an isolated network
(made for it unless one is chosen); a public IP (source NAT) with firewall rules for the API (6443) and SSH to the
nodes, port-forwarding rules (SSH 2222+ to each node), and with HA a load-balancer rule (6443 across control nodes).
The CloudStack UI's cluster page has tabs **Details, Access (kubeconfig, kubectl, dashboard), Instances, Firewall,
Port forwarding, Load balancing**: the portal's cluster page has the same.

**QA:** one version, 1.26.0 (needs 2 vCPU and 2 GB per node, HA and autoscaling supported). QA's zone fits only
≈1 GB machines, which is why `k8s-1` failed to provision its node VM; a live end-to-end check needs a zone with room
(or the test runs against the simulator only).

## What customers get

- **Kubernetes** in the menu (Containers): clusters list (name, version, state, nodes, region, created).
- **Create** (like Create machine): name, region, version, worker plan (compute plans ≥ the version's minimum
  vCPU/memory), workers (1–N), **HA** (3 control nodes instead of 1), **autoscaling** (min/max workers), SSH key pair,
  network (new, or an existing isolated network), node disk size; the price shown as it changes (control plane +
  nodes × plan + IP).
- **Cluster page**, tabs as CloudStack's:
  - **Overview:** state, version, endpoint, control nodes, workers (min–max when autoscaling), plan, network, IP, created; billing summary.
  - **Access:** download kubeconfig, kubectl how-to, dashboard instructions, SSH to nodes (IP:port, user `cloud`).
  - **Instances:** every node VM (control/worker, state, IP, plan) with links where the portal knows them.
  - **Firewall, Port forwarding, Load balancing:** the rules on the cluster's IP (read; firewall editable like a public IP's).
  - **Activity:** create/scale/upgrade/start/stop history.
- **Actions:** Start, Stop, Scale (workers, worker plan, remove chosen nodes), Autoscaling (on/off, min/max),
  Upgrade version, Delete (typed confirmation). Task toasts as other resources.

## Billing (CloudBill, hourly)

| What | Offering (published) | Meter / quantity |
|---|---|---|
| Cluster fee | `cloud.kubernetes.cluster` (service `cloud.containers`), type `kubernetes.cluster` | `kubernetes.cluster.hours`, 1 per cluster |
| Each node (control and worker) | the cluster's compute plan, type `compute.instance` under the node's id | `compute.instance.hours`, 1 per node |
| Node disks (plans without a disk) | the region's storage class, type `storage.volume` under the node's id | `storage.volume.hours`, GB (default 30 GB) |
| The cluster's public IP | IPv4, type `network.ip_address` under the cluster's id | `network.ip_address.hours` |

- **As built:** the fee is priced in Cloud services → Kubernetes (`cluster_hour`: a priced item measured as
  "Kubernetes cluster hours"); unpriced, clusters have no fee. The prices are chosen at create (and the node price
  again when the plan changes) and checked with CloudBill; `KubernetesBilling` registers the fee and IP when the
  cluster first runs, each node (and disk) as it joins, ends each as it leaves, and moves nodes to a new plan
  (`change`). `platform:kubernetes:sync` retries anything CloudBill didn't take. `POST …/kubernetes/estimate` gives
  the price per hour and month for the Create form.
- A stopped cluster stays billed, as stopped machines do (its VMs, disks and IP stay reserved).
- Hourly only (autoscaling makes monthly terms meaningless); no "a year, paid monthly".
- Quotas: nodes count toward the organization's vCPU, memory and machine limits; a cluster counts as one cluster
  (new quota `kubernetes_clusters`, default 3).

## Admin

- **Cloud services → Kubernetes** per region (already declared): on/off, its price (`cluster_hour`).
- **Kubernetes versions** (Products): synced from the connection; staff choose which are offered, with minimum
  vCPU/memory shown; adding a version stays in CloudStack (root).
- Organization page → **Kubernetes** tab (clusters, nodes, status, failure reason); **Needs attention** counts
  failed clusters of the last 7 days.

## Steps (each tested and shipped on its own)

| # | What |
|---|---|
| 1 ✓ | Connector: the CKS commands, cluster/version objects; simulator support for tests. |
| 2 ✓ | Data + sync: `kubernetes_clusters`, nodes and resources discovered from CloudStack; versions synced; admin versions page. |
| 3 ✓ | Create / delete / start / stop through the API with quotas, tasks and emails (`kubernetes.ready`). |
| 4 ✓ | Scale, autoscaling, upgrade. |
| 5 ✓ | Billing: publishing the offerings and meters, registering the cluster, nodes, disks and IP; prices shown. |
| 6 ✓ | Portal: list, Create wizard, cluster page (Overview, Access, Instances, Firewall, Port forwarding, Load balancing, Activity), actions. |
| 7 ✓ | Docs, render checks, live QA check where capacity allows. |

## Decisions (recommended defaults; change any)

1. CloudManaged clusters only (no external nodes).
2. HA = 3 control nodes; chosen at create only (CKS can't change it later).
3. Worker plans: compute plans meeting the version's minimum; control nodes use the same plan.
4. New isolated network per cluster by default (option: an existing one).
5. Billing as above, hourly; the cluster fee priced per hour in CloudBill.
6. Quota: 3 clusters per organization by default.

## As built

**Turning it on (staff):** Cloud services → Kubernetes: switch it on and, for a fee, price `cluster_hour` with a
priced item measured as "Kubernetes cluster hours" (CloudBill offering `cloud.kubernetes.cluster`); without one,
clusters have no fee (nodes, disks and IP are still billed). Products → Kubernetes versions: switch on the versions
to offer (synced hourly from each cloud; "Sync from the clouds" for now). Node plans need an hourly price.

**API** (`/api/v1/organizations/{org}/kubernetes`, in the OpenAPI document):

| | |
|---|---|
| `GET /options` | per region: offered versions and the plans meeting their minimum |
| `POST /estimate` | price per hour and month for region, plan, workers, HA, node disk |
| `GET /`, `POST /` | list; create (`billing.ready`) |
| `GET /{cluster}` | details, nodes, activity, newer versions (`upgrades`) |
| `POST /{cluster}/start` · `/stop` · `DELETE /{cluster}` (typed name) | life cycle |
| `POST /{cluster}/scale` | `workers`, `size_id`, `remove_node_ids` |
| `POST /{cluster}/autoscaling` | `enabled`, `min_workers`, `max_workers` |
| `POST /{cluster}/upgrade` | `kubernetes_version_id` |
| `GET /{cluster}/rules` | firewall, port forwarding, load balancing on its IP (read only) |
| `GET /{cluster}/kubeconfig` | the kubeconfig file |
| `POST /{cluster}/nodes/{node}/console` | a node's console URL (short-lived; in the activity) |

**Code:** `modules/Kubernetes` (Clusters, ClusterScaling, ClusterSync, KubernetesBilling, KubernetesQuotas,
KubernetesVersions, TellClusterOwner); the connector's CKS calls in `CloudStackCloud`; the simulator's clusters in
`SimulatedCloudStack`. `platform:kubernetes:sync` every minute (`--versions` hourly). Portal: `views/kubernetes`,
`components/kubernetes/ClusterActions.vue`, `lib/kubernetes.ts`. Emails `kubernetes.ready`, `kubernetes.failed`.

**Nodes, their disks and the IP belong to the cluster:** they aren't listed as machines, volumes or public IPs
(actions there would break the cluster or bill a node twice). The Instances tab shows each node with its disk,
address, SSH port and a Console; scaling adds or removes nodes. The Access tab walks through kubeconfig → kubectl for
the cluster's version (Linux, macOS, Windows from dl.k8s.io) → commands, plus the dashboard and SSH.

**Pages (as machines'):** the list as cards or a table (filters, search, cost a month); the cluster page with a
toolbar, a side panel (Connect: endpoint, IP, kubeconfig · Details · Cost) and tabs Instances, Access, Billing,
Firewall, Port forwarding, Load balancing, Activity.

**What customers see about cost:** `cost` on each cluster (`KubernetesBilling::costs`, one CloudBill quote for a
page): each part's hourly rate × quantity (cluster, nodes, node disks in GB, IP), per hour and about a month, and
with autoscaling the cost a month at its minimum and maximum workers. The Billing tab adds what one more worker costs,
how a plan change bills, and spend since the last invoice from CloudBill, grouped under the cluster
(`Spend::owner`: the fee and IP under the cluster's id, nodes and disks under theirs), including nodes the autoscaler
has since removed. Invoices and the spend card link the cluster.

**Node plans need a fixed compute offering:** CloudStack's Kubernetes service refuses custom (dynamic) offerings,
so a plan mapped to CloudStack's "Custom Offering" in a region isn't offered for clusters there. In QA only the
"Kubernetes" plan (2 vCPU / 4 GB, QA Sim 1) is fixed.

**Trying it without a cloud (development):** `php artisan platform:simulator:install` adds a simulated CloudStack
(regions "Simulated Mumbai 1" and "Simulated Pune 1"), maps your plans, storage classes, network types and images
there, and offers its Kubernetes version. Clusters are ready about 8 s after each step. Turn the regions off when done.

**Checked live (QA, 2026-12-06):** versions sync (1.26.0: 2 vCPU / 2 GB, HA and autoscaling). Creating a cluster
needs a zone that fits 2 GB nodes: QA's doesn't (the same reason `k8s-1` failed), so create, scale and delete are
tested against the simulator.

