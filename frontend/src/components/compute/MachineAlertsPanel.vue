<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { BellRing, PenLine, Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Switch } from '@/components/ui/switch'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { machineAlertsApi, type Machine, type MachineAlert } from '@/lib/compute'
import { dateTimeShort } from '@/lib/dates'

/**
 * A machine's metric alerts (docs/MACHINE_ALERTS.md): above a threshold for a while, the people who manage it get an
 * email and an inbox notice, and another when it is back to normal. Checked every five minutes with the readings.
 */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const queries = useQueryClient()
const key = computed(() => ['machine-alerts', props.org, props.machine.id])
const { data } = useQuery({ queryKey: key, queryFn: () => machineAlertsApi.list(props.org, props.machine.id) })
const metrics = computed(() => Object.entries(data.value?.meta.metrics ?? {}).filter(([k]) => k !== 'disk' || !!props.machine.boot_disk_separate))

const open = ref(false)
const editing = ref<MachineAlert | null>(null)
const form = ref({ metric: 'cpu', threshold: 90, duration_minutes: 10, is_enabled: true })
const errors = ref<FieldErrors>({})
const busy = ref(false)
const unit = computed(() => data.value?.meta.metrics[form.value.metric]?.unit ?? '%')
function edit(alert: MachineAlert | null): void {
  editing.value = alert
  form.value = alert ? { metric: alert.metric, threshold: Number(alert.threshold), duration_minutes: alert.duration_minutes, is_enabled: alert.is_enabled }
    : { metric: 'cpu', threshold: 90, duration_minutes: 10, is_enabled: true }
  errors.value = {}
  open.value = true
}
async function save(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    if (editing.value) await machineAlertsApi.update(props.org, props.machine.id, editing.value.id, form.value)
    else await machineAlertsApi.create(props.org, props.machine.id, form.value)
    await queries.invalidateQueries({ queryKey: key.value })
    open.value = false
    toast.success(editing.value ? 'Alert saved' : 'Alert added')
  } catch (e) {
    errors.value = fieldErrors(e) ?? { metric: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
const deleting = ref<MachineAlert | null>(null)
const deleteOpen = computed({ get: () => deleting.value !== null, set: (v) => { if (!v) deleting.value = null } })
async function remove(): Promise<void> {
  const alert = deleting.value
  if (!alert) return
  try {
    await machineAlertsApi.remove(props.org, props.machine.id, alert.id)
    await queries.invalidateQueries({ queryKey: key.value })
    toast.success('Alert deleted')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const resolutionText: Record<string, string> = { recovered: 'back to normal', machine_stopped: 'machine stopped', rule_changed: 'alert changed' }
</script>

<template>
  <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Alerts" hint="When a reading stays above a threshold, the people who manage this machine get an email and an inbox notice, and another when it's back to normal.">
      <Button v-if="canManage && data" variant="outline" size="sm" :disabled="data.data.length >= data.meta.max" @click="edit(null)"><Plus class="size-4" aria-hidden="true" />Add alert</Button>
    </SectionHeader>
    <p v-if="data && !data.data.length" class="text-sm text-muted-foreground">No alerts yet. For example: CPU above 90 % for 10 minutes.</p>
    <ul v-else-if="data" class="divide-y">
      <li v-for="a in data.data" :key="a.id" class="flex flex-wrap items-center gap-3 py-2.5 text-sm">
        <BellRing class="size-4 shrink-0" :class="a.state === 'firing' ? 'text-warning-foreground' : 'text-muted-foreground'" aria-hidden="true" />
        <span class="min-w-0 flex-1" :class="a.is_enabled ? '' : 'text-muted-foreground'">{{ a.description }}<span v-if="!a.is_enabled"> · paused</span></span>
        <span class="rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="a.state === 'firing' ? 'bg-warning text-warning-foreground' : 'bg-muted text-muted-foreground'">{{ a.state === 'firing' ? 'Firing' : 'OK' }}</span>
        <div v-if="canManage" class="flex items-center gap-1">
          <Button variant="ghost" size="sm" @click="edit(a)"><PenLine class="size-4" aria-hidden="true" />Edit</Button>
          <Button variant="danger-ghost" size="icon-sm" :aria-label="`Delete alert: ${a.description}`" title="Delete alert" @click="deleting = a"><Trash2 class="size-4" aria-hidden="true" /></Button>
        </div>
      </li>
    </ul>
    <div v-if="data?.incidents.length" class="mt-2 flex flex-col gap-1.5">
      <h3 class="text-sm font-semibold">Recent</h3>
      <ul class="flex flex-col gap-1 text-[13px]">
        <li v-for="i in data.incidents" :key="i.id" class="flex flex-wrap gap-x-2">
          <span class="w-36 text-muted-foreground">{{ dateTimeShort(i.started_at) }}</span>
          <span class="min-w-0 flex-1">{{ i.alert }} · peak {{ Number(i.peak) }} {{ i.unit }}</span>
          <span class="text-muted-foreground">{{ i.resolved_at ? `${resolutionText[i.resolution ?? ''] ?? 'resolved'} ${dateTimeShort(i.resolved_at)}` : 'still firing' }}</span>
        </li>
      </ul>
    </div>

    <Dialog v-model:open="open">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{{ editing ? 'Edit alert' : 'Add alert' }}</DialogTitle>
          <DialogDescription>Readings are taken every five minutes; the alert fires when every reading in the time you choose is above the threshold.</DialogDescription>
        </DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="save">
          <FormField id="alert-metric" label="Watch" :error="errors.metric">
            <Select v-model="form.metric">
              <SelectTrigger id="alert-metric" class="h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="[k, m] in metrics" :key="k" :value="k">{{ m.label }} ({{ m.unit }})</SelectItem></SelectContent>
            </Select>
          </FormField>
          <div class="grid grid-cols-2 gap-3">
            <FormField id="alert-threshold" :label="`Above (${unit})`" :error="errors.threshold">
              <Input id="alert-threshold" v-model.number="form.threshold" type="number" min="1" :max="unit === '%' ? 99 : undefined" step="any" class="h-10" />
            </FormField>
            <FormField id="alert-duration" label="For" :error="errors.duration_minutes">
              <Select :model-value="String(form.duration_minutes)" @update:model-value="(v) => (form.duration_minutes = Number(v))">
                <SelectTrigger id="alert-duration" class="h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem v-for="d in data?.meta.durations ?? [5, 10, 15, 30, 60]" :key="d" :value="String(d)">{{ d }} minutes</SelectItem></SelectContent>
              </Select>
            </FormField>
          </div>
          <label class="flex items-center justify-between gap-3 text-sm font-medium">On<Switch v-model="form.is_enabled" aria-label="Alert on" /></label>
          <DialogFooter>
            <Button type="button" variant="outline" @click="open = false">Cancel</Button>
            <Button type="submit" :disabled="busy">{{ editing ? 'Save' : 'Add alert' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog v-model:open="deleteOpen" :title="`Delete this alert?`" :description="deleting?.description ?? ''" confirm="Delete alert" destructive @confirmed="remove" />
  </section>
</template>
