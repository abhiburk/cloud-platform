<script setup lang="ts">
import type { ChargeBreakdown } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'

/** The items one hourly charge paid for, and how it was paid (trial credit, wallet). */
defineProps<{ breakdown: ChargeBreakdown }>()
const signed = (amount: string, currency: string) => (amount.startsWith('-') ? `−${formatMoney(amount.slice(1), currency)}` : formatMoney(amount, currency))
</script>

<template>
  <div class="flex flex-col gap-2 text-[13px]">
    <p v-if="!breakdown.items.length" class="text-muted-foreground">No breakdown for this charge (it was made before charges were itemised).</p>
    <div v-for="(i, n) in breakdown.items" :key="n" class="flex justify-between gap-4">
      <span class="min-w-0 break-words text-foreground/80">{{ i.description }}</span><span class="shrink-0 font-mono">{{ signed(i.amount.amount, i.amount.currency) }}</span>
    </div>
    <div v-if="breakdown.promotional && Number(breakdown.promotional.amount) > 0" class="flex flex-wrap gap-x-4 gap-y-1 border-t pt-2 text-muted-foreground">
      <span>Paid with trial credit: <span class="font-mono text-foreground">{{ formatMoney(breakdown.promotional.amount, breakdown.promotional.currency) }}</span></span>
      <span v-if="breakdown.cash">From your wallet: <span class="font-mono text-foreground">{{ formatMoney(breakdown.cash.amount, breakdown.cash.currency) }}</span></span>
    </div>
    <p class="text-[12px] text-muted-foreground">Estimates include tax; the usage statement at the end of the period has the final amounts.</p>
  </div>
</template>
