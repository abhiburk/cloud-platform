<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { ArchiveRestore, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { errorMessage } from '@/lib/api'
import { backupApi, type Machine, type MachineBackups } from '@/lib/compute'
import { dateTimeText } from '@/lib/dates'

/** A machine's backups (backup plans): on with a plan, taken on its schedule or now, billed per GB until deleted. */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['machine-backups', props.org, props.machine.id])
const { data } = useQuery({ queryKey: key, queryFn: () => backupApi.show(props.org, props.machine.id), refetchInterval: (q) => (q.state.data?.busy ? 4000 : false) })
const plan = computed(() => data.value?.plans.find((p) => p.id === data.value?.plan_id))
const usable = computed(() => ['running', 'stopped'].includes(props.machine.status) && !props.machine.busy && !data.value?.busy)
const busy = ref(false)

async function run(fn: () => Promise<unknown>, done: string) {
  busy.value = true
  try {
    await fn()
    toast.success(done)
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
type Confirm = { title: string; description: string; confirm: string; destructive?: boolean; go: () => Promise<unknown>; done: string }
const confirming = ref<Confirm | null>(null)
const statusText: Record<MachineBackups['status'], string> = { off: 'Off', enabling: 'Turning on…', on: 'On', backing_up: 'Backing up…', disabling: 'Turning off…' }
</script>

<template>
  <section v-if="data" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Backups" hint="Whole-machine backups on a plan's schedule. Each backup is billed per GB until it is deleted." />
    <p v-if="data.failure_message" class="text-sm text-destructive">{{ data.failure_message }}</p>

    <div v-if="data.status === 'off'" class="flex flex-col gap-3">
      <p v-if="!data.plans.length" class="text-sm text-muted-foreground">Backups aren't offered in this region yet.</p>
      <ul v-else class="grid gap-3 sm:grid-cols-2">
        <li v-for="p in data.plans" :key="p.id" class="flex flex-col gap-2 rounded-2xl border p-4">
          <span class="font-semibold">{{ p.name }}</span>
          <span v-if="p.description" class="text-[13px] text-muted-foreground">{{ p.description }}</span>
          <Button v-if="canManage" size="sm" class="mt-auto self-start" :disabled="busy || !usable"
            @click="run(() => backupApi.enable(org, machine.id, p.id), `Turning on ${p.name}.`)">Turn on</Button>
        </li>
      </ul>
    </div>

    <div v-else class="flex flex-wrap items-center gap-3 text-sm">
      <span class="font-semibold">{{ plan?.name ?? 'Backup plan' }}</span>
      <span class="flex-1 text-muted-foreground">{{ statusText[data.status] }}</span>
      <template v-if="canManage && data.status === 'on'">
        <Button size="sm" variant="outline" class="bg-card shadow-none" :disabled="busy || !usable" @click="run(() => backupApi.now(org, machine.id), 'Backing up now.')">Back up now</Button>
        <Button size="sm" variant="ghost" class="text-destructive hover:text-destructive" :disabled="busy || !usable"
          @click="confirming = { title: 'Turn backups off?', description: `Its ${data.backups.length} ${data.backups.length === 1 ? 'backup is' : 'backups are'} deleted and their charges stop. This can't be undone.`, confirm: 'Turn off and delete backups', destructive: true, go: () => backupApi.disable(org, machine.id), done: 'Turning backups off.' }">Turn off</Button>
      </template>
    </div>

    <div v-if="data.backups.length" class="overflow-x-auto">
      <table class="w-full min-w-[480px] text-sm">
        <thead><tr class="text-left text-[12px] text-muted-foreground"><th class="py-2 font-semibold">Taken</th><th class="font-semibold">Size</th><th class="font-semibold">Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="b in data.backups" :key="b.id" class="border-t">
            <td class="py-2.5">{{ dateTimeText(b.taken_at) }}</td>
            <td class="font-mono">{{ b.size_gb }} GB</td>
            <td :class="b.status === 'ready' ? '' : 'text-muted-foreground'" :title="b.failure_message ?? undefined">{{ b.status === 'ready' ? 'Ready' : b.status === 'restoring' ? 'Restoring…' : 'Deleting…' }}</td>
            <td class="whitespace-nowrap text-right">
              <template v-if="canManage && b.status === 'ready'">
                <Button variant="ghost" size="sm" :disabled="busy" :title="machine.status === 'stopped' ? undefined : 'Stop the machine to restore'"
                  @click="confirming = { title: 'Restore this backup?', description: `The machine's disks go back to how they were on ${dateTimeText(b.taken_at)}. Changes since then are lost. The machine must be stopped.`, confirm: 'Restore', go: () => backupApi.restore(org, b.id), done: 'Restoring the backup.' }">
                  <ArchiveRestore class="size-4" aria-hidden="true" />Restore</Button>
                <Button variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Delete backup of ${dateTimeText(b.taken_at)}`" :disabled="busy"
                  @click="confirming = { title: 'Delete this backup?', description: 'It is gone for good and its charges stop.', confirm: 'Delete backup', destructive: true, go: () => backupApi.remove(org, b.id), done: 'Deleting the backup.' }">
                  <Trash2 class="size-4" aria-hidden="true" /></Button>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else-if="data.status !== 'off'" class="text-sm text-muted-foreground">No backups yet: the first one is taken on the plan's schedule, or now.</p>

    <ConfirmDialog :open="confirming !== null" :title="confirming?.title ?? ''" :description="confirming?.description ?? ''" :confirm="confirming?.confirm ?? ''" :destructive="confirming?.destructive"
      @update:open="(o: boolean) => { if (!o) confirming = null }" @confirmed="confirming && run(confirming.go, confirming.done)" />
  </section>
</template>
