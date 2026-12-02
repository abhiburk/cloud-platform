<script setup lang="ts">
import { watch } from 'vue'

import { earlyTerminationText, type BillingCycle, type PaidMonthlyRules } from '@/lib/compute'

/**
 * How you pay: Hourly · Monthly · Yearly, at the top of an order summary (a payment choice, not a service). Yearly can
 * be paid upfront or monthly (12 instalments, a one-year commitment) where CloudBill has a commitment for it.
 */
const model = defineModel<BillingCycle>({ required: true })
const paidMonthly = defineModel<boolean>('paidMonthly', { default: false })
const props = defineProps<{ cycles: { code: BillingCycle; label: string }[]; rules?: PaidMonthlyRules | null }>()
// What is chosen can't be paid monthly (CloudBill has no commitment for it): back to upfront.
watch(() => props.rules, (r) => { if (!r) paidMonthly.value = false })
const pill = (on: boolean) => on ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'
</script>

<template>
  <div v-if="cycles.length > 1" role="radiogroup" aria-label="How you pay" class="grid rounded-xl bg-muted p-1" :style="{ gridTemplateColumns: `repeat(${cycles.length}, minmax(0, 1fr))` }">
    <button
      v-for="c in cycles"
      :key="c.code"
      type="button"
      role="radio"
      :aria-checked="model === c.code"
      class="rounded-lg px-2 py-2 text-sm font-semibold transition-colors"
      :class="pill(model === c.code)"
      @click="model = c.code; if (c.code !== 'annual') paidMonthly = false"
    >{{ c.label }}</button>
  </div>
  <div v-if="model === 'annual' && rules" role="radiogroup" aria-label="Pay the year" class="grid grid-cols-2 rounded-xl bg-muted p-1">
    <button type="button" role="radio" :aria-checked="!paidMonthly" class="rounded-lg px-2 py-1.5 text-[13px] font-semibold transition-colors" :class="pill(!paidMonthly)" @click="paidMonthly = false">Pay upfront</button>
    <button type="button" role="radio" :aria-checked="paidMonthly" class="rounded-lg px-2 py-1.5 text-[13px] font-semibold transition-colors" :class="pill(paidMonthly)" @click="paidMonthly = true">Pay monthly</button>
  </div>
  <p class="text-[13px] text-muted-foreground">
    <template v-if="model === 'annual' && paidMonthly">The yearly price in 12 monthly instalments: you commit to the year. {{ earlyTerminationText(rules) }}</template>
    <template v-else>
      {{ model === 'hourly' ? 'Pay for the hours it exists. Delete any time.' : model === 'monthly' ? 'A fixed price, charged at the start of each month.' : 'A fixed price, charged upfront for the year.' }}
      <template v-if="model !== 'hourly'"> Deleting early credits the unused time back.</template>
    </template>
  </p>
</template>
