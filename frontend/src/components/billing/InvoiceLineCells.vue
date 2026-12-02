<script setup lang="ts">
import { partText, periodText, type InvoiceDetail } from '@/lib/billing'

/** One invoice line's cells: what it is (and which part of its resource), period, quantity × rate, amount, tax, total. */
defineProps<{ line: InvoiceDetail['lines'][number]; timezone: string; money: (amount: string) => string; indent?: boolean }>()
const nonZero = (amount: string) => Number(amount) !== 0
</script>

<template>
  <td class="py-3 pr-3" :class="indent ? 'pl-12' : 'px-6'">
    <span v-if="indent && line.part" class="mr-2 rounded-md bg-muted px-1.5 py-0.5 text-[11px] font-semibold text-muted-foreground">{{ partText[line.part] ?? line.part }}</span>{{ line.description }}
    <p v-if="line.period" class="text-[12px] text-muted-foreground">{{ periodText(line.period, timezone) }}</p>
  </td>
  <td class="px-3 py-3 text-right font-mono">{{ line.quantity ?? '' }}</td>
  <td class="px-3 py-3 text-right font-mono">{{ line.unit_amount ?? '' }}</td>
  <td class="px-3 py-3 text-right font-mono">{{ money(line.amount) }}<p v-if="nonZero(line.discount)" class="text-[12px] text-muted-foreground">−{{ money(line.discount) }}</p></td>
  <td class="px-3 py-3 text-right font-mono">{{ money(line.tax) }}</td>
  <td class="px-6 py-3 text-right font-mono font-semibold">{{ money(line.total) }}</td>
</template>
