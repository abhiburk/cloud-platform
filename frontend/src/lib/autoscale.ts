import { api } from '@/lib/api'
import type { Money } from '@/lib/onboarding'

/** Autoscale groups (docs/MACHINE_AUTOSCALING.md), as CloudStack's form has them. */
export type Operator = 'EQ' | 'GT' | 'LT' | 'GE' | 'LE'
export interface Condition { counter_id: string; counter_name?: string; operator: Operator; threshold: number }
export interface Policy { action: 'ScaleUp' | 'ScaleDown'; name: string; duration_seconds: number; quiet_seconds: number; conditions: Condition[] }
export interface Counter { id: string; name: string; source: string }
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
  ssh_key_names: string | null
  boot_disk_gb: number | null
  min_members: number
  max_members: number
  member_count: number
  interval_seconds: number
  expunge_grace_seconds: number
  policies: Policy[]
  affinity_group_ids: string[]
  has_user_data: boolean
  members: GroupMember[] | null
  cost: GroupCost | null
  ready_at: string | null
  created_at: string
}
export interface AutoscaleNetwork {
  id: string; name: string; kind: 'isolated' | 'vpc_tier'; project_id: string | null; cidr: string | null; region: { id: string; name: string }
  load_balancers: { id: string; name: string; address: string | null; public_port: number; private_port: number; algorithm: string; public_ip_id: string }[]
  counters: Counter[]
}
export interface AutoscaleOptions { networks: AutoscaleNetwork[]; max_members: number; default_disk_gb: number }
export interface GroupBounds { min_members: number; max_members: number; interval_seconds: number; policies: Policy[] }
export interface NewGroup extends GroupBounds {
  name: string
  project_id: string | null
  region_id: string
  image_id: string
  size_id: string
  boot_disk_gb: number | null
  network_id: string
  load_balancer_id: string
  ssh_key_ids: string[]
  affinity_group_ids: string[]
  user_data: string | null
  expunge_grace_seconds: number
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

export const operatorText: Record<Operator, string> = { GT: 'Greater than', GE: 'Greater than or equal to', LT: 'Less than', LE: 'Less than or equal to', EQ: 'Equal to' }
export const operatorSign: Record<Operator, string> = { GT: '>', GE: '≥', LT: '<', LE: '≤', EQ: '=' }

/** A new policy: scale up on CPU above 70 %, or down below 30 %, held 2 minutes, then 5 minutes' quiet. */
export function newPolicy(action: Policy['action'], counters: Counter[], n = 1): Policy {
  const cpu = counters.find((c) => c.source.toUpperCase() === 'CPU') ?? counters[0]
  const up = action === 'ScaleUp'
  return { action, name: `${up ? 'scale-up' : 'scale-down'}-${n}`, duration_seconds: up ? 120 : 300, quiet_seconds: 300,
    conditions: [{ counter_id: cpu?.id ?? '', operator: up ? 'GT' : 'LT', threshold: up ? 70 : 30 }] }
}

/** "VM CPU - average percentage > 70" */
export const conditionText = (c: Condition, counters: Counter[] = []) => `${c.counter_name ?? counters.find((k) => k.id === c.counter_id)?.name ?? c.counter_id} ${operatorSign[c.operator]} ${c.threshold}`
