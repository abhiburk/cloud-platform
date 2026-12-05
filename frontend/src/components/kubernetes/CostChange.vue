<script setup lang="ts">
import { computed } from 'vue'

import { formatMoney } from '@/lib/onboarding'

/**
 * Now → after, side by side with the change (as Resize shows a machine's): amounts before tax, exact (worked in the
 * smallest unit, never floats). `after` null: still being priced.
 */
const props = defineProps<{ rows: { label: string; before: string | null; after: string | null }[]; currency: string; heading?: string; afterLabel?: string; fetching?: boolean }>()
const cents = (amount: string) => {
  const [whole = '0', frac = ''] = amount.replace('-', '').split('.')
  const v = BigInt(whole) * 10000n + BigInt((frac + '0000').slice(0, 4))
  return amount.startsWith('-') ? -v : v
}
const shown = computed(() => props.rows.map((r) => {
  if (r.before === null || r.after === null) return { ...r, change: null }
  const d = cents(r.after) - cents(r.before)
  if (d === 0n) return { ...r, change: null }
  const abs = d < 0n ? -d : d
  const amount = `${abs / 10000n}.${String((abs % 10000n) / 100n).padStart(2, '0')}`
  return { ...r, change: `${d > 0n ? '+' : '−'}${formatMoney(amount, props.currency)}` }
}))
</script>

<template>
  <div class="rounded-xl bg-muted p-3 text-[13px]" :class="fetching ? 'opacity-60' : ''">
    <div class="grid grid-cols-[1fr_auto_auto] items-center gap-x-4 gap-y-2">
      <span class="text-[12px] whitespace-nowrap text-muted-foreground uppercase">{{ heading ?? 'Before tax' }}</span>
      <span class="text-right text-[12px] text-muted-foreground uppercase">Now</span>
      <span class="text-right text-[12px] text-muted-foreground uppercase">{{ afterLabel ?? 'After' }}</span>
      <template v-for="row in shown" :key="row.label">
        <span class="font-medium">{{ row.label }}</span>
        <span class="text-right font-mono text-muted-foreground" :class="row.change ? 'line-through decoration-muted-foreground/40' : ''">{{ row.before === null ? '—' : formatMoney(row.before, currency) }}</span>
        <span class="text-right font-mono font-semibold">{{ row.after === null ? '…' : formatMoney(row.after, currency) }}
          <span v-if="row.change" class="ml-1 rounded-full px-1.5 py-0.5 font-sans text-[11px] font-semibold whitespace-nowrap max-sm:mt-0.5 max-sm:ml-auto max-sm:block max-sm:w-fit" :class="row.change.startsWith('+') ? 'bg-warning text-warning-foreground' : 'bg-success text-success-foreground'">{{ row.change }}</span></span>
      </template>
    </div>
    <slot />
  </div>
</template>
