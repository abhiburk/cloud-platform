<script setup lang="ts">
import { computed, watch } from 'vue'

import { earlyTerminationText, type BillingCycle, type CycleInfo, type PaidMonthlyByCycle } from '@/lib/compute'

/**
 * How you pay: Hourly · Monthly · Yearly · any other cycle on offer, at the top of an order summary (a payment choice,
 * not a service). A term longer than a month can be paid upfront or monthly (a commitment for the term) where
 * CloudBill has a commitment for it.
 */
const model = defineModel<BillingCycle>({ required: true })
const paidMonthly = defineModel<boolean>('paidMonthly', { default: false })
const props = defineProps<{ cycles: CycleInfo[]; rules?: PaidMonthlyByCycle | null }>()
const chosen = computed(() => props.cycles.find((c) => c.code === model.value))
const rule = computed(() => props.rules?.[model.value] ?? null)
// What is chosen can't be paid monthly (no commitment for it): back to upfront.
watch(rule, (r) => { if (!r) paidMonthly.value = false })
const pill = (on: boolean) => on ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'
const period = computed(() => chosen.value?.unit ?? 'period')
</script>

<template>
  <div v-if="cycles.length > 1" role="radiogroup" aria-label="How you pay" class="grid gap-1 rounded-xl bg-muted p-1" :style="{ gridTemplateColumns: `repeat(${Math.min(cycles.length, 3)}, minmax(0, 1fr))` }">
    <button
      v-for="c in cycles"
      :key="c.code"
      type="button"
      role="radio"
      :aria-checked="model === c.code"
      class="rounded-lg px-2 py-2 text-sm font-semibold transition-colors"
      :class="pill(model === c.code)"
      @click="model = c.code"
    >{{ c.label }}</button>
  </div>
  <div v-if="rule" role="radiogroup" :aria-label="`Pay the ${period}`" class="grid grid-cols-2 rounded-xl bg-muted p-1">
    <button type="button" role="radio" :aria-checked="!paidMonthly" class="rounded-lg px-2 py-1.5 text-[13px] font-semibold transition-colors" :class="pill(!paidMonthly)" @click="paidMonthly = false">Pay upfront</button>
    <button type="button" role="radio" :aria-checked="paidMonthly" class="rounded-lg px-2 py-1.5 text-[13px] font-semibold transition-colors" :class="pill(paidMonthly)" @click="paidMonthly = true">Pay monthly</button>
  </div>
  <p class="text-[13px] text-muted-foreground">
    <template v-if="rule && paidMonthly">The price for {{ period === 'year' ? 'the year' : period }} in {{ chosen?.months ?? 12 }} monthly instalments: you commit to the term. {{ earlyTerminationText(rule) }}</template>
    <template v-else>
      {{ model === 'hourly' ? 'Pay for the hours it exists. Delete any time.' : model === 'monthly' ? 'A fixed price, charged at the start of each month.' : `A fixed price, charged upfront for ${period === 'year' ? 'the year' : `each ${period}`}.` }}
      <template v-if="model !== 'hourly'"> Deleting early credits the unused time back.</template>
    </template>
  </p>
</template>
