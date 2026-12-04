<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, type Machine } from '@/lib/compute'

/** The machine settings (CloudStack's VM details) the provider lets customers change; changed while it is stopped. */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const queries = useQueryClient()
const key = computed(() => ['machine-settings', props.org, props.machine.id])
const { data } = useQuery({ queryKey: key, queryFn: () => computeApi.settings(props.org, props.machine.id) })
const values = ref<Record<string, string>>({})
watch(data, (d) => { values.value = Object.fromEntries((d ?? []).map((s) => [s.key, s.value ?? ''])) }, { immediate: true })
const changed = computed(() => (data.value ?? []).filter((s) => (values.value[s.key] ?? '') !== (s.value ?? '')))
const stopped = computed(() => props.machine.status === 'stopped')
const error = ref('')
const busy = ref(false)
async function save(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    await computeApi.updateSettings(props.org, props.machine.id, Object.fromEntries(changed.value.map((s) => [s.key, values.value[s.key]?.trim() || null])))
    toast.success('Settings saved', { description: 'They apply when the machine next starts.' })
    await queries.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    error.value = fieldErrors(e)?.settings ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Settings" :hint="stopped ? 'Applied when the machine next starts.' : 'Stop the machine to change them.'">
      <Button v-if="canManage && data?.length" size="sm" :disabled="!stopped || busy || !changed.length" @click="save">{{ busy ? 'Saving…' : 'Save changes' }}</Button>
    </SectionHeader>
    <p v-if="error" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ error }}</p>
    <p v-if="data && !data.length" class="text-sm text-muted-foreground">There are no settings to change for this machine.</p>
    <dl v-else-if="data" class="grid gap-4 sm:grid-cols-2">
      <div v-for="s in data" :key="s.key" class="flex flex-col gap-1.5">
        <dt><label :for="`vm-setting-${s.key}`" class="font-mono text-[13px] font-semibold">{{ s.key }}</label></dt>
        <dd>
          <Select v-if="s.options.length" v-model="values[s.key]" :disabled="!canManage || !stopped">
            <SelectTrigger :id="`vm-setting-${s.key}`" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Not set" /></SelectTrigger>
            <SelectContent><SelectItem v-for="o in s.options" :key="o" :value="o">{{ o }}</SelectItem></SelectContent>
          </Select>
          <Input v-else :id="`vm-setting-${s.key}`" v-model="values[s.key]" class="h-10 font-mono" placeholder="Not set" :disabled="!canManage || !stopped" />
        </dd>
      </div>
    </dl>
  </section>
</template>
