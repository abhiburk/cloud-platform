<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { HardDrive, Network as NetworkIcon, Receipt, Server } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, partText, useBalance, type Term } from '@/lib/billing'
import { computeApi } from '@/lib/compute'
import { dateText } from '@/lib/dates'
import { addAmounts } from '@/lib/money'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Renewals: everything on a monthly or yearly term, soonest first — what the term cost, when it renews and for how
 * much (before tax). A machine can switch to hourly at the end of its term, so the next one is never charged.
 */
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: terms, error } = useQuery({ queryKey: computed(() => ['billing-terms', org.value]), queryFn: () => billingApi.terms(org.value), enabled: computed(() => auth.can('billing.view')) })
const { data: balance } = useBalance(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const icon = { machine: Server, volume: HardDrive, network: NetworkIcon, other: Receipt }
const cycleText: Record<string, string> = { monthly: 'Monthly', annual: 'Yearly', quarterly: 'Quarterly' }
const days = (iso: string) => Math.max(0, Math.ceil((new Date(iso).getTime() - Date.now()) / 86_400_000))
// What renews in the next 30 days (not switching away), and whether a prepaid wallet covers it.
const soon = computed(() => (terms.value ?? []).filter((t) => t.renews_at && !t.switch && days(t.renews_at) <= 30))
const soonTotal = computed(() => addAmounts(soon.value.map((t) => t.next_amount.amount)))
const currency = computed(() => terms.value?.[0]?.next_amount.currency ?? balance.value?.currency ?? 'INR')
const short = computed(() => balance.value?.wallet && Number(balance.value.wallet.available.amount) < Number(soonTotal.value))
const busy = ref('')
async function switchAtEnd(t: Term, on: boolean): Promise<void> {
  busy.value = t.key
  try {
    if (on) await computeApi.changeBilling(org.value, t.id!, 'hourly', 'term_end')
    else await computeApi.cancelBillingSwitch(org.value, t.id!)
    await queries.invalidateQueries({ queryKey: ['billing-terms', org.value] })
    toast.success(on ? `${t.name} switches to hourly when its term ends` : `${t.name} keeps renewing`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = ''
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Renewals" description="Everything on a monthly or yearly term: when it renews and for how much, before tax." />
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!terms" class="h-64 rounded-[22px]" />
    <section v-else-if="!terms.length" class="rounded-[22px] border bg-card p-10 text-center text-sm text-muted-foreground">Nothing is on a monthly or yearly term. Hourly resources are charged as they run.</section>
    <template v-else>
      <section class="flex flex-wrap items-center gap-x-8 gap-y-3 rounded-[22px] border bg-card p-6">
        <div><p class="text-[13px] text-muted-foreground">Renewing in the next 30 days</p><p class="font-mono text-2xl font-bold">{{ formatMoney(soonTotal, currency) }}</p></div>
        <div><p class="text-[13px] text-muted-foreground">Terms</p><p class="font-mono text-2xl font-bold">{{ soon.length }}</p></div>
        <p v-if="short" class="ml-auto max-w-sm text-sm text-destructive">Your wallet has {{ formatMoney(balance!.wallet!.available.amount, currency) }}: <RouterLink :to="{ name: 'add-funds' }" class="font-semibold underline">add funds</RouterLink> so they renew.</p>
        <p v-else class="ml-auto max-w-sm text-[13px] text-muted-foreground">Billing members get a reminder a week before each renewal.</p>
      </section>
      <ul class="divide-y overflow-hidden rounded-[22px] border bg-card">
        <li v-for="t in terms" :key="t.key" class="flex flex-wrap items-center gap-x-5 gap-y-2 px-5 py-4">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><component :is="icon[t.kind]" class="size-5" aria-hidden="true" /></span>
          <div class="min-w-0 flex-[1_1_220px]">
            <p class="flex flex-wrap items-center gap-2 font-semibold">
              <RouterLink v-if="t.kind === 'machine' && t.project" :to="{ name: 'virtual-machines.show', params: { virtualMachine: t.id!, tab: 'billing' } }" class="hover:underline">{{ t.name }}</RouterLink>
              <RouterLink v-else-if="t.kind === 'network' && t.project" :to="{ name: 'networks.show', params: { network: t.id! } }" class="hover:underline">{{ t.name }}</RouterLink>
              <span v-else>{{ t.name ?? 'A term' }}</span>
              <span class="rounded-full bg-muted px-2 py-0.5 text-[11px] font-semibold text-muted-foreground">{{ cycleText[t.cycle ?? ''] ?? t.cycle }}</span>
              <span v-if="t.project" class="rounded-full bg-secondary px-2 py-0.5 text-[11px] font-semibold text-secondary-foreground">{{ t.project.name }}</span>
            </p>
            <p class="text-[13px] text-muted-foreground">{{ t.parts.map((p) => partText[p.part ?? ''] ?? p.part).filter(Boolean).join(' · ') }}<template v-if="t.period"> · this term {{ dateText(t.period.start) }} – {{ dateText(t.period.end) }}, {{ formatMoney(t.charged.amount, t.charged.currency) }}</template></p>
          </div>
          <div class="text-right text-sm">
            <template v-if="t.switch"><p class="font-semibold text-warning-foreground">Hourly from {{ dateText(t.period?.end ?? t.switch.at) }}</p><p class="text-[13px] text-muted-foreground">won't renew</p></template>
            <template v-else-if="t.renews_at"><p class="font-semibold">Renews {{ dateText(t.renews_at) }}</p><p class="text-[13px] text-muted-foreground">in {{ days(t.renews_at) }} {{ days(t.renews_at) === 1 ? 'day' : 'days' }} · <span class="font-mono">{{ formatMoney(t.next_amount.amount, t.next_amount.currency) }}</span></p></template>
            <template v-else-if="t.ends_at"><p class="font-semibold">Ends {{ dateText(t.ends_at) }}</p></template>
          </div>
          <template v-if="t.kind === 'machine' && t.project && auth.can('resources.manage')">
            <Button v-if="t.switch" variant="outline" size="sm" :disabled="busy === t.key" @click="switchAtEnd(t, false)">Keep renewing</Button>
            <Button v-else-if="t.renews_at" variant="outline" size="sm" :disabled="busy === t.key" @click="switchAtEnd(t, true)">Hourly at term end</Button>
          </template>
        </li>
      </ul>
    </template>
  </div>
</template>
