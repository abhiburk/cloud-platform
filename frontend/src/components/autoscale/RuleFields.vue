<script setup lang="ts">
import FormField from '@/components/forms/FormField.vue'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { FieldErrors } from '@/lib/api'
import type { ScaleRule } from '@/lib/autoscale'

/** One scaling rule: "Add a machine when CPU is above 70 % for 3 minutes". */
const rule = defineModel<ScaleRule>({ required: true })
defineProps<{ id: string; title: string; word: 'above' | 'below'; errors: FieldErrors; field: string }>()
</script>

<template>
  <fieldset class="flex flex-col gap-2 rounded-2xl border p-4">
    <legend class="px-1 text-sm font-semibold">{{ title }}</legend>
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
      <FormField :id="`${id}-metric`" label="Average" :error="errors[`${field}.metric`]">
        <Select v-model="rule.metric">
          <SelectTrigger :id="`${id}-metric`" class="h-10 w-full"><SelectValue /></SelectTrigger>
          <SelectContent><SelectItem value="cpu">CPU</SelectItem><SelectItem value="memory">Memory</SelectItem></SelectContent>
        </Select>
      </FormField>
      <FormField :id="`${id}-threshold`" :label="`Is ${word} (%)`" :error="errors[`${field}.threshold`]"><Input :id="`${id}-threshold`" v-model.number="rule.threshold" type="number" min="1" max="99" class="h-10" /></FormField>
      <FormField :id="`${id}-minutes`" label="For (minutes)" :error="errors[`${field}.minutes`]"><Input :id="`${id}-minutes`" v-model.number="rule.minutes" type="number" min="1" max="60" class="h-10" /></FormField>
    </div>
  </fieldset>
</template>
