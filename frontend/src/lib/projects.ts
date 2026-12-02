import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, type Ref } from 'vue'

import { api } from '@/lib/api'

/** A group of the organization's resources (CloudStack project). Every organization has a default one. */
export interface Project {
  id: string
  name: string
  description: string | null
  purpose: string | null
  icon: string
  color: string
  icon_url: string | null
  is_default: boolean
  resources: { machines: number; volumes: number; networks: number }
  /** The project's own limits, within the organization's; null: none of its own. */
  limits: ProjectLimits
  created_at: string
}

export interface ProjectLimits { max_machines: number | null; max_vcpus: number | null; max_volume_gb: number | null; max_networks: number | null }

const base = (org: string) => `/api/v1/organizations/${org}`

export const projectsApi = {
  setLimits: async (org: string, id: string, limits: ProjectLimits) => (await api.put<{ data: Project }>(`${base(org)}/projects/${id}/limits`, limits)).data.data,
  list: async (org: string) => (await api.get<{ data: Project[]; current_project_id: string | null }>(`${base(org)}/projects`)).data,
  get: async (org: string, id: string) => (await api.get<{ data: Project }>(`${base(org)}/projects/${id}`)).data.data,
  create: async (org: string, body: Partial<Project>) => (await api.post<{ data: Project }>(`${base(org)}/projects`, body)).data.data,
  update: async (org: string, id: string, body: Partial<Project>) => (await api.patch<{ data: Project }>(`${base(org)}/projects/${id}`, body)).data.data,
  destroy: async (org: string, id: string) => { await api.delete(`${base(org)}/projects/${id}`) },
  uploadIcon: async (org: string, id: string, file: File) => {
    const body = new FormData()
    body.append('image', file)
    return (await api.post<{ data: Project }>(`${base(org)}/projects/${id}/icon`, body)).data.data
  },
  removeIcon: async (org: string, id: string) => (await api.delete<{ data: Project }>(`${base(org)}/projects/${id}/icon`)).data.data,
  setCurrent: async (org: string, id: string | null) => { await api.put(`${base(org)}/current-project`, { project_id: id }) },
}

export const PROJECT_ICONS = ['folder', 'rocket', 'globe', 'server', 'database', 'shopping-cart', 'flask-conical', 'shield', 'code', 'briefcase', 'graduation-cap', 'heart'] as const
/** What a project is for (optional), with the words shown for each. */
export const PROJECT_PURPOSES: Record<string, { label: string; hint: string }> = {
  production: { label: 'Production', hint: 'Live, customer-facing' },
  staging: { label: 'Staging', hint: 'A copy of production for checks' },
  development: { label: 'Development', hint: 'Building and trying things' },
  testing: { label: 'Testing', hint: 'Automated tests and QA' },
  client: { label: 'Client work', hint: 'Run for one of your clients' },
  personal: { label: 'Personal', hint: 'Side projects and learning' },
}

export const PROJECT_COLORS = ['teal', 'blue', 'violet', 'rose', 'amber', 'lime', 'slate'] as const

/**
 * The organization's projects and the one this member works in (null: all projects). Lists, pickers and new
 * resources follow it; switching refreshes every resource list.
 */
export function useProjects(org: Ref<string | undefined>) {
  const queries = useQueryClient()
  const query = useQuery({ queryKey: computed(() => ['projects', org.value]), queryFn: () => projectsApi.list(org.value!), enabled: computed(() => !!org.value), staleTime: 60_000 })
  const projects = computed(() => query.data.value?.data ?? [])
  const currentId = computed(() => query.data.value?.current_project_id ?? null)
  const current = computed(() => projects.value.find((p) => p.id === currentId.value) ?? null)
  async function choose(id: string | null): Promise<void> {
    await projectsApi.setCurrent(org.value!, id)
    queries.setQueryData(['projects', org.value], { data: projects.value, current_project_id: id })
    for (const key of ['machines', 'volumes', 'networks', 'billing-spend']) await queries.invalidateQueries({ queryKey: [key] })
  }

  // Where new resources go: the project you work in, or the default one under "All projects".
  const target = computed(() => current.value ?? projects.value.find((p) => p.is_default) ?? null)

  return { ...query, projects, currentId, current, target, choose }
}
