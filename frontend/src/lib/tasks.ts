import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch, type Ref } from 'vue'
import { toast } from 'vue-sonner'

import { api } from '@/lib/api'

/** Cloud work in progress (a machine starting, a backup being taken…): `{kind}:{id}`, newest first. */
export interface CloudTask { key: string; kind: string; id: string; label: string; href: string; since: string }
export interface FinishedTask { key: string; ok: boolean; message: string | null }

export const tasksApi = {
  list: async (org: string, watch: string[]) =>
    (await api.get<{ data: { running: CloudTask[]; finished: FinishedTask[] } }>(`/api/v1/organizations/${org}/tasks`, { params: { watch } })).data.data,
}

/** Polls quickly while something runs (and right after any change), slowly otherwise. */
export const RUNNING_POLL_MS = 3000
export const IDLE_POLL_MS = 20000

// After any write the API accepted, look for new work at once (most actions start a cloud job).
api.interceptors.response.use((response) => {
  if (response.config.method && response.config.method !== 'get' && !String(response.config.url ?? '').includes('/tasks')) {
    window.dispatchEvent(new Event('cloud-tasks:check'))
  }
  return response
})

/**
 * The header's tasks: what runs now, and a toast when one the user saw running ends ("Starting web-1" → done, or
 * its failure). The labels come from when they were running, so the toast can name what finished.
 */
export function useCloudTasks(org: Ref<string | undefined>) {
  const queries = useQueryClient()
  const seen = ref(new Map<string, CloudTask>())
  const query = useQuery({
    queryKey: computed(() => ['tasks', org.value]),
    queryFn: () => tasksApi.list(org.value as string, [...seen.value.keys()]),
    enabled: computed(() => !!org.value),
    refetchInterval: (q) => (q.state.data?.running.length ? RUNNING_POLL_MS : IDLE_POLL_MS),
    refetchOnWindowFocus: true,
  })
  watch(() => query.data.value, (data) => {
    if (!data) return
    // A finished task's result replaces the "Starting…/Turning on…" toasts still counting down: no toast should look
    // like work in progress once the work is done. Errors and warnings stay.
    if (data.finished.some((d) => seen.value.has(d.key))) {
      for (const t of toast.getToasts()) {
        if ('type' in t && (t.type === 'success' || t.type === 'info' || t.type === 'default')) toast.dismiss(t.id)
      }
    }
    for (const done of data.finished) {
      const task = seen.value.get(done.key)
      if (!task) continue
      if (done.ok) toast.success(`${task.label}: done.`)
      else toast.error(`${task.label}: failed.`, { description: done.message ?? undefined })
      seen.value.delete(done.key)
    }
    if (data.finished.length) void queries.invalidateQueries({ predicate: (q) => q.queryKey[0] !== 'tasks' })   // pages show the new state
    for (const task of data.running) seen.value.set(task.key, task)
  })
  const check = () => setTimeout(() => void query.refetch(), 400)
  window.addEventListener('cloud-tasks:check', check)
  watch(org, () => seen.value.clear())

  return { tasks: computed(() => query.data.value?.running ?? []), stop: () => window.removeEventListener('cloud-tasks:check', check) }
}
