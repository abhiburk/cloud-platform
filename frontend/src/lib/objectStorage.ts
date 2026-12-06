import { api } from '@/lib/api'
import type { Money } from '@/lib/onboarding'

/** Object storage buckets (docs/OBJECT_STORAGE.md). */
export interface Bucket {
  id: string
  name: string
  status: 'creating' | 'ready' | 'deleted' | 'failed'
  busy: boolean
  region: { id: string; name: string | null; country_code: string | null }
  project_id: string | null
  endpoint: string | null
  url: string | null
  size_bytes: number
  size_read_at: string | null
  quota_gb: number | null
  policy: 'private' | 'public'
  versioning: boolean
  failure_message: string | null
  created_at: string
  ready_at: string | null
}
export interface BucketOptions { regions: { id: string; name: string; country_code: string | null }[]; price: { per_gb_hour: Money; per_gb_month: Money | null } | null }
export interface BucketCredentials { endpoint: string | null; bucket: string; access_key: string; secret_key: string }

const base = (org: string) => `/api/v1/organizations/${org}/buckets`

export const bucketsApi = {
  options: async (org: string) => (await api.get<{ data: BucketOptions }>(`${base(org)}/options`)).data.data,
  list: async (org: string) => (await api.get<{ data: Bucket[] }>(base(org))).data.data,
  get: async (org: string, id: string) => (await api.get<{ data: Bucket }>(`${base(org)}/${id}`)).data.data,
  create: async (org: string, body: { name: string; region_id: string; quota_gb: number | null; policy: 'private' | 'public'; versioning: boolean; project_id: string | null }) =>
    (await api.post<{ data: Bucket }>(base(org), body)).data.data,
  update: async (org: string, id: string, body: { quota_gb: number | null; policy: 'private' | 'public'; versioning: boolean }) =>
    (await api.put<{ data: Bucket }>(`${base(org)}/${id}`, body)).data.data,
  destroy: async (org: string, id: string, confirmName: string) => (await api.delete<{ data: Bucket }>(`${base(org)}/${id}`, { data: { confirm_name: confirmName } })).data.data,
  /** The organization's S3 keys: asked for when shown, never kept in the page. */
  credentials: async (org: string, id: string) => (await api.post<{ data: BucketCredentials }>(`${base(org)}/${id}/credentials`)).data.data,
}

/** "2.5 GB", "340 MB", "0 B" */
export function sizeText(bytes: number): string {
  if (bytes <= 0) return '0 B'
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  const i = Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)))
  const value = bytes / 1024 ** i
  return `${value >= 100 || i === 0 ? Math.round(value) : value.toFixed(1).replace(/\.0$/, '')} ${units[i]}`
}
export const policyText = { private: 'Private', public: 'Public read' } as const
