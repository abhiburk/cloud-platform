<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Archive, HardDriveDownload, RotateCcw, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import { backupApi, computeApi, type BackupRow } from '@/lib/compute'
import { dateTimeShort } from '@/lib/dates'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/**
 * Every backup of the organization's machines (CloudStack's Storage → Backups): restore a machine from one (stopped),
 * restore one of its disks as a new volume attached to a machine, or delete one. Backups are turned on per machine.
 */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
const queries = useQueryClient()
const key = computed(() => ['backups', org.value])
const { data: backups, error } = useQuery({ queryKey: key, queryFn: () => backupApi.all(org.value), refetchInterval: (q) => (q.state.data?.some((b) => b.status !== 'ready') ? 4000 : false) })
const refresh = () => queries.invalidateQueries({ queryKey: key.value })

const confirming = ref<{ action: 'restore' | 'delete'; backup: BackupRow } | null>(null)
const confirmText = computed(() => {
  const c = confirming.value
  if (!c) return { title: '', description: '', label: '' }
  return c.action === 'restore'
    ? { title: `Restore ${c.backup.machine.name}?`, description: `Its disks go back to ${dateTimeShort(c.backup.taken_at)}; everything written since is lost. The machine must be stopped.`, label: 'Restore machine' }
    : { title: 'Delete this backup?', description: 'It can\'t be restored any more, and its charges stop.', label: 'Delete backup' }
})
async function confirmed(): Promise<void> {
  const c = confirming.value
  if (!c) return
  try {
    if (c.action === 'restore') { await backupApi.restore(org.value, c.backup.id); startTask(`Restoring ${c.backup.machine.name} from a backup`) }
    else { await backupApi.remove(org.value, c.backup.id); startTask('Deleting a backup') }
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

// Restore a disk as a new volume: the backup's disks, and machines of the same region and project.
const restoring = ref<BackupRow | null>(null)
const restoringOpen = ref(false)
const disk = ref('')
const target = ref('')
const restoreError = ref('')
const busy = ref(false)
const { data: disks } = useQuery({ queryKey: computed(() => ['backup-disks', org.value, restoring.value?.id]), queryFn: () => backupApi.disks(org.value, restoring.value!.id), enabled: computed(() => restoringOpen.value && !!restoring.value) })
const { data: machines } = useQuery({ queryKey: computed(() => ['machines', org.value, 'for-restore']), queryFn: () => computeApi.machines(org.value, { per_page: 100 }), enabled: restoringOpen })
const targets = computed(() => (machines.value?.data ?? []).filter((m) => restoring.value && m.region.id === restoring.value.machine.region_id && m.project.id === restoring.value.machine.project_id && ['running', 'stopped'].includes(m.status)))
watch(disks, (d) => { disk.value = d?.[0]?.id ?? '' })
function openRestoreVolume(b: BackupRow): void { restoring.value = b; target.value = b.machine.id; restoreError.value = ''; restoringOpen.value = true }
async function restoreVolume(): Promise<void> {
  if (!restoring.value) return
  busy.value = true
  restoreError.value = ''
  try {
    await backupApi.restoreVolume(org.value, restoring.value.id, { volume_id: disk.value, virtual_machine_id: target.value })
    startTask(`Restoring a volume from ${restoring.value.machine.name}'s backup`)
    restoringOpen.value = false
    await refresh()
  } catch (e) {
    const f = fieldErrors(e)
    restoreError.value = f?.volume_id ?? f?.virtual_machine_id ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Backups" description="Backups of your machines, taken on their backup plan or on demand. Turn backups on from a machine's Backups tab." />
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!backups" class="h-40 rounded-[22px]" />
    <section v-else-if="!backups.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Archive class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No backups yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Open a machine, choose a backup plan on its Backups tab, and its backups show here.</p>
    </section>
    <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
      <table class="list-table min-w-[720px]">
        <thead><tr><th>Machine</th><th>Taken</th><th class="text-right">Size</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="b in backups" :key="b.id">
            <td><RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: b.machine.id } }" class="font-mono font-semibold hover:underline">{{ b.machine.name }}</RouterLink></td>
            <td class="text-[13px] text-muted-foreground">{{ dateTimeShort(b.taken_at) }}</td>
            <td class="text-right font-mono">{{ b.size_gb }} GB</td>
            <td :title="b.failure_message ?? undefined"><StatusBadge :status="b.status" :busy="b.status !== 'ready'" /></td>
            <td class="text-right whitespace-nowrap">
              <template v-if="canManage && b.status === 'ready'">
                <Button variant="outline" size="sm" class="bg-card shadow-none" :disabled="b.machine.status !== 'stopped'" :title="b.machine.status !== 'stopped' ? 'Stop the machine first' : undefined"
                  @click="confirming = { action: 'restore', backup: b }"><RotateCcw class="size-4" aria-hidden="true" />Restore</Button>
                <Button variant="outline" size="sm" class="ml-1 bg-card shadow-none" @click="openRestoreVolume(b)"><HardDriveDownload class="size-4" aria-hidden="true" />Restore volume</Button>
                <Button variant="danger-ghost" size="icon-sm" class="ml-1" aria-label="Delete backup" @click="confirming = { action: 'delete', backup: b }"><Trash2 class="size-4" aria-hidden="true" /></Button>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </section>

    <Dialog v-model:open="restoringOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Restore a volume</DialogTitle>
          <DialogDescription>One disk of {{ restoring?.machine.name }}'s backup comes back as a new volume, attached to the machine you choose. It is billed hourly like any volume.</DialogDescription>
        </DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="restoreVolume">
          <p v-if="restoreError" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ restoreError }}</p>
          <FormField id="rv-disk" label="Disk">
            <Select v-model="disk"><SelectTrigger id="rv-disk" class="data-[size=default]:h-10 w-full"><SelectValue :placeholder="disks ? 'Choose a disk' : 'Loading…'" /></SelectTrigger>
              <SelectContent empty="This backup lists no disks."><SelectItem v-for="d in disks ?? []" :key="d.id" :value="d.id">{{ d.type === 'ROOT' ? 'Boot disk' : 'Data disk' }} · {{ d.size_gb }} GB</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="rv-machine" label="Attach to" hint="Machines in the same region and project.">
            <Select v-model="target"><SelectTrigger id="rv-machine" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a machine" /></SelectTrigger>
              <SelectContent empty="No running or stopped machines here."><SelectItem v-for="m in targets" :key="m.id" :value="m.id">{{ m.name }}</SelectItem></SelectContent></Select>
          </FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="restoringOpen = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !disk || !target">{{ busy ? 'Restoring…' : 'Restore volume' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="confirming !== null" :title="confirmText.title" :description="confirmText.description" :confirm="confirmText.label" destructive
      @update:open="(o: boolean) => { if (!o) confirming = null }" @confirmed="confirmed" />
  </div>
</template>
