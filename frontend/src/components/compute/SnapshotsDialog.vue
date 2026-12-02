<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Camera, RotateCcw, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { storageApi, type Snapshot, type Volume } from '@/lib/compute'
import { dateTimeText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'

/** A volume's snapshots: take one, revert the volume to one, delete one. Billed per GB-hour while kept. */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; volume: Volume; canManage: boolean }>()
const queries = useQueryClient()
const key = computed(() => ['snapshots', props.org, props.volume.id])
const { data, refetch } = useQuery({
  queryKey: key,
  queryFn: () => storageApi.snapshots(props.org, props.volume.id),
  enabled: open,
  // Poll while something is in progress.
  refetchInterval: (q) => (q.state.data?.data.some((s) => s.busy) ? 3000 : false),
})
const list = computed(() => data.value?.data ?? [])
const name = ref('')
const nameError = ref('')
const busy = ref(false)
watch(open, (o) => { if (o) { name.value = `${props.volume.name}-${new Date().toISOString().slice(0, 16).replace(/[T:]/g, '-')}`; nameError.value = '' } }, { immediate: true })

async function take(): Promise<void> {
  busy.value = true
  nameError.value = ''
  try {
    await storageApi.takeSnapshot(props.org, props.volume.id, name.value.trim())
    await refetch()
    toast.success('Taking the snapshot', { description: 'It is billed from when it is ready until you delete it.' })
    name.value = ''
  } catch (e) {
    nameError.value = fieldErrors(e)?.name ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}

// Revert and delete ask first: a revert loses what was written since; a delete can't be undone.
const confirming = ref<{ action: 'revert' | 'delete'; snapshot: Snapshot } | null>(null)
const confirmOpen = ref(false)
const ask = (action: 'revert' | 'delete', snapshot: Snapshot) => { confirming.value = { action, snapshot }; confirmOpen.value = true }
const confirmText = computed(() => confirming.value?.action === 'revert'
  ? { title: `Revert ${props.volume.name} to ${confirming.value.snapshot.name}?`, description: 'The volume goes back to how it was when the snapshot was taken. Everything written to it since is lost. Its machine must be stopped (or the volume detached).', label: 'Revert volume' }
  : { title: `Delete ${confirming.value?.snapshot.name}?`, description: 'The snapshot is deleted and its billing stops. This cannot be undone.', label: 'Delete snapshot' })
async function confirmed(): Promise<void> {
  const c = confirming.value!
  try {
    await (c.action === 'revert' ? storageApi.revertSnapshot(props.org, c.snapshot.id) : storageApi.deleteSnapshot(props.org, c.snapshot.id))
    await refetch()
    await queries.invalidateQueries({ queryKey: ['volumes', props.org] })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const statusText: Record<Snapshot['status'], string> = { creating: 'Taking…', ready: 'Ready', reverting: 'Reverting…', deleting: 'Deleting…', failed: 'Failed' }
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-lg">
      <DialogHeader>
        <DialogTitle class="pr-6 break-all">Snapshots of {{ volume.name }}</DialogTitle>
        <DialogDescription>
          Point-in-time copies you can revert the volume to. Kept until you delete them, even after the volume.
          <template v-if="data?.meta.hourly"> {{ formatMoney(data.meta.hourly.amount.amount, data.meta.hourly.amount.currency) }}/hour each at {{ volume.size_gb }} GB, before tax.</template>
        </DialogDescription>
      </DialogHeader>

      <form v-if="canManage && data?.meta.offered" class="flex flex-col gap-2 sm:flex-row sm:items-end" @submit.prevent="take">
        <FormField id="snapshot-name" label="Name" :error="nameError" class="min-w-0 flex-1">
          <Input id="snapshot-name" v-model="name" maxlength="60" class="h-10" :aria-invalid="!!nameError" />
        </FormField>
        <Button type="submit" class="h-10" :class="nameError ? 'sm:mb-6' : ''" :disabled="busy || !name.trim() || list.length >= data.meta.max"><Camera class="size-4" aria-hidden="true" />{{ busy ? 'Taking…' : 'Take snapshot' }}</Button>
      </form>
      <p v-else-if="data && !data.meta.offered" class="text-sm text-muted-foreground">Snapshots are not offered right now.</p>

      <ul v-if="list.length" class="max-h-72 divide-y overflow-y-auto rounded-xl border">
        <li v-for="s in list" :key="s.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3">
          <span class="min-w-0 flex-1">
            <span class="block truncate font-mono text-sm font-semibold">{{ s.name }}</span>
            <span class="block text-xs text-muted-foreground">{{ s.size_gb }} GB · {{ dateTimeText(s.created_at) }} · <span :class="s.status === 'failed' ? 'text-destructive' : ''">{{ statusText[s.status] }}</span></span>
            <span v-if="s.failure_message" class="block text-xs text-destructive">{{ s.failure_message }}</span>
          </span>
          <template v-if="canManage">
            <Button v-if="s.status === 'ready'" variant="outline" size="sm" @click="ask('revert', s)"><RotateCcw class="size-4" aria-hidden="true" />Revert</Button>
            <Button v-if="s.status === 'ready' || s.status === 'failed'" variant="ghost" size="icon" :aria-label="`Delete ${s.name}`" @click="ask('delete', s)"><Trash2 class="size-4" aria-hidden="true" /></Button>
          </template>
        </li>
      </ul>
      <p v-else-if="data" class="text-sm text-muted-foreground">No snapshots yet.</p>
      <p v-if="data && list.length >= data.meta.max" class="text-xs text-muted-foreground">A volume keeps up to {{ data.meta.max }} snapshots. Delete an old one to take another.</p>
    </DialogContent>
  </Dialog>
  <ConfirmDialog v-model:open="confirmOpen" :title="confirmText.title" :description="confirmText.description" :confirm="confirmText.label" @confirmed="confirmed" />
</template>
