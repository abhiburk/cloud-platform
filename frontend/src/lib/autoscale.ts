import { api } from '@/lib/api'
import type { Money } from '@/lib/onboarding'

/** Autoscale groups (docs/MACHINE_AUTOSCALING.md). */
export interface ScaleRule { metric: 'cpu' | 'memory'; threshold: number; minutes: number; text?: string }
export interface GroupCost { currency: string; per_machine_hour: string; per_hour: string; per_month: string; min_per_hour: string; max_per_hour: string; min_per_month: string; max_per_month: string }
export interface GroupMember { id: string; name: string; state: string; private_ip: string | null; joined_at: string; removed_at: string | null }
export interface AutoscaleGroup {
  id: string
  name: string
  status: 'creating' | 'active' | 'paused' | 'updating' | 'deleting' | 'deleted' | 'failed'
  pending_operation: string | null
  busy: boolean
  failure_message: string | null
  project_id: string | null
  region: { id: string; name: string }
  network: { id: string; name: string }
  address: string | null
  public_ip_id: string
  load_balancer: { id: string; public_port: number; private_port: number; algorithm: string; status: string } | null
  plan: { id: string; name: string; cpu: number; memory_mb: number; disk_gb: number }
  image: { id: string; name: string }
  ssh_key_name: string | null
  boot_disk_gb: number | null
  min_members: number
  max_members: number
  member_count: number
  scale_up: ScaleRule & { text: string }
  scale_down: ScaleRule & { text: string }
  members: GroupMember[] | null
  cost: GroupCost | null
  ready_at: string | null
  created_at: string
}
export interface AutoscaleOptions {
  networks: { id: string; name: string; project_id: string | null; region: { id: string; name: string }; public_ips: { id: string; address: string | null }[] }[]
  plans: { id: string; name: string; cpu: number; memory_mb: number; disk_gb: number; region_ids: string[]; price_per_hour: Money | null }[]
  images: { id: string; name: string; os_family: string; min_disk_gb: number; region_ids: string[] }[]
  max_members: number
  default_disk_gb: number
}
export interface GroupBounds { min_members: number; max_members: number; scale_up: ScaleRule; scale_down: ScaleRule }
export interface NewGroup extends GroupBounds {
  name: string
  project_id: string | null
  network_id: string
  public_ip_id: string
  public_port: number
  private_port: number
  algorithm: 'roundrobin' | 'leastconn' | 'source'
  size_id: string
  image_id: string
  ssh_key_id: string | null
  boot_disk_gb: number | null
}

const base = (org: string) => `/api/v1/organizations/${org}/autoscale-groups`

export const autoscaleApi = {
  options: async (org: string) => (await api.get<{ data: AutoscaleOptions }>(`${base(org)}/options`)).data.data,
  list: async (org: string) => (await api.get<{ data: AutoscaleGroup[] }>(base(org))).data.data,
  get: async (org: string, id: string) => (await api.get<{ data: AutoscaleGroup }>(`${base(org)}/${id}`)).data.data,
  create: async (org: string, body: NewGroup) => (await api.post<{ data: AutoscaleGroup }>(base(org), body)).data.data,
  update: async (org: string, id: string, body: GroupBounds) => (await api.put<{ data: AutoscaleGroup }>(`${base(org)}/${id}`, body)).data.data,
  act: async (org: string, id: string, action: 'pause' | 'resume') => (await api.post<{ data: AutoscaleGroup }>(`${base(org)}/${id}/${action}`)).data.data,
  destroy: async (org: string, id: string, confirmName: string) => (await api.delete<{ data: AutoscaleGroup }>(`${base(org)}/${id}`, { data: { confirm_name: confirmName } })).data.data,
  console: async (org: string, id: string, member: string) => (await api.post<{ data: { url: string } }>(`${base(org)}/${id}/members/${member}/console`)).data.data.url,
}

export const metricText = { cpu: 'CPU', memory: 'Memory' } as const
