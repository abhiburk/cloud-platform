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

/** Tasks this tab watches until they end (started here, or seen running): their labels name the result. */
const seen = ref(new Map<string, CloudTask>())

/** Verbs of task labels ("Deleting volume data-1"): what a result says ("Deleted … successfully.", "Couldn't delete …"). */
const VERBS: [string, string, string][] = [
  ['Turning on', 'Turned on', 'turn on'], ['Turning off', 'Turned off', 'turn off'], ['Backing up', 'Backed up', 'back up'], ['Setting up', 'Set up', 'set up'],
  ['Creating', 'Created', 'create'], ['Deleting', 'Deleted', 'delete'], ['Starting', 'Started', 'start'], ['Stopping', 'Stopped', 'stop'], ['Rebooting', 'Rebooted', 'reboot'],
  ['Destroying', 'Destroyed', 'destroy'], ['Resizing', 'Resized', 'resize'], ['Growing', 'Grew', 'grow'], ['Attaching', 'Attached', 'attach'], ['Detaching', 'Detached', 'detach'],
  ['Restoring', 'Restored', 'restore'], ['Taking', 'Took', 'take'], ['Updating', 'Updated', 'update'], ['Acquiring', 'Acquired', 'acquire'], ['Releasing', 'Released', 'release'],
  ['Resetting', 'Reset', 'reset'], ['Connecting', 'Connected', 'connect'], ['Adding', 'Added', 'add'], ['Removing', 'Removed', 'remove'], ['Switching', 'Switched', 'switch'],
  ['Enabling', 'Enabled', 'enable'], ['Disabling', 'Disabled', 'disable'],
]
/** "Deleting volume data-1" → "Deleted volume data-1 successfully." / "Couldn't delete volume data-1." */
export function resultText(label: string, ok: boolean): string {
  const verb = VERBS.find(([ing]) => label.startsWith(`${ing} `))
  if (!verb) return ok ? `${label}: done.` : `${label}: failed.`
  const rest = label.slice(verb[0].length + 1)
  return ok ? `${verb[1]} ${rest} successfully.` : `Couldn't ${verb[2]} ${rest}.`
}

/** API objects → task kinds (TasksController): an action's response names the task it started. */
const OBJECT_KINDS: Record<string, string> = {
  machine: 'machine', volume: 'volume', snapshot: 'snapshot', backup: 'backup', machine_backups: 'machine_backups', network: 'network', vpc_tier: 'network', vpc: 'vpc',
  public_ip: 'public_ip', load_balancer: 'load_balancer', network_acl_list: 'acl_list', vpn_gateway: 'vpn_gateway', vpn_connection: 'vpn_connection',
  private_gateway: 'private_gateway', remote_access_vpn: 'remote_access_vpn', vpn_user: 'vpn_user', kubernetes_cluster: 'kubernetes', bucket: 'bucket',
}
let lastWrite: { kind: string; id: string } | null = null

/**
 * Starts the task for the action just accepted (the last write's resource, or the kind given): its progress toast
 * shows at once and its result always follows, even when the cloud was done before the first check.
 */
export function startTask(text: string, kind?: string, href = ''): void {
  const label = text.trim().replace(/\.$/, '')
  const target = lastWrite
  lastWrite = null
  if (!target) {
    toast.success(label)
    return
  }
  const task: CloudTask = { key: `${kind ?? target.kind}:${target.id}`, kind: kind ?? target.kind, id: target.id, label, href, since: new Date().toISOString() }
  seen.value.set(task.key, task)
  if (!runningTasks.value.some((t) => t.key === task.key)) runningTasks.value = [task, ...runningTasks.value]
  showTasksToast()
  window.dispatchEvent(new Event('cloud-tasks:check'))
}

/** Polls quickly while something runs (and right after any change), slowly otherwise. */
export const RUNNING_POLL_MS = 3000
export const IDLE_POLL_MS = 20000

// After any write the API accepted, look for new work at once (most actions start a cloud job), and remember which
// resource it was for (startTask).
api.interceptors.response.use((response) => {
  if (response.config.method && response.config.method !== 'get' && !String(response.config.url ?? '').includes('/tasks')) {
    const data = (response.data as { data?: { object?: string; id?: string } } | undefined)?.data
    const kind = data?.object ? OBJECT_KINDS[data.object] : undefined
    lastWrite = kind && data?.id ? { kind, id: data.id } : null
    window.dispatchEvent(new Event('cloud-tasks:check'))
  }
  return response
})

/**
 * The organization's tasks: what runs now, and a toast when one this tab watched ends ("Deleting volume data-1" →
 * "Deleted volume data-1 successfully.", or why it failed).
 */
export function useCloudTasks(org: Ref<string | undefined>) {
  const queries = useQueryClient()
  const query = useQuery({
    queryKey: computed(() => ['tasks', org.value]),
    queryFn: async () => {
      const watched = [...seen.value.keys()]
      return { ...(await tasksApi.list(org.value as string, watched)), watched }
    },
    enabled: computed(() => !!org.value),
    refetchInterval: (q) => (q.state.data?.running.length || seen.value.size ? RUNNING_POLL_MS : IDLE_POLL_MS),
    refetchOnWindowFocus: true,
  })
  watch(() => query.data.value, (data) => {
    if (!data) return
    const running = new Set(data.running.map((t) => t.key))
    // Watched when asked, and neither running nor reported (gone already): it ended well.
    const reported = new Set(data.finished.map((d) => d.key))
    const ended = [...data.finished.filter((d) => seen.value.has(d.key)),
      ...data.watched.filter((k) => seen.value.has(k) && !running.has(k) && !reported.has(k)).map((key) => ({ key, ok: true, message: null }))]
    // Results replace the "Deleting…" notes still counting down (never while the pointer is on the toasts).
    if (ended.length && !toasterHovered()) {
      for (const t of toast.getToasts()) {
        if ('type' in t && t.id !== TASKS_TOAST && (t.type === 'success' || t.type === 'info' || t.type === 'default')) toast.dismiss(t.id)
      }
    }
    // Started here a moment ago and not seen by the server yet: still shown as running.
    const pending = [...seen.value.values()].filter((t) => !running.has(t.key) && !data.watched.includes(t.key))
    runningTasks.value = [...pending, ...data.running]
    ended.forEach((done, i) => {
      const task = seen.value.get(done.key)!
      // The last result takes the progress toast's place when nothing else runs: one toast, from "Deleting…" to done.
      const id = !runningTasks.value.length && i === ended.length - 1 ? TASKS_TOAST : undefined
      if (done.ok) toast.success(resultText(task.label, true), { id, duration: 4000, closeButton: true })
      else toast.error(resultText(task.label, false), { id, duration: 4000, closeButton: true, description: done.message ?? undefined })
      finishedTasks.value = [{ ...task, ok: done.ok, message: done.message, at: new Date().toISOString() }, ...finishedTasks.value].slice(0, 10)
      seen.value.delete(done.key)
    })
    if (runningTasks.value.length) showTasksToast()
    else if (!ended.length) toast.dismiss(TASKS_TOAST)
    if (ended.length) void queries.invalidateQueries({ predicate: (q) => q.queryKey[0] !== 'tasks' })   // pages show the new state
    // Labels the server knows better (e.g. after a reload) win over ours.
    for (const task of data.running) seen.value.set(task.key, task)
  })
  const check = () => setTimeout(() => void query.refetch(), 400)
  window.addEventListener('cloud-tasks:check', check)
  watch(org, () => { seen.value.clear(); finishedTasks.value = []; runningTasks.value = [] })

  return { tasks: computed(() => runningTasks.value), stop: () => { window.removeEventListener('cloud-tasks:check', check); toast.dismiss(TASKS_TOAST) } }
}
