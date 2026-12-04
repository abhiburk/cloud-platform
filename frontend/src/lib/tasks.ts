import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, markRaw, ref, watch, type Ref } from 'vue'
import { toast } from 'vue-sonner'

import TasksToast from '@/components/shell/TasksToast.vue'
import { api } from '@/lib/api'

/** Cloud work in progress (a machine starting, a backup being taken…): `{kind}:{id}`, newest first. */
export interface CloudTask { key: string; kind: string; id: string; label: string; href: string; since: string }
export interface FinishedTask { key: string; ok: boolean; message: string | null }

export const tasksApi = {
  list: async (org: string, watch: string[]) =>
    (await api.get<{ data: { running: CloudTask[]; finished: FinishedTask[] } }>(`/api/v1/organizations/${org}/tasks`, { params: { watch } })).data.data,
}

/** What runs now (the work-in-progress toast, id TASKS_TOAST), what ended lately (this tab), and the tasks drawer. */
export const runningTasks = ref<CloudTask[]>([])
export const finishedTasks = ref<(CloudTask & { ok: boolean; message: string | null; at: string })[]>([])
export const tasksDrawer = ref(false)
const TASKS_TOAST = 'cloud-tasks'
// The drawer lists the same work, so the progress toast steps aside while it is open.
function showTasksToast() {
  if (!tasksDrawer.value) toast.loading(markRaw(TasksToast), { id: TASKS_TOAST, duration: Infinity, closeButton: false })
}
watch(tasksDrawer, (open) => {
  if (open) toast.dismiss(TASKS_TOAST)
  else if (runningTasks.value.length) showTasksToast()
})
const toasterHovered = () => document.querySelector('[data-sonner-toaster]:hover') !== null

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
    // Never while the pointer is on the toasts: they stay put while read.
    if (data.finished.some((d) => seen.value.has(d.key)) && !toasterHovered()) {
      for (const t of toast.getToasts()) {
        if ('type' in t && t.id !== TASKS_TOAST && (t.type === 'success' || t.type === 'info' || t.type === 'default')) toast.dismiss(t.id)
      }
    }
    runningTasks.value = data.running
    const ended = data.finished.filter((d) => seen.value.has(d.key))
    ended.forEach((done, i) => {
      const task = seen.value.get(done.key)!
      // The last result takes the progress toast's place when nothing else runs: one toast, from "Starting…" to "done".
      const id = !data.running.length && i === ended.length - 1 ? TASKS_TOAST : undefined
      if (done.ok) toast.success(`${task.label}: done.`, { id, duration: 4000, closeButton: true })
      else toast.error(`${task.label}: failed.`, { id, duration: 4000, closeButton: true, description: done.message ?? undefined })
      finishedTasks.value = [{ ...task, ok: done.ok, message: done.message, at: new Date().toISOString() }, ...finishedTasks.value].slice(0, 10)
      seen.value.delete(done.key)
    })
    if (data.running.length) showTasksToast()
    else if (!ended.length) toast.dismiss(TASKS_TOAST)
    if (data.finished.length) void queries.invalidateQueries({ predicate: (q) => q.queryKey[0] !== 'tasks' })   // pages show the new state
    for (const task of data.running) seen.value.set(task.key, task)
  })
  const check = () => setTimeout(() => void query.refetch(), 400)
  window.addEventListener('cloud-tasks:check', check)
  watch(org, () => { seen.value.clear(); finishedTasks.value = [] })

  return { tasks: computed(() => query.data.value?.running ?? []), stop: () => { window.removeEventListener('cloud-tasks:check', check); toast.dismiss(TASKS_TOAST) } }
}
