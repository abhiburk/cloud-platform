<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'

import ChargeRows from '@/components/billing/ChargeRows.vue'
import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Switch } from '@/components/ui/switch'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { computeApi, monthlyEstimate, rateText, snapshotApi, storageApi, usageChargedText, type ChargeRow, type Snapshot } from '@/lib/compute'
import { useAccountStatus, usePaymentModel } from '@/lib/billing'

/**
 * Take a snapshot of a machine's disks (with its memory, while it runs) or of one volume; `subject` preselects it, and
 * `machineId` limits the volumes to that machine's disks.
 */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; kind: 'volume' | 'machine'; subject?: string | null; projectId?: string | null; machineId?: string | null }>()
const emit = defineEmits<{ taken: [Snapshot] }>()

const { data: machines } = useQuery({
  queryKey: computed(() => ['snapshot-machines', props.org, props.projectId]),
  queryFn: () => computeApi.machines(props.org, { status: 'live', per_page: 100, project_id: props.projectId ?? undefined }),
  enabled: computed(() => open.value && props.kind === 'machine'),
})
const { data: volumes } = useQuery({
  queryKey: computed(() => ['snapshot-volumes', props.org, props.projectId]),
  queryFn: () => storageApi.volumes(props.org, { per_page: 100, project_id: props.projectId ?? undefined }),
  enabled: computed(() => open.value && props.kind === 'volume'),
})
// What can be snapshotted now: running or stopped machines; volumes, attached or not. `gb`: about the snapshot's size.
const choices = computed(() => props.kind === 'machine'
  ? (machines.value?.data ?? []).filter((m) => ['running', 'stopped'].includes(m.status)).map((m) => ({ id: m.id, label: m.name, hint: m.status, gb: m.boot_disk_gb, running: m.status === 'running', memoryGb: Math.ceil(m.size.memory_mb / 1024) }))
  : (volumes.value?.data ?? []).filter((v) => ['available', 'attached'].includes(v.status) && (!props.machineId || v.virtual_machine?.id === props.machineId))
      .map((v) => ({ id: v.id, label: v.name, hint: `${v.size_gb} GB`, gb: v.size_gb, running: false, memoryGb: 0 })))
// A running machine's memory too (CloudStack keeps it with the disks, so it is billed with them).
const withMemory = ref(false)
const canMemory = computed(() => props.kind === 'machine' && !!choices.value.find((c) => c.id === chosen.value)?.running)
watch(canMemory, (can) => { if (!can) withMemory.value = false })
// What it costs: the per-GB rate (the snapshots list carries it), about its size, and when it is charged.
const { data: priced } = useQuery({
  queryKey: computed(() => ['snapshot-price', props.org]),
  queryFn: () => snapshotApi.list(props.org, { kind: props.kind }),
  enabled: open,
})
const model = usePaymentModel()
const rows = computed((): ChargeRow[] => {
  const price = priced.value?.meta.per_gb
  const choice = choices.value.find((c) => c.id === chosen.value)
  const gb = choice?.gb ? choice.gb + (withMemory.value ? choice.memoryGb : 0) : null
  const each = price && gb ? monthlyEstimate(price, gb) : null
  return [
    { label: 'Price', value: price ? rateText(price, 'GB') : 'Not priced yet', strong: true },
    ...(price?.monthly ? [{ label: 'Per GB a month', value: `about ${monthlyEstimate(price)}` }] : []),
    ...(gb ? [{ label: 'Snapshot size', value: `about ${gb} GB` }] : []),
    ...(each ? [{ label: 'It costs', value: `about ${each} a month while kept`, strong: true }] : []),
    { label: 'Billed', value: 'Per GB, hourly, from when it is ready until you delete it' },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'Charged', value: usageChargedText(model.value) },
  ]
})
const chosen = ref('')
const name = ref('')
const errors = ref<FieldErrors>({})
const failure = ref('')
const busy = ref(false)
const stamp = () => new Date().toISOString().slice(0, 16).replace(/[T:]/g, '-')
// The name follows the choice (its name and the time) until the user types their own.
const suggest = () => { const c = choices.value.find((x) => x.id === chosen.value); if (c) name.value = `${c.label}-${stamp()}` }
watch(open, (o) => {
  if (!o) return
  chosen.value = props.subject ?? ''
  name.value = ''
  withMemory.value = false
  errors.value = {}
  failure.value = ''
  suggest()
}, { immediate: true })
watch(chosen, suggest)
watch(choices, () => { if (!name.value) suggest() })

async function take(): Promise<void> {
  busy.value = true
  errors.value = {}
  failure.value = ''
  try {
    const body = props.kind === 'machine' ? { virtual_machine_id: chosen.value, snapshot_memory: withMemory.value } : { volume_id: chosen.value }
    emit('taken', await snapshotApi.take(props.org, { ...body, name: name.value.trim() }))
    open.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const { blocked } = useAccountStatus()   // restricted or suspended: the banner says why
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>{{ kind === 'machine' ? 'Snapshot a machine' : 'Snapshot a volume' }}</DialogTitle>
        <DialogDescription>{{ kind === 'machine' ? "A copy of all the machine's disks, taken while it runs or is stopped. Deleted with the machine." : 'A copy of one volume, attached or not. Kept until you delete it, even after the volume.' }}</DialogDescription>
      </DialogHeader>
      <form class="flex min-w-0 flex-col gap-4" @submit.prevent="take">
        <p v-if="failure" class="text-sm font-medium text-destructive">{{ failure }}</p>
        <FormField id="snapshot-of" :label="kind === 'machine' ? 'Machine' : 'Volume'" :error="errors.virtual_machine_id ?? errors.volume_id">
          <Select v-model="chosen">
            <SelectTrigger id="snapshot-of" class="data-[size=default]:h-10 w-full"><SelectValue :placeholder="kind === 'machine' ? 'Choose a machine' : 'Choose a volume'" /></SelectTrigger>
            <SelectContent :empty="kind === 'machine' ? 'No running or stopped machines.' : 'No volumes yet.'">
              <SelectItem v-for="c in choices" :key="c.id" :value="c.id"><span class="font-mono">{{ c.label }}</span> <span class="text-muted-foreground">· {{ c.hint }}</span></SelectItem>
            </SelectContent>
          </Select>
        </FormField>
        <label v-if="canMemory" class="flex items-start justify-between gap-4 rounded-xl border p-3">
          <span class="text-sm"><span class="block font-semibold">Snapshot memory</span><span class="block text-[13px] text-muted-foreground">Also keeps what is in its memory, so reverting resumes it running. Adds its RAM to the snapshot's size.</span></span>
          <Switch v-model="withMemory" aria-label="Snapshot memory" />
        </label>
        <p v-if="errors.snapshot_memory" class="-mt-2 text-[13px] text-destructive">{{ errors.snapshot_memory }}</p>
        <FormField id="snapshot-name" label="Name" :error="errors.name">
          <Input id="snapshot-name" v-model="name" maxlength="60" class="h-10" :aria-invalid="!!errors.name" />
        </FormField>
        <ChargeRows :rows="rows" />
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || blocked || !chosen || !name.trim()">{{ busy ? 'Taking…' : 'Take snapshot' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
