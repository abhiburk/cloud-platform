<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { CalendarClock, Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { storageApi, type SnapshotSchedule, type Volume } from '@/lib/compute'
import { browserTimeZone, timeZones } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

/**
 * A volume's recurring snapshots (CloudStack's Recurring snapshots): one schedule per interval, at a time in a timezone,
 * keeping the newest few. Each snapshot is billed per GB-hour like a manual one, until CloudStack rotates it out.
 */
const props = defineProps<{ org: string; volume: Volume; canManage: boolean }>()
const open = defineModel<boolean>('open', { required: true })
const auth = useAuth()
const queries = useQueryClient()
const key = computed(() => ['snapshot-schedules', props.org, props.volume.id])
const { data: schedules } = useQuery({ queryKey: key, queryFn: () => storageApi.snapshotSchedules(props.org, props.volume.id), enabled: open })
const intervals = { hourly: 'Hourly', daily: 'Daily', weekly: 'Weekly', monthly: 'Monthly' } as const
const weekdays = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday']
const free = computed(() => (Object.keys(intervals) as SnapshotSchedule['interval'][]).filter((i) => !(schedules.value ?? []).some((s) => s.interval === i)))
const blank = () => ({ interval: free.value[0] ?? 'daily', minute: '0', hour: '2', day: '1', timezone: auth.user?.timezone ?? browserTimeZone(), keep: '3' })
const form = ref(blank())
const errors = ref<Record<string, string>>({})
const busy = ref(false)
watch(open, (o) => { if (o) { form.value = blank(); errors.value = {} } })
const zones = computed(() => [...new Set([form.value.timezone, ...timeZones()])])
const pad = (n: number) => String(n).padStart(2, '0')
function when(s: SnapshotSchedule): string {
  const at = `${pad(s.hour ?? 0)}:${pad(s.minute)}`
  return s.interval === 'hourly' ? `Every hour at :${pad(s.minute)}` : s.interval === 'daily' ? `Every day at ${at}`
    : s.interval === 'weekly' ? `Every ${weekdays[(s.day ?? 1) - 1]} at ${at}` : `Day ${s.day} of every month at ${at}`
}
async function add(): Promise<void> {
  busy.value = true
  errors.value = {}
  const f = form.value
  try {
    await storageApi.addSnapshotSchedule(props.org, props.volume.id, { interval: f.interval, minute: Number(f.minute), hour: f.interval === 'hourly' ? null : Number(f.hour),
      day: ['weekly', 'monthly'].includes(f.interval) ? Number(f.day) : null, timezone: f.timezone, keep: Number(f.keep) })
    toast.success(`Scheduled ${f.interval} snapshots of ${props.volume.name}`)
    await queries.invalidateQueries({ queryKey: key.value })
    form.value = blank()
  } catch (e) {
    errors.value = fieldErrors(e) ?? { interval: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
async function remove(s: SnapshotSchedule): Promise<void> {
  try {
    await storageApi.removeSnapshotSchedule(props.org, s.id)
    toast.success(`Stopped the ${s.interval} snapshots. The ones taken stay until you delete them.`)
    await queries.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-xl">
      <DialogHeader>
        <DialogTitle>Recurring snapshots of {{ volume.name }}</DialogTitle>
        <DialogDescription>Taken by the cloud on schedule. Each is billed per GB-hour like a manual snapshot; past the number kept, the oldest is deleted and its billing stops.</DialogDescription>
      </DialogHeader>
      <ul v-if="schedules?.length" class="flex flex-col gap-2">
        <li v-for="s in schedules" :key="s.id" class="flex items-center gap-3 rounded-xl border p-3 text-sm">
          <CalendarClock class="size-4 shrink-0 text-primary" aria-hidden="true" />
          <div class="min-w-0 flex-1">
            <p class="font-semibold">{{ when(s) }}</p>
            <p class="text-[12.5px] text-muted-foreground">{{ s.timezone }} · keeps {{ s.keep }} · {{ s.snapshots }} taken now</p>
          </div>
          <Button v-if="canManage" variant="danger-ghost" size="icon-sm" :aria-label="`Stop the ${s.interval} snapshots`" @click="remove(s)"><Trash2 class="size-4" aria-hidden="true" /></Button>
        </li>
      </ul>
      <p v-else-if="schedules" class="text-sm text-muted-foreground">No recurring snapshots yet.</p>
      <form v-if="canManage && free.length" class="flex flex-col gap-4 rounded-2xl border p-4" @submit.prevent="add">
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField id="ss-interval" label="Every" :error="errors.interval">
            <Select v-model="form.interval"><SelectTrigger id="ss-interval" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="i in free" :key="i" :value="i">{{ intervals[i] }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField id="ss-keep" label="Keep" :error="errors.keep" hint="The newest snapshots kept (up to 8).">
            <Input id="ss-keep" v-model="form.keep" class="h-10 font-mono" inputmode="numeric" />
          </FormField>
          <FormField v-if="form.interval === 'weekly'" id="ss-weekday" label="On" :error="errors.day">
            <Select v-model="form.day"><SelectTrigger id="ss-weekday" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="(d, i) in weekdays" :key="d" :value="String(i + 1)">{{ d }}</SelectItem></SelectContent></Select>
          </FormField>
          <FormField v-else-if="form.interval === 'monthly'" id="ss-monthday" label="Day of the month" :error="errors.day" hint="1 to 28.">
            <Input id="ss-monthday" v-model="form.day" class="h-10 font-mono" inputmode="numeric" />
          </FormField>
          <FormField :id="form.interval === 'hourly' ? 'ss-minute' : 'ss-hour'" :label="form.interval === 'hourly' ? 'At minute' : 'At (hour : minute)'" :error="errors.hour ?? errors.minute">
            <div class="flex items-center gap-2">
              <Input v-if="form.interval !== 'hourly'" id="ss-hour" v-model="form.hour" class="h-10 min-w-0 flex-1 font-mono" inputmode="numeric" aria-label="Hour (0 to 23)" />
              <span v-if="form.interval !== 'hourly'" aria-hidden="true">:</span>
              <Input id="ss-minute" v-model="form.minute" class="h-10 min-w-0 flex-1 font-mono" inputmode="numeric" aria-label="Minute (0 to 59)" />
            </div>
          </FormField>
          <FormField id="ss-tz" label="Timezone" :error="errors.timezone">
            <Select v-model="form.timezone"><SelectTrigger id="ss-tz" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent class="max-h-72"><SelectItem v-for="z in zones" :key="z" :value="z">{{ z }}</SelectItem></SelectContent></Select>
          </FormField>
        </div>
        <Button type="submit" class="self-start" :disabled="busy"><Plus class="size-4" aria-hidden="true" />{{ busy ? 'Adding…' : 'Add schedule' }}</Button>
      </form>
    </DialogContent>
  </Dialog>
</template>
