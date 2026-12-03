<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { ChevronDown } from 'lucide-vue-next'
import { computed, ref } from 'vue'

import ChargeBreakdownList from '@/components/billing/ChargeBreakdownList.vue'
import { billingApi } from '@/lib/billing'
import { dateTimeText } from '@/lib/dates'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** Trial credit: how much was given, what is left, and each time it paid for something (with what). */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { data: credits } = useQuery({ queryKey: computed(() => ['trial-credits', org.value]), queryFn: () => billingApi.trialCredits(org.value), enabled: computed(() => auth.can('billing.view')) })
const open = ref<string | null>(null)
/** Active until a date, used up, or ended on its date. */
function status(c: { status: string | null; expires_at: string | null }): string {
  if (c.status === 'exhausted') return 'All of it has been used.'
  if (!c.expires_at) return ''
  return c.status === 'active' ? `Ends ${dateTimeText(c.expires_at)}.` : `Ended ${dateTimeText(c.expires_at)}.`
}
const used = (c: { amount: { amount: string }; remaining: { amount: string } }) => (Number(c.amount.amount) - Number(c.remaining.amount)).toFixed(2)
</script>

<template>
  <section v-for="c in credits ?? []" :key="c.id" aria-label="Trial credit" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <div class="flex flex-wrap items-start gap-x-8 gap-y-3">
      <div class="min-w-0 flex-1">
        <h2 class="text-[17px] font-bold">{{ c.kind === 'trial' ? 'Trial credit' : (c.reason ?? 'Credit') }}</h2>
        <p class="text-sm text-muted-foreground">Used before your wallet for what your services cost. {{ status(c) }}</p>
      </div>
      <dl class="flex gap-6 text-sm">
        <div><dt class="text-muted-foreground">Given</dt><dd class="font-mono font-semibold">{{ formatMoney(c.amount.amount, c.amount.currency) }}</dd></div>
        <div><dt class="text-muted-foreground">Used</dt><dd class="font-mono font-semibold">{{ formatMoney(used(c), c.amount.currency) }}</dd></div>
        <div><dt class="text-muted-foreground">Left</dt><dd class="font-mono font-semibold text-primary">{{ formatMoney(c.remaining.amount, c.remaining.currency) }}</dd></div>
      </dl>
    </div>
    <p v-if="!c.uses.length" class="text-sm text-muted-foreground">Not used yet.</p>
    <ul v-else class="flex flex-col divide-y rounded-2xl border">
      <li v-for="(u, n) in c.uses" :key="n">
        <button type="button" class="flex w-full items-center gap-3 px-4 py-3 text-left text-sm hover:bg-muted/50" :aria-expanded="open === `${c.id}:${n}`" @click="open = open === `${c.id}:${n}` ? null : `${c.id}:${n}`">
          <span class="min-w-0 flex-1">{{ u.invoice_id ? 'Paid towards an invoice' : 'Hourly charge' }} <span class="text-muted-foreground">· {{ u.used_at ? dateTimeText(u.used_at) : '' }}</span></span>
          <span class="font-mono">−{{ formatMoney(u.amount.amount, u.amount.currency) }}</span>
          <ChevronDown class="size-4 shrink-0 text-muted-foreground transition-transform" :class="open === `${c.id}:${n}` ? 'rotate-180' : ''" aria-hidden="true" />
        </button>
        <div v-if="open === `${c.id}:${n}`" class="px-4 pb-4"><ChargeBreakdownList :breakdown="{ items: u.items, promotional: null, cash: null }" /></div>
      </li>
    </ul>
  </section>
</template>
