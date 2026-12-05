import { api } from '@/lib/api'

/** Kubernetes clusters (docs/KUBERNETES.md): CloudStack Kubernetes Service through the portal's API. */
export type ClusterStatus = 'provisioning' | 'running' | 'stopping' | 'stopped' | 'starting' | 'scaling' | 'upgrading' | 'deleting' | 'deleted' | 'failed' | 'alert'

export interface ClusterNode { id: string; name: string; role: 'control' | 'etcd' | 'worker'; state: string; private_ip: string | null; joined_at: string; disk_gb: number | null }
export interface ClusterEvent { action: string; outcome: 'requested' | 'succeeded' | 'failed'; message: string | null; at: string }

export interface Cluster {
  id: string
  name: string
  status: ClusterStatus
  pending_operation: string | null
  busy: boolean
  region: { id: string; name: string | null; country_code?: string | null }
  version: { id: string; name: string | null; semantic_version?: string | null }
  plan: { id: string; name: string | null; cpu: number | null; memory_mb: number | null }
  control_nodes: number
  ha: boolean
  workers: number
  autoscaling: { min: number; max: number } | null
  ssh_key: string | null
  public_ip: string | null
  endpoint: string | null
  failure_message: string | null
  project_id: string | null
  created_at: string
  ready_at: string | null
  /** At its current size, from the prices it is billed at (null: not billed, or prices unavailable). */
  cost?: ClusterCost | null
  // On the cluster's own page:
  nodes?: ClusterNode[]
  events?: ClusterEvent[]
  node_disk_gb?: number | null
  upgrades?: { id: string; name: string }[]
}

/** A cluster's cost: each part's hourly rate × quantity; with autoscaling, the cost at its minimum and maximum workers. */
export interface ClusterCost {
  currency: string
  per_hour: string
  per_month: string
  parts: { part: 'cluster' | 'nodes' | 'disks' | 'public_ipv4'; quantity: number; unit: string; rate: string }[]
  autoscaling: { min_workers: number; max_workers: number; min_per_hour: string; max_per_hour: string; min_per_month: string; max_per_month: string } | null
}

export interface ClusterVersion { id: string; name: string; min_cpu: number; min_memory_mb: number; supports_ha: boolean; supports_autoscaling: boolean }
export interface ClusterOptions {
  regions: { id: string; name: string; country_code: string | null; versions: ClusterVersion[]; plans: { id: string; name: string; cpu: number; memory_mb: number; disk_gb: number; price_per_hour?: { amount: string; currency: string } | null }[] }[]
  max_workers: number
}
export interface ClusterEstimate { currency: string; per_month: string; per_hour: string; nodes: number; node_disk_gb: number }

export interface ClusterRules {
  public_ip: string | null
  firewall: { protocol: string; start_port: number | null; end_port: number | null; cidrs: string }[]
  port_forwarding: { protocol: string; public_start: number; public_end: number; private_start: number; private_end: number; virtual_machine_name: string | null }[]
  load_balancing: { name: string; algorithm: string; protocol: string; public_port: number; private_port: number; nodes: string[] }[]
}

export interface NewCluster {
  name: string; region_id: string; kubernetes_version_id: string; size_id: string; workers: number; ha: boolean
  autoscaling: boolean; min_workers: number | null; max_workers: number | null; ssh_key_id: string | null; node_disk_gb: number | null; project_id: string | null
}

const base = (org: string) => `/api/v1/organizations/${org}/kubernetes`

export const kubernetesApi = {
  clusters: async (org: string) => (await api.get<{ data: Cluster[] }>(base(org))).data.data,
  cluster: async (org: string, id: string) => (await api.get<{ data: Cluster }>(`${base(org)}/${id}`)).data.data,
  options: async (org: string) => (await api.get<{ data: ClusterOptions }>(`${base(org)}/options`)).data.data,
  estimate: async (org: string, body: { region_id: string; size_id: string; workers: number; ha: boolean; node_disk_gb: number | null }) =>
    (await api.post<{ data: ClusterEstimate }>(`${base(org)}/estimate`, body)).data.data,
  create: async (org: string, body: NewCluster) => (await api.post<{ data: Cluster }>(base(org), body)).data.data,
  act: async (org: string, id: string, action: 'start' | 'stop') => (await api.post<{ data: Cluster }>(`${base(org)}/${id}/${action}`)).data.data,
  destroy: async (org: string, id: string, confirmName: string) => (await api.delete<{ data: Cluster }>(`${base(org)}/${id}`, { data: { confirm_name: confirmName } })).data.data,
  scale: async (org: string, id: string, body: { workers?: number | null; size_id?: string | null; remove_node_ids?: string[] }) =>
    (await api.post<{ data: Cluster }>(`${base(org)}/${id}/scale`, body)).data.data,
  autoscaling: async (org: string, id: string, body: { enabled: boolean; min_workers?: number | null; max_workers?: number | null }) =>
    (await api.post<{ data: Cluster }>(`${base(org)}/${id}/autoscaling`, body)).data.data,
  upgrade: async (org: string, id: string, versionId: string) => (await api.post<{ data: Cluster }>(`${base(org)}/${id}/upgrade`, { kubernetes_version_id: versionId })).data.data,
  /** A node's console: a short-lived URL. */
  nodeConsole: async (org: string, id: string, node: string) => (await api.post<{ data: { url: string } }>(`${base(org)}/${id}/nodes/${node}/console`)).data.data.url,
  rules: async (org: string, id: string) => (await api.get<{ data: ClusterRules }>(`${base(org)}/${id}/rules`)).data.data,
  /** Saves the kubeconfig (fetched with the session, never a token in a URL). */
  downloadKubeconfig: async (org: string, id: string, name: string) => {
    const blob = (await api.get<Blob>(`${base(org)}/${id}/kubeconfig`, { responseType: 'blob' })).data
    const url = URL.createObjectURL(blob)
    Object.assign(document.createElement('a'), { href: url, download: `${name}.kubeconfig` }).click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  },
}

/** kubectl for the cluster's version, from the Kubernetes project's downloads (dl.k8s.io). */
export function kubectlDownloads(version: string): { label: string; url: string; note?: string }[] {
  const v = `v${version.replace(/^v/, '')}`
  const base = `https://dl.k8s.io/release/${v}/bin`
  return [
    { label: 'Linux', url: `${base}/linux/amd64/kubectl`, note: 'x86-64' },
    { label: 'macOS', url: `${base}/darwin/arm64/kubectl`, note: 'Apple silicon' },
    { label: 'macOS', url: `${base}/darwin/amd64/kubectl`, note: 'Intel' },
    { label: 'Windows', url: `${base}/windows/amd64/kubectl.exe`, note: 'x86-64' },
  ]
}

export const costPartLabel: Record<string, string> = { cluster: 'Cluster', nodes: 'Nodes', disks: 'Node disks', public_ipv4: 'Public IPv4' }

export const nodeCount = (c: Pick<Cluster, 'control_nodes' | 'workers'>) => c.control_nodes + c.workers
export const roleLabel: Record<string, string> = { control: 'Control plane', etcd: 'etcd', worker: 'Worker' }
export const actionLabel: Record<string, string> = { create: 'Created', start: 'Started', stop: 'Stopped', delete: 'Deleted', scale: 'Scaled', autoscale: 'Autoscaling changed', upgrade: 'Upgraded', console: 'Console opened' }
