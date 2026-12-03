<script setup lang="ts">
import type { Instalments } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'

/** A long term paid monthly, in an order summary: what is charged now, then the instalments and the term's total (CloudBill's quote). */
defineProps<{ instalments: Instalments; fetching?: boolean }>()
</script>

<template>
  <div class="rounded-2xl bg-muted p-4">
    <p class="text-[13px] text-muted-foreground">Charged now</p>
    <p class="font-mono text-2xl font-bold" :class="fetching ? 'opacity-60' : ''">{{ formatMoney((instalments.now ?? instalments.first).amount, instalments.first.currency) }}</p>
    <p class="mt-1 text-[13px] text-muted-foreground">
      Then {{ instalments.count - 1 }} monthly instalments of about {{ formatMoney(instalments.first.amount, instalments.first.currency) }}:
      {{ formatMoney(instalments.total.amount, instalments.total.currency) }} for the term.
    </p>
  </div>
</template>
