<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { billingApi } from '@/lib/billing'
import { dateText } from '@/lib/dates'
import { addAmounts, daysAt, percentOf } from '@/lib/money'
import { formatMoney } from '@/lib/onboarding'

/**
 * The dashboard's billing at a glance, from the billing overview (the same request as the Billing page): prepaid, the
 * wallet and how long it lasts; pay later, what is owed and the credit used. Then this month, the budget and the next
 * renewal.
 */
const props = defineProps<{ org: string }>()
const { data } = useQuery({ queryKey: computed(() => ['billing-overview', props.org]), queryFn: () => billingApi.overview(props.org) })
const prepaid = computed(() => data.value?.balance.payment_model === 'prepaid')
const m = (v: string | null | undefined) => formatMoney(v ?? '0', data.value?.balance.currency ?? 'INR')
const wallet = computed(() => data.value?.balance.wallet ?? null)
const credit = computed(() => data.value?.balance.credit ?? null)
const trial = computed(() => data.value?.balance.trial ?? null)
// The trial credit is spent before the wallet, so it counts toward how long things can run.
const days = computed(() => (wallet.value ? daysAt(addAmounts([wallet.value.available.amount, trial.value?.amount ?? '0']), data.value?.running?.daily.amount) : null))
const creditUsed = computed(() => percentOf(credit.value?.used?.amount, credit.value?.limit?.amount))
const budgetShare = computed(() => percentOf(data.value?.budget?.spend.amount, data.value?.budget?.amount?.amount))
const nextRenewal = computed(() => {
  const dates = (data.value?.terms ?? []).flatMap((t) => [t.commitment?.installments.next?.due_at ? { at: t.commitment.installments.next.due_at, amount: t.commitment.installments.next.amount } : null, t.renews_at ? { at: t.renews_at, amount: t.next_amount } : null]).filter((x) => x !== null)
  return dates.sort((a, b) => a!.at.localeCompare(b!.at))[0] ?? null
})
const bar = (share: number) => (share >= 90 ? 'bg-destructive' : share >= 70 ? 'bg-warning' : 'bg-sidebar-primary')
</script>

<template>
  <Skeleton v-if="!data" class="h-56 rounded-[22px]" />
  <template v-else>
    <section class="flex flex-col gap-2 rounded-[22px] bg-sidebar p-6 text-sidebar-foreground">
      <template v-if="prepaid && wallet">
        <span class="text-[13px]">Wallet balance</span>
        <span class="font-mono text-3xl font-bold text-white">{{ m(wallet.available.amount) }}</span>
        <span v-if="trial" class="text-[13px]"><span class="font-mono font-semibold text-white">+ {{ m(trial.amount) }}</span> trial credit<template v-if="trial.expires_at"> until {{ dateText(trial.expires_at) }}</template></span>
        <span class="text-[13px]">{{ days !== null && data.running ? `About ${days} day${days === 1 ? '' : 's'} at ${m(data.running.daily.amount)} a day` : 'Nothing runs hourly right now' }}</span>
        <div v-if="days !== null" class="h-1.5 rounded-full bg-white/15"><div class="h-1.5 rounded-full" :class="bar(100 - Math.min(100, (days / 30) * 100))" :style="{ width: `${Math.min(100, (days / 30) * 100)}%` }" /></div>
        <div class="mt-2 flex flex-wrap gap-2">
          <Button as-child variant="secondary" size="sm"><RouterLink :to="{ name: 'add-funds' }">Add funds</RouterLink></Button>
          <Button as-child variant="outline" size="sm" class="border-white/30 bg-transparent text-white shadow-none hover:bg-white/10 hover:text-white"><RouterLink :to="{ name: 'billing' }">Billing</RouterLink></Button>
        </div>
      </template>
      <template v-else>
        <span class="text-[13px]">To pay</span>
        <span class="font-mono text-3xl font-bold text-white">{{ m(data.due.amount.amount) }}</span>
        <span class="text-[13px]">{{ data.due.count ? `${data.due.count} invoice${data.due.count === 1 ? '' : 's'} due` : 'All invoices are paid' }}</span>
        <template v-if="credit?.limit && creditUsed !== null">
          <div class="flex justify-between text-[12.5px]"><span>Credit used</span><span class="font-mono">{{ m(credit.used?.amount) }} of {{ m(credit.limit.amount) }}</span></div>
          <div class="h-1.5 rounded-full bg-white/15"><div class="h-1.5 rounded-full" :class="bar(creditUsed)" :style="{ width: `${Math.min(100, creditUsed)}%` }" /></div>
        </template>
        <div class="mt-2 flex flex-wrap gap-2">
          <Button v-if="data.due.count" as-child variant="secondary" size="sm"><RouterLink :to="{ name: 'invoices.index', query: { status: 'open' } }">Pay now</RouterLink></Button>
          <Button as-child variant="outline" size="sm" class="border-white/30 bg-transparent text-white shadow-none hover:bg-white/10 hover:text-white"><RouterLink :to="{ name: 'billing' }">Billing</RouterLink></Button>
        </div>
      </template>
    </section>
    <section class="flex flex-col gap-2 rounded-[22px] border bg-card p-6 text-sm">
      <h2 class="text-[17px] font-bold">This month</h2>
      <div class="flex justify-between"><span class="text-muted-foreground">So far, before tax</span><span class="font-mono font-semibold">{{ data.months?.this ? m(data.months.this.total) : '—' }}</span></div>
      <template v-if="data.budget?.amount">
        <div class="flex justify-between"><span class="text-muted-foreground">Budget</span><span class="font-mono">{{ m(data.budget.amount.amount) }} · {{ budgetShare ?? 0 }}%</span></div>
        <div class="h-1.5 rounded-full bg-muted"><div class="h-1.5 rounded-full" :class="(budgetShare ?? 0) >= 100 ? 'bg-destructive' : (budgetShare ?? 0) >= 80 ? 'bg-warning-foreground' : 'bg-primary'" :style="{ width: `${Math.min(100, budgetShare ?? 0)}%` }" /></div>
      </template>
      <div v-if="nextRenewal" class="mt-1 flex justify-between"><span class="text-muted-foreground">Next renewal</span><span>{{ dateText(nextRenewal.at).replace(/ \d{4}$/, '') }}<template v-if="nextRenewal.amount"> · <span class="font-mono">{{ m(nextRenewal.amount.amount) }}</span></template></span></div>
    </section>
  </template>
</template>
