<script setup lang="ts">
import type { BillingCycle } from '@/lib/compute'

/** How you pay: Hourly · Monthly · Yearly, at the top of an order summary (a payment choice, not a service). */
const model = defineModel<BillingCycle>({ required: true })
defineProps<{ cycles: { code: BillingCycle; label: string }[] }>()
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
      :class="model === c.code ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'"
      @click="model = c.code"
    >{{ c.label }}</button>
  </div>
  <p class="text-[13px] text-muted-foreground">
    {{ model === 'hourly' ? 'Pay for the hours it exists. Delete any time.' : model === 'monthly' ? 'A fixed price, charged at the start of each month.' : 'A fixed price, charged upfront for the year.' }}
    <template v-if="model !== 'hourly'"> Deleting early credits the unused time back.</template>
  </p>
</template>
