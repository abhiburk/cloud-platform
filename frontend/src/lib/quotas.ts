import { useQuery } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'

import { api } from '@/lib/api'

/** One limitable resource: use and limit in total, and regions with limits of their own (GET …/quotas). */
export interface QuotaResource {
  key: string
  label: string
  unit: 'count' | 'gb' | 'cores'
  group: string
  used: number
  /** null: no limit */
  limit: number | null
  source: 'tier' | 'override' | null
  regions: { region_id: string; region: string; used: number; limit: number; source: string }[]
}

export interface QuotaRequest {
  id: string
  resource: string
  region_id: string | null
  current_limit: number | null
  requested_limit: number
  reason: string
  status: 'pending' | 'approved' | 'declined' | 'withdrawn'
  decision_note: string | null
  decided_at: string | null
  created_at: string
}

export interface Quotas { tier: { code: string; name: string }; resources: QuotaResource[]; requests: QuotaRequest[] }

/** A project's use and own caps, with the organization's limits. */
export interface ProjectQuota { key: string; label: string; unit: QuotaResource['unit']; group: string; used: number; limit: number | null; project: { used: number; limit: number | null } }

const base = (org: string) => `/api/v1/organizations/${org}`
export const quotasApi = {
  get: async (org: string) => (await api.get<{ data: Quotas }>(`${base(org)}/quotas`)).data.data,
  project: async (org: string, project: string) => (await api.get<{ data: ProjectQuota[] }>(`${base(org)}/projects/${project}/quotas`)).data.data,
  setProject: async (org: string, project: string, limits: { resource: string; limit: number | null }[]) =>
    (await api.put<{ data: ProjectQuota[] }>(`${base(org)}/projects/${project}/quotas`, { limits })).data.data,
  request: async (org: string, body: { resource: string; region_id: string | null; requested_limit: number; reason: string }) =>
    (await api.post<{ data: QuotaRequest }>(`${base(org)}/quota-requests`, body)).data.data,
  withdraw: async (org: string, id: string) => (await api.delete<{ data: QuotaRequest }>(`${base(org)}/quota-requests/${id}`)).data.data,
}

/** The organization's limits and use, shared by the Limits page and the create pages (one request a minute). */
export function useQuotas(org: Ref<string | undefined>) {
  return useQuery({ queryKey: computed(() => ['quotas', org.value]), queryFn: () => quotasApi.get(org.value!), enabled: computed(() => !!org.value), staleTime: 60_000 })
}

/** "320 GB", "16", for an amount of a resource. */
export function quotaAmount(value: number, unit: QuotaResource['unit']): string {
  const n = value.toLocaleString('en-IN')
  return unit === 'gb' ? `${n} GB` : n
}

/** Share of a limit in use, 0–100 (no limit: 0). */
export function quotaShare(used: number, limit: number | null): number {
  if (limit === null) return 0
  if (limit === 0) return used > 0 ? 100 : 0
  return Math.min(100, Math.round((used / limit) * 100))
}

/** Bar colour by share: the same levels as the notices (80 % and full). */
export const quotaTone = (share: number) => (share >= 100 ? 'bg-destructive' : share >= 80 ? 'bg-warning-foreground' : 'bg-primary')
