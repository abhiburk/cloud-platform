<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { CalendarClock, Pencil, Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Switch } from '@/components/ui/switch'
import { errorMessage, fieldErrors } from '@/lib/api'
import { scheduleApi, type Machine, type MachineSchedule } from '@/lib/compute'
import { browserTimeZone, dateTimeText, timeZones } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

/**
 * A machine's schedules (as CloudStack's VM schedules): start, stop, force stop or reboot at set times in a time zone,
 * from an optional start to an optional end. The portal runs them, so a start waits for an account ready for service.
 */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const auth = useAuth()
const queries = useQueryClient()
const key = computed(() => ['machine-schedules', props.org, props.machine.id])
const { data } = useQuery({ queryKey: key, queryFn: () => scheduleApi.list(props.org, props.machine.id) })
const refresh = () => queries.invalidateQueries({ queryKey: key.value })

const DAYS = [['1', 'Mon'], ['2', 'Tue'], ['3', 'Wed'], ['4', 'Thu'], ['5', 'Fri'], ['6', 'Sat'], ['0', 'Sun']] as const
type Interval = 'hourly' | 'daily' | 'weekly' | 'monthly' | 'custom'
const blank = () => ({ action: 'stop', interval: 'daily' as Interval, minute: '0', time: '20:00', days: ['1', '2', '3', '4', '5'], dayOfMonth: '1', cron: '',
  timezone: auth.user?.timezone ?? browserTimeZone(), startsAt: '', endsAt: '', description: '', enabled: true })
const form = ref(blank())
const editing = ref<MachineSchedule | null>(null)
const open = ref(false)
const errors = ref<Record<string, string>>({})
const busy = ref(false)

// The cron expression the choices make (minute hour day-of-month month day-of-week).
const cron = computed(() => {
  const f = form.value
  const [h, m] = f.time.split(':').map((x) => String(Number(x)))
  return { hourly: `${Number(f.minute)} * * * *`, daily: `${m} ${h} * * *`, weekly: `${m} ${h} * * ${[...f.days].sort().join(',') || '1'}`,
    monthly: `${m} ${h} ${Number(f.dayOfMonth)} * *`, custom: f.cron.trim() }[f.interval]
})
// Read back the expressions the form makes; anything else shows as it is.
function describe(c: string): string {
  const [m, h, dom, , dow] = c.split(/\s+/)
  const at = h !== '*' && m ? `${h!.padStart(2, '0')}:${m.padStart(2, '0')}` : ''
  if (h === '*' && dom === '*' && dow === '*') return `Every hour at :${m!.padStart(2, '0')}`
  if (dom === '*' && dow === '*') return `Daily at ${at}`
  if (dom === '*' && dow) return `${dow.split(',').map((d) => DAYS.find(([v]) => v === d)?.[1] ?? d).join(', ')} at ${at}`
  if (dow === '*' && dom) return `Monthly on day ${dom} at ${at}`
  return c
}
const toLocalInput = (iso: string | null) => (iso ? new Date(new Date(iso).getTime() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16) : '')
function edit(s: MachineSchedule | null): void {
  editing.value = s
  errors.value = {}
  form.value = s ? { ...blank(), action: s.action, interval: 'custom', cron: s.cron, timezone: s.timezone, startsAt: toLocalInput(s.starts_at), endsAt: toLocalInput(s.ends_at), description: s.description ?? '', enabled: s.enabled } : blank()
  open.value = true
}
async function save(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const f = form.value
    const body = { action: f.action, cron: cron.value, timezone: f.timezone, enabled: f.enabled, description: f.description.trim() || null,
      starts_at: f.startsAt ? new Date(f.startsAt).toISOString() : null, ends_at: f.endsAt ? new Date(f.endsAt).toISOString() : null }
    if (editing.value) await scheduleApi.update(props.org, props.machine.id, editing.value.id, body)
    else await scheduleApi.create(props.org, props.machine.id, body)
    toast.success(editing.value ? 'Schedule saved' : 'Schedule added')
    open.value = false
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? { action: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
async function toggle(s: MachineSchedule, enabled: boolean): Promise<void> {
  try {
    await scheduleApi.update(props.org, props.machine.id, s.id, { action: s.action, cron: s.cron, timezone: s.timezone, starts_at: s.starts_at, ends_at: s.ends_at, description: s.description, enabled })
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const removing = ref<MachineSchedule | null>(null)
async function remove(): Promise<void> {
  if (!removing.value) return
  try {
    await scheduleApi.remove(props.org, props.machine.id, removing.value.id)
    toast.success('Schedule deleted')
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const zones = computed(() => [...new Set([form.value.timezone, ...timeZones()])])
</script>

<template>
  <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Schedules" hint="Start, stop or reboot it at set times, e.g. off every weekday evening. The cloud runs them; start schedules pause while your account can't start anything.">
      <Button v-if="canManage && !['destroyed', 'failed'].includes(machine.status)" size="sm" variant="outline" class="bg-card shadow-none" @click="edit(null)"><Plus class="size-4" aria-hidden="true" />Add schedule</Button>
    </SectionHeader>
    <p v-if="data && !data.data.length" class="flex items-center gap-2 text-sm text-muted-foreground"><CalendarClock class="size-4" aria-hidden="true" />No schedules.</p>
    <div v-else-if="data" class="table-bleed">
      <table class="list-table min-w-[640px]">
        <thead><tr><th>Action</th><th>When</th><th>Next run</th><th>On</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="s in data.data" :key="s.id">
            <td><span class="font-semibold">{{ s.action_label }}</span><span v-if="s.description" class="sub">{{ s.description }}</span></td>
            <td>{{ describe(s.cron) }}<span class="sub">{{ s.timezone }}<template v-if="s.starts_at || s.ends_at"> · {{ s.starts_at ? `from ${dateTimeText(s.starts_at)}` : '' }}{{ s.ends_at ? ` until ${dateTimeText(s.ends_at)}` : '' }}</template></span></td>
            <td>{{ s.next_run_at ? dateTimeText(s.next_run_at) : '—' }}<span v-if="s.held" class="sub text-warning-foreground">Paused: your account can't start machines right now</span></td>
            <td><Switch :model-value="s.enabled" :disabled="!canManage" :aria-label="`${s.action_label} schedule on`" @update:model-value="(v: boolean) => toggle(s, v)" /></td>
            <td class="w-px whitespace-nowrap text-right">
              <div v-if="canManage" class="flex items-center justify-end gap-1">
                <Button variant="ghost" size="icon-sm" :aria-label="`Edit the ${s.action_label} schedule`" @click="edit(s)"><Pencil class="size-4" aria-hidden="true" /></Button>
                <Button variant="danger-ghost" size="icon-sm" :aria-label="`Delete the ${s.action_label} schedule`" @click="removing = s"><Trash2 class="size-4" aria-hidden="true" /></Button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <Dialog v-model:open="open">
      <DialogContent class="sm:max-w-lg">
        <DialogHeader><DialogTitle>{{ editing ? 'Edit schedule' : 'Add a schedule' }}</DialogTitle><DialogDescription>For {{ machine.name }}. Times are in the time zone you choose.</DialogDescription></DialogHeader>
        <form class="flex min-w-0 flex-col gap-4" @submit.prevent="save">
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField id="sch-action" label="Action" :error="errors.action">
              <Select v-model="form.action"><SelectTrigger id="sch-action" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem v-for="(label, value) in data?.meta.actions ?? {}" :key="value" :value="value">{{ label }}</SelectItem></SelectContent></Select>
            </FormField>
            <FormField id="sch-interval" label="Interval">
              <Select v-model="form.interval"><SelectTrigger id="sch-interval" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem value="hourly">Hourly</SelectItem><SelectItem value="daily">Daily</SelectItem><SelectItem value="weekly">Weekly</SelectItem><SelectItem value="monthly">Monthly</SelectItem><SelectItem value="custom">Custom (cron)</SelectItem></SelectContent></Select>
            </FormField>
          </div>
          <FormField v-if="form.interval === 'hourly'" id="sch-minute" label="Minute of the hour"><Input id="sch-minute" v-model="form.minute" type="number" min="0" max="59" class="h-10" /></FormField>
          <div v-else-if="form.interval !== 'custom'" class="grid gap-4 sm:grid-cols-2">
            <FormField id="sch-time" label="Time"><Input id="sch-time" v-model="form.time" type="time" class="h-10" /></FormField>
            <FormField v-if="form.interval === 'monthly'" id="sch-dom" label="Day of the month" hint="1 to 28, so it runs every month."><Input id="sch-dom" v-model="form.dayOfMonth" type="number" min="1" max="28" class="h-10" /></FormField>
          </div>
          <fieldset v-if="form.interval === 'weekly'" class="flex flex-wrap gap-2">
            <legend class="mb-1.5 text-sm font-medium">Days</legend>
            <label v-for="[value, label] in DAYS" :key="value" class="flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-sm">
              <Checkbox :model-value="form.days.includes(value)" @update:model-value="(v) => form.days = v === true ? [...form.days, value] : form.days.filter((d) => d !== value)" />{{ label }}
            </label>
          </fieldset>
          <FormField v-if="form.interval === 'custom'" id="sch-cron" label="Cron expression" :error="errors.cron" hint="minute hour day-of-month month day-of-week, e.g. 0 20 * * 1-5 (20:00 on weekdays).">
            <Input id="sch-cron" v-model="form.cron" class="h-10 font-mono" placeholder="0 20 * * 1-5" />
          </FormField>
          <p v-else-if="errors.cron" class="text-[13px] text-destructive">{{ errors.cron }}</p>
          <FormField id="sch-tz" label="Time zone" :error="errors.timezone">
            <Select v-model="form.timezone"><SelectTrigger id="sch-tz" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent class="max-h-72"><SelectItem v-for="z in zones" :key="z" :value="z">{{ z }}</SelectItem></SelectContent></Select>
          </FormField>
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField id="sch-start" label="Starts" optional :error="errors.starts_at" hint="Your local time."><Input id="sch-start" v-model="form.startsAt" type="datetime-local" class="h-10" /></FormField>
            <FormField id="sch-end" label="Ends" optional :error="errors.ends_at" hint="Your local time."><Input id="sch-end" v-model="form.endsAt" type="datetime-local" class="h-10" /></FormField>
          </div>
          <FormField id="sch-desc" label="Description" optional :error="errors.description"><Input id="sch-desc" v-model="form.description" class="h-10" maxlength="200" placeholder="Evenings off" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="open = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !cron">{{ busy ? 'Saving…' : editing ? 'Save' : 'Add schedule' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="removing !== null" :title="`Delete the ${removing?.action_label ?? ''} schedule?`" description="It won't run again." confirm="Delete schedule" destructive
      @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="remove" />
  </section>
</template>
