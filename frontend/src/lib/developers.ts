import { api } from '@/lib/api'

/** API tokens: one organization each, with access to resources and/or billing (write includes read). */
export type TokenAbility = 'resources:read' | 'resources:write' | 'billing:read' | 'billing:write'
export interface ApiToken {
  id: string
  name: string
  abilities: TokenAbility[]
  owner: { id: string; name: string | null }
  mine: boolean
  last_used_at: string | null
  expires_at: string | null
  created_at: string
}

const base = (org: string) => `/api/v1/organizations/${org}/api-tokens`
export const tokensApi = {
  list: async (org: string) => (await api.get<{ data: ApiToken[] }>(base(org))).data.data,
  create: async (org: string, body: { name: string; abilities: TokenAbility[]; expires_in_days: number | null }) =>
    (await api.post<{ data: ApiToken & { plain_text_token: string } }>(base(org), body)).data.data,
  revoke: async (org: string, id: string) => { await api.delete(`${base(org)}/${id}`) },
}

/** "Read", "Read and write" or null for one area. */
export function accessIn(abilities: TokenAbility[], area: 'resources' | 'billing'): string | null {
  if (abilities.includes(`${area}:write`)) return 'Read and write'
  return abilities.includes(`${area}:read`) ? 'Read' : null
}
