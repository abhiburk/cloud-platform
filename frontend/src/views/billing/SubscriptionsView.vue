<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { HardDrive, Network as NetworkIcon, Receipt, Server } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, useBalance, type Subscription } from '@/lib/billing'
import { computeApi, networkApi, storageApi } from '@/lib/compute'
import { dateText } from '@/lib/dates'
import { addAmounts } from '@/lib/money'
import { formatMoney } from '@/lib/onboarding'
import { matches } from '@/lib/search'
import { useAuth } from '@/stores/auth'

/**
 * Subscriptions: everything the organization has bought and is billed for now — machines (with their IPv4 and licence),
 * volumes, networks and plans — how each is billed, when a term renews and for how much, and what it has run up since
 * the last invoice. Before tax. "Renewing soon" is what was the Renewals page.
 */
type Show = 'all' | 'renewing' | 'hourly' | 'monthly' | 'annual'
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: rows, error } = useQuery({ queryKey: computed(() => ['subscriptions', org.value]), queryFn: () => billingApi.subscriptions(org.value), enabled: computed(() => auth.can('billing.view')) })
const { data: balance } = useBalance(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))

const icon = { machine: Server, volume: HardDrive, network: NetworkIcon, other: Receipt }
const kindText = { machine: 'Virtual machine', volume: 'Volume', network: 'Network', other: 'Other' }
const billingText: Record<string, string> = { hourly: 'Hourly', monthly: 'Monthly', annual: 'Yearly', quarterly: 'Quarterly' }
const days = (iso: string) => Math.max(0, Math.ceil((new Date(iso).getTime() - Date.now()) / 86_400_000))
const renewingSoon = (s: Subscription) => !!s.term?.renews_at && !s.term.switch && days(s.term.renews_at) <= 30

// The filter lives in the address, so a reminder can link straight to "renewing soon".
const show = computed<Show>({
  get: () => (['renewing', 'hourly', 'monthly', 'annual'].includes(String(route.query.show)) ? (route.query.show as Show) : 'all'),
  set: (v) => router.replace({ query: { ...route.query, show: v === 'all' ? undefined : v } }),
})
const search = ref('')
const count = (f: (s: Subscription) => boolean) => (rows.value ?? []).filter(f).length
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: rows.value?.length },
  { value: 'renewing' as const, label: 'Renewing soon', count: count(renewingSoon) },
  { value: 'hourly' as const, label: 'Hourly', count: count((s) => s.billing === 'hourly') },
  { value: 'monthly' as const, label: 'Monthly', count: count((s) => s.billing === 'monthly') },
  { value: 'annual' as const, label: 'Yearly', count: count((s) => s.billing === 'annual') },
])
const shown = computed(() => {
  const list = (rows.value ?? []).filter((s) => (show.value === 'all' || (show.value === 'renewing' ? renewingSoon(s) : s.billing === show.value))
    && matches(search.value, s.name, kindText[s.kind], s.project?.name, ...s.details))
  // Renewing soon: soonest first; otherwise as the server orders them (by kind, then name).
  return show.value === 'renewing' ? [...list].sort((a, b) => a.term!.renews_at!.localeCompare(b.term!.renews_at!)) : list
})

// What renews in the next 30 days, and whether a prepaid wallet covers it.
const soon = computed(() => (rows.value ?? []).filter(renewingSoon))
const soonTotal = computed(() => addAmounts(soon.value.map((s) => s.term!.next_amount.amount)))
const currency = computed(() => soon.value[0]?.term?.next_amount.currency ?? balance.value?.currency ?? 'INR')
const short = computed(() => balance.value?.wallet && Number(balance.value.wallet.available.amount) < Number(soonTotal.value))

const link = (s: Subscription) => s.id === null ? null
  : s.kind === 'machine' ? { name: 'virtual-machines.show', params: { virtualMachine: s.id, tab: 'billing' } }
    : s.kind === 'network' ? { name: 'networks.show', params: { network: s.id } }
      : s.kind === 'volume' ? { name: 'volumes.index' } : null

const busy = ref('')
async function switchAtEnd(s: Subscription, on: boolean): Promise<void> {
  busy.value = s.key
  try {
    const api = s.kind === 'machine' ? computeApi : s.kind === 'volume' ? storageApi : networkApi
    if (on) await api.changeBilling(org.value, s.id!, 'hourly', 'term_end')
    else await api.cancelBillingSwitch(org.value, s.id!)
    await queries.invalidateQueries({ queryKey: ['subscriptions', org.value] })
    toast.success(on ? `${s.name} switches to hourly when its term ends` : `${s.name} keeps renewing`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = ''
  }
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Subscriptions" :description="`Everything ${auth.organization?.name} has bought and is billed for now: how each is billed, when terms renew and what it has cost since the last invoice, before tax.`" />
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!rows" class="h-64 rounded-[22px]" />
    <section v-else-if="!rows.length" class="rounded-[22px] border bg-card p-10 text-center text-sm text-muted-foreground">Nothing is billed yet. Machines, volumes and networks appear here once they run.</section>
    <template v-else>
      <section class="flex flex-wrap items-center gap-x-8 gap-y-3 rounded-[22px] border bg-card p-6">
        <div><p class="text-[13px] text-muted-foreground">Subscriptions</p><p class="font-mono text-2xl font-bold">{{ rows.length }}</p></div>
        <div><p class="text-[13px] text-muted-foreground">Renewing in the next 30 days</p><p class="font-mono text-2xl font-bold">{{ formatMoney(soonTotal, currency) }}<span class="ml-2 text-sm font-medium text-muted-foreground">{{ soon.length }} {{ soon.length === 1 ? 'term' : 'terms' }}</span></p></div>
        <p v-if="short" class="max-w-sm text-sm text-destructive sm:ml-auto">Your wallet has {{ formatMoney(balance!.wallet!.available.amount, currency) }}: <RouterLink :to="{ name: 'add-funds' }" class="font-semibold underline">add funds</RouterLink> so they renew.</p>
        <p v-else class="max-w-sm text-[13px] text-muted-foreground sm:ml-auto">Billing members get a reminder a week before each renewal.</p>
      </section>

      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="show" :options="tabs" label="Filter subscriptions" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search subscriptions" />
      </div>

      <p v-if="!shown.length" class="text-muted-foreground">{{ search ? 'Nothing matches your search.' : 'Nothing here.' }}</p>
      <ul v-else class="divide-y overflow-hidden rounded-[22px] border bg-card">
        <li v-for="s in shown" :key="s.key" class="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-4 sm:gap-x-5 sm:px-5">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><component :is="icon[s.kind]" class="size-5" aria-hidden="true" /></span>
          <div class="min-w-0 flex-[1_1_160px]">
            <p class="flex flex-wrap items-center gap-2 font-semibold">
              <RouterLink v-if="link(s)" :to="link(s)!" class="min-w-0 truncate hover:underline">{{ s.name }}</RouterLink>
              <span v-else class="min-w-0 truncate">{{ s.name ?? 'A subscription' }}</span>
              <span class="rounded-full bg-muted px-2 py-0.5 text-[11px] font-semibold text-muted-foreground">{{ s.paid_monthly ? 'Yearly, paid monthly' : billingText[s.billing ?? ''] ?? s.billing }}</span>
              <span v-if="s.project" class="rounded-full bg-secondary px-2 py-0.5 text-[11px] font-semibold text-secondary-foreground">{{ s.project.name }}</span>
            </p>
            <p class="text-[13px] text-muted-foreground">
              {{ [kindText[s.kind], ...s.details].join(' · ') }}<template v-if="s.since"> · since {{ dateText(s.since) }}</template>
            </p>
            <p v-if="s.term?.commitment" class="text-[13px] text-muted-foreground">
              Month {{ Math.max(1, s.term.commitment.installments.invoiced) }} of {{ s.term.commitment.installments.count }}<template v-if="s.term.commitment.term">, until {{ dateText(s.term.commitment.term.end) }}</template><template v-if="s.term.commitment.installments.next?.amount">
                · next instalment <span class="font-mono">{{ formatMoney(s.term.commitment.installments.next.amount.amount, s.term.commitment.installments.next.amount.currency) }}</span><template v-if="s.term.commitment.installments.next.due_at"> on {{ dateText(s.term.commitment.installments.next.due_at) }}</template></template>
            </p>
            <p v-else-if="s.term?.period" class="text-[13px] text-muted-foreground">This term {{ dateText(s.term.period.start) }} – {{ dateText(s.term.period.end) }}, <span class="font-mono">{{ formatMoney(s.term.charged.amount, s.term.charged.currency) }}</span></p>
          </div>
          <div class="pl-[3.25rem] text-sm sm:pl-0 sm:text-right">
            <template v-if="s.term?.switch"><p class="font-semibold text-warning-foreground">Hourly from {{ dateText(s.term.period?.end ?? s.term.switch.at) }}</p><p class="text-[13px] text-muted-foreground">won't renew</p></template>
            <template v-else-if="s.term?.renews_at"><p class="font-semibold">Renews {{ dateText(s.term.renews_at) }}</p><p class="text-[13px] text-muted-foreground">in {{ days(s.term.renews_at) }} {{ days(s.term.renews_at) === 1 ? 'day' : 'days' }} · <span class="font-mono">{{ formatMoney(s.term.next_amount.amount, s.term.next_amount.currency) }}</span></p></template>
            <template v-else-if="s.term?.ends_at"><p class="font-semibold">Ends {{ dateText(s.term.ends_at) }}</p></template>
            <p v-else-if="s.so_far" class="font-mono font-semibold">{{ formatMoney(s.so_far.amount, s.so_far.currency) }}</p>
            <p v-if="!s.term && s.so_far" class="text-[13px] text-muted-foreground">since the last invoice</p>
            <p v-else-if="!s.term" class="text-[13px] text-muted-foreground">charged as it runs</p>
          </div>
          <template v-if="s.term && s.id && s.kind !== 'other' && !s.details.includes('Boot disk') && auth.can('resources.manage')">
            <Button v-if="s.term.switch" variant="outline" size="sm" class="ml-[3.25rem] sm:ml-0" :disabled="busy === s.key" @click="switchAtEnd(s, false)">Keep renewing</Button>
            <Button v-else-if="s.term.renews_at" variant="outline" size="sm" class="ml-[3.25rem] sm:ml-0" :disabled="busy === s.key" @click="switchAtEnd(s, true)">Hourly at term end</Button>
          </template>
        </li>
      </ul>
    </template>
  </div>
</template>
