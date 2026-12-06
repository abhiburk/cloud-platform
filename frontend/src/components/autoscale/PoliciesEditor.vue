<script setup lang="ts">
import { Plus, Trash2 } from 'lucide-vue-next'
import { computed } from 'vue'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { FieldErrors } from '@/lib/api'
import { newPolicy, operatorText, type Counter, type Operator, type Policy } from '@/lib/autoscale'

/**
 * A group's scale-up or scale-down policies (`action`), as CloudStack's form has them: each with a name, a duration, a
 * quiet time and its conditions (counter, operator, threshold). Edits the whole list (`v-model`), the other action's
 * policies left as they are. Errors are keyed as the API's: policies.<index>.….
 */
const policies = defineModel<Policy[]>({ required: true })
const props = defineProps<{ action: Policy['action']; counters: Counter[]; errors: FieldErrors; disabled?: boolean }>()
const mine = computed(() => policies.value.map((p, index) => ({ p, index })).filter((x) => x.p.action === props.action))
const up = computed(() => props.action === 'ScaleUp')
const operators = Object.entries(operatorText) as [Operator, string][]

function add(): void {
  policies.value = [...policies.value, newPolicy(props.action, props.counters, mine.value.length + 1)]
}
function remove(index: number): void {
  policies.value = policies.value.filter((_, i) => i !== index)
}
function addCondition(index: number): void {
  const p = policies.value[index]!
  p.conditions = [...p.conditions, { counter_id: props.counters[0]?.id ?? '', operator: up.value ? 'GT' : 'LT', threshold: up.value ? 70 : 30 }]
}
function removeCondition(index: number, k: number): void {
  const p = policies.value[index]!
  p.conditions = p.conditions.filter((_, i) => i !== k)
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <p v-if="!mine.length" class="rounded-xl bg-warning px-3 py-2 text-[13px] text-warning-foreground">Add at least one {{ up ? 'scale-up' : 'scale-down' }} policy.</p>
    <fieldset v-for="({ p, index }, n) in mine" :key="index" class="flex flex-col gap-3 rounded-2xl border p-4" :disabled="disabled">
      <legend class="px-1 text-sm font-semibold">{{ up ? 'Scale-up' : 'Scale-down' }} policy {{ n + 1 }}</legend>
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-[minmax(0,1fr)_9rem_9rem_auto] sm:items-end">
        <FormField :id="`policy-${index}-name`" label="Name" :error="errors[`policies.${index}.name`]"><Input :id="`policy-${index}-name`" v-model="p.name" class="h-10 font-mono" /></FormField>
        <FormField :id="`policy-${index}-duration`" label="Duration (sec)" :error="errors[`policies.${index}.duration_seconds`]"
          tooltip="The duration in which the conditions have to be true before action is taken.">
          <Input :id="`policy-${index}-duration`" v-model.number="p.duration_seconds" type="number" min="30" class="h-10" /></FormField>
        <FormField :id="`policy-${index}-quiet`" label="Quiet time (sec)" :error="errors[`policies.${index}.quiet_seconds`]"
          tooltip="The cool down period in which the policy should not be evaluated after the action has been taken.">
          <Input :id="`policy-${index}-quiet`" v-model.number="p.quiet_seconds" type="number" min="0" class="h-10" /></FormField>
        <Button type="button" variant="danger-ghost" size="icon" :aria-label="`Remove ${up ? 'scale-up' : 'scale-down'} policy ${n + 1}`" :disabled="disabled" @click="remove(index)"><Trash2 class="size-4" aria-hidden="true" /></Button>
      </div>
      <div class="flex flex-col gap-2">
        <p class="text-sm font-semibold">Conditions <span class="font-normal text-muted-foreground">(all must hold)</span></p>
        <div v-for="(c, k) in p.conditions" :key="k" class="grid grid-cols-1 gap-3 sm:grid-cols-[minmax(0,1fr)_12rem_8rem_auto] sm:items-end">
          <FormField :id="`policy-${index}-c${k}-counter`" label="Counter" :error="errors[`policies.${index}.conditions.${k}.counter_id`]" tooltip="What is measured: averaged over the group's machines.">
            <Select v-model="c.counter_id">
              <SelectTrigger :id="`policy-${index}-c${k}-counter`" class="h-10 w-full"><SelectValue placeholder="Choose a counter" /></SelectTrigger>
              <SelectContent><SelectItem v-for="ct in counters" :key="ct.id" :value="ct.id">{{ ct.name }}</SelectItem></SelectContent>
            </Select>
          </FormField>
          <FormField :id="`policy-${index}-c${k}-operator`" label="Operator" :error="errors[`policies.${index}.conditions.${k}.operator`]"
            tooltip="Relational operator to be used with the threshold.">
            <Select v-model="c.operator">
              <SelectTrigger :id="`policy-${index}-c${k}-operator`" class="h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="[value, text] in operators" :key="value" :value="value">{{ text }}</SelectItem></SelectContent>
            </Select>
          </FormField>
          <FormField :id="`policy-${index}-c${k}-threshold`" label="Threshold" :error="errors[`policies.${index}.conditions.${k}.threshold`]"
            tooltip="Value for which the counter will be evaluated with the operator selected.">
            <Input :id="`policy-${index}-c${k}-threshold`" v-model.number="c.threshold" type="number" min="0" class="h-10" /></FormField>
          <Button type="button" variant="danger-ghost" size="icon" :aria-label="`Remove condition ${k + 1}`" :disabled="disabled || p.conditions.length === 1" @click="removeCondition(index, k)"><Trash2 class="size-4" aria-hidden="true" /></Button>
        </div>
        <Button type="button" variant="ghost" size="sm" class="self-start" :disabled="disabled || p.conditions.length >= 5" @click="addCondition(index)"><Plus class="size-4" aria-hidden="true" />Add condition</Button>
      </div>
    </fieldset>
    <Button type="button" variant="outline" class="self-start bg-card shadow-none" :disabled="disabled || policies.length >= 10" @click="add"><Plus class="size-4" aria-hidden="true" />Add {{ up ? 'scale-up' : 'scale-down' }} policy</Button>
  </div>
</template>
