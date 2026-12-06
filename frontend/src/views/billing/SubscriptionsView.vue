<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Boxes, ChevronDown, HardDrive, Info, Layers, Network as NetworkIcon, LifeBuoy, Puzzle, Receipt, Server } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { errorMessage } from '@/lib/api'
import { billingApi, useBalance, type Subscription } from '@/lib/billing'
import { computeApi, networkApi, storageApi } from '@/lib/compute'
import { dateText, dateTimeText, periodText, sinceText } from '@/lib/dates'
import { addAmounts } from '@/lib/money'
import { formatMoney } from '@/lib/onboarding'
import { matches } from '@/lib/search'
import { useAuth } from '@/stores/auth'

/**
 * Subscriptions: everything the organization is billed for — machines (with their IPv4 and licence), volumes, networks
 * — and, under "Ended", what it was. One compact row each (how it's billed, the next charge, the spend since the last
 * invoice); the rest opens under the row. Before tax. "Renewing soon" is what was the Renewals page.
 */
type Show = 'active' | 'renewing' | 'hourly' | 'monthly' | 'annual' | 'ended'
const PER_PAGE = 10
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const { data: rows, error } = useQuery({ queryKey: computed(() => ['subscriptions', org.value]), queryFn: () => billingApi.subscriptions(org.value), enabled: computed(() => auth.can('billing.view')) })
const { data: balance } = useBalance(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))

const icon = { machine: Server, volume: HardDrive, network: NetworkIcon, addon: Puzzle, service: LifeBuoy, kubernetes: Boxes, autoscale: Layers, other: Receipt }
const kindText = { machine: 'Virtual machine', volume: 'Volume', network: 'Network', addon: 'Add-on', service: 'Service', kubernetes: 'Kubernetes cluster', autoscale: 'Autoscale group', other: 'Other' }
const billingText: Record<string, string> = { hourly: 'Hourly', monthly: 'Monthly', annual: 'Yearly', quarterly: 'Quarterly' }
const days = (iso: string) => Math.max(0, Math.ceil((new Date(iso).getTime() - Date.now()) / 86_400_000))
const live = computed(() => (rows.value ?? []).filter((s) => !s.ended_at))
const renewingSoon = (s: Subscription) => !s.ended_at && !!s.term?.renews_at && !s.term.switch && days(s.term.renews_at) <= 30
const boot = (s: Subscription) => s.kind === 'volume' && s.details.includes('Boot disk')

// The filter lives in the address, so a reminder can link straight to "renewing soon".
const show = computed<Show>({
  get: () => (['renewing', 'hourly', 'monthly', 'annual', 'ended'].includes(String(route.query.show)) ? (route.query.show as Show) : 'active'),
  set: (v) => router.replace({ query: { ...route.query, show: v === 'active' ? undefined : v } }),
})
const search = ref('')
const count = (f: (s: Subscription) => boolean) => (rows.value ?? []).filter(f).length
const tabs = computed(() => [
  { value: 'active' as const, label: 'Active', count: live.value.length },
  { value: 'renewing' as const, label: 'Renewing soon', count: count(renewingSoon) },
  { value: 'hourly' as const, label: 'Hourly', count: count((s) => !s.ended_at && s.billing === 'hourly') },
  { value: 'monthly' as const, label: 'Monthly', count: count((s) => !s.ended_at && s.billing === 'monthly') },
  { value: 'annual' as const, label: 'Yearly', count: count((s) => !s.ended_at && s.billing === 'annual') },
  { value: 'ended' as const, label: 'Ended', count: count((s) => !!s.ended_at) },
])
const filtered = computed(() => {
  const list = (rows.value ?? []).filter((s) => (show.value === 'ended' ? !!s.ended_at : !s.ended_at && (show.value === 'active' || (show.value === 'renewing' ? renewingSoon(s) : s.billing === show.value)))
    && matches(search.value, s.name, kindText[s.kind], s.project?.name, ...s.details))
  // Renewing soon: soonest first; otherwise as the server orders them (by kind, then name; ended: most recent first).
  return show.value === 'renewing' ? [...list].sort((a, b) => a.term!.renews_at!.localeCompare(b.term!.renews_at!)) : list
})
const page = ref(1)
const pages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const shown = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch([show, search], () => { page.value = 1 })
watch(pages, (n) => { if (page.value > n) page.value = n })
const open = ref<string | null>(null)

// What renews in the next 30 days, and whether a prepaid wallet covers it.
const soon = computed(() => (rows.value ?? []).filter(renewingSoon))
const soonTotal = computed(() => addAmounts(soon.value.map((s) => s.term!.next_amount.amount)))
const currency = computed(() => soon.value[0]?.term?.next_amount.currency ?? balance.value?.currency ?? 'INR')
const short = computed(() => balance.value?.wallet && Number(balance.value.wallet.available.amount) < Number(soonTotal.value))

const link = (s: Subscription) => s.id === null || s.ended_at ? null
  : s.kind === 'machine' ? { name: 'virtual-machines.show', params: { virtualMachine: s.id, tab: 'billing' } }
    : s.kind === 'kubernetes' ? { name: 'kubernetes.show', params: { cluster: s.id, tab: 'billing' } }
    : s.kind === 'autoscale' ? { name: 'autoscale.show', params: { group: s.id, tab: 'billing' } }
    : s.kind === 'network' ? { name: 'networks.show', params: { network: s.id } }
      : s.kind === 'volume' ? { name: 'volumes.index' }
        : s.kind === 'service' ? { name: 'marketplace', query: { tab: 'services' } }
          : s.kind === 'addon' && s.machine_id ? { name: 'virtual-machines.show', params: { virtualMachine: s.machine_id, tab: 'addons' } } : null
const badge = (s: Subscription) => s.ended_at ? 'bg-muted text-muted-foreground' : s.term?.switch ? 'bg-warning text-warning-foreground'
  : s.billing === 'hourly' ? 'bg-muted text-muted-foreground' : 'bg-secondary text-secondary-foreground'
const canRenewal = (s: Subscription) => !!s.term && !s.ended_at && !!s.id && s.kind !== 'other' && s.kind !== 'service' && s.kind !== 'addon' && s.kind !== 'kubernetes' && s.kind !== 'autoscale' && !boot(s) && auth.can('resources.manage')

const busy = ref('')
/** Renews automatically (on), or is used until its term ends and then billed hourly — the next term never charged (off). */
async function setRenews(s: Subscription, renews: boolean): Promise<void> {
  busy.value = s.key
  try {
    const api = s.kind === 'machine' ? computeApi : s.kind === 'volume' ? storageApi : networkApi
    if (renews) await api.cancelBillingSwitch(org.value, s.id!)
    else await api.changeBilling(org.value, s.id!, 'hourly', 'term_end')
    await queries.invalidateQueries({ queryKey: ['subscriptions', org.value] })
    toast.success(renews ? `${s.name} renews automatically` : `${s.name} is billed hourly when its term ends`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = ''
  }
}
</script>

<template>
  <div class="flex min-w-0 flex-col gap-5">
    <PageHeader title="Subscriptions" :description="`Everything ${auth.organization?.name} has bought and is billed for now: how each is billed, when terms renew and what it has cost since the last invoice, before tax.`" />
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!rows" class="h-64 rounded-[22px]" />
    <section v-else-if="!rows.length" class="rounded-[22px] border bg-card p-10 text-center text-sm text-muted-foreground">Nothing is billed yet. Machines, volumes and networks appear here once they run.</section>
    <template v-else>
      <section class="flex flex-wrap items-center gap-x-8 gap-y-3 rounded-[22px] border bg-card p-6">
        <div><p class="text-[13px] text-muted-foreground">Subscriptions</p><p class="font-mono text-2xl font-bold">{{ live.length }}</p></div>
        <div><p class="text-[13px] text-muted-foreground">Renewing in the next 30 days</p><p class="font-mono text-2xl font-bold">{{ formatMoney(soonTotal, currency) }}<span class="ml-2 text-sm font-medium text-muted-foreground">{{ soon.length }} {{ soon.length === 1 ? 'term' : 'terms' }}</span></p></div>
        <p v-if="short" class="max-w-sm text-sm text-destructive sm:ml-auto">Your wallet has {{ formatMoney(balance!.wallet!.available.amount, currency) }}: <RouterLink :to="{ name: 'add-funds' }" class="font-semibold underline">add funds</RouterLink> so they renew.</p>
        <p v-else class="max-w-sm text-[13px] text-muted-foreground sm:ml-auto">Billing members get a reminder a week before each renewal.</p>
      </section>

      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="show" :options="tabs" label="Filter subscriptions" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search subscriptions" />
      </div>

      <p v-if="!filtered.length" class="text-muted-foreground">{{ search ? 'Nothing matches your search.' : show === 'ended' ? 'Nothing has ended yet.' : 'Nothing here.' }}</p>
      <section v-else class="max-w-full min-w-0 overflow-hidden rounded-[22px] border bg-card">
        <div class="overflow-x-auto">
          <table class="list-table min-w-[900px]">
            <thead>
              <tr>
                <th>Service</th>
                <th>Billing</th>
                <th>Created</th>
                <th>{{ show === 'ended' ? 'Ended' : 'Next charge' }}</th>
                <th class="text-right">Since last invoice</th>
                <th class="relative w-12"><span class="sr-only">Details</span></th>
              </tr>
            </thead>
            <tbody>
              <template v-for="s in shown" :key="s.key">
                <tr class="border-t" :class="s.ended_at ? 'opacity-70' : ''">
                  <td>
                    <div class="flex min-w-0 items-center gap-3">
                      <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><component :is="icon[s.kind]" class="size-4" aria-hidden="true" /></span>
                      <div class="min-w-0">
                        <RouterLink v-if="link(s)" :to="link(s)!" class="block truncate font-mono font-semibold hover:underline">{{ s.name }}</RouterLink>
                        <span v-else class="block truncate font-mono font-semibold">{{ s.name ?? 'A subscription' }}</span>
                        <span class="block truncate text-[12.5px] text-muted-foreground">{{ boot(s) ? 'Boot disk' : s.kind === 'service' ? (s.details[0] ?? kindText.service) : s.kind === 'addon' ? `Add-on · ${(s.details[0] ?? '').replace(/^On /, 'on ')}` : kindText[s.kind] }}<template v-if="s.project"> · {{ s.project.name }}</template></span>
                      </div>
                    </div>
                  </td>
                  <td><span class="rounded-full px-2.5 py-1 text-[12px] font-semibold whitespace-nowrap" :class="badge(s)">{{ s.paid_monthly ? 'Yearly · paid monthly' : billingText[s.billing ?? ''] ?? s.billing }}</span></td>
                  <td class="whitespace-nowrap"><template v-if="s.created_at ?? s.since">{{ dateTimeText(s.created_at ?? s.since) }}<span class="sub">{{ sinceText(s.created_at ?? s.since) }}</span></template><span v-else class="text-muted-foreground">—</span></td>
                  <td>
                    <template v-if="s.ended_at"><p class="font-medium">{{ dateTimeText(s.ended_at) }}</p></template>
                    <template v-else-if="s.term?.switch"><p class="font-medium text-warning-foreground">Hourly from {{ dateText(s.term.commitment?.term?.end ?? s.term.period?.end ?? s.term.switch.at) }}</p><p class="text-[12.5px] text-muted-foreground">won't renew</p></template>
                    <template v-else-if="s.term?.commitment?.installments.next?.amount">
                      <p class="font-mono font-medium">{{ formatMoney(s.term.commitment.installments.next.amount.amount, s.term.commitment.installments.next.amount.currency) }}</p>
                      <p class="text-[12.5px] text-muted-foreground"><template v-if="s.term.commitment.installments.next.due_at">{{ dateText(s.term.commitment.installments.next.due_at) }} · </template>instalment {{ Math.min(s.term.commitment.installments.count, s.term.commitment.installments.invoiced + 1) }} of {{ s.term.commitment.installments.count }}</p>
                    </template>
                    <template v-else-if="s.term?.renews_at"><p class="font-mono font-medium">{{ formatMoney(s.term.next_amount.amount, s.term.next_amount.currency) }}</p><p class="text-[12.5px] text-muted-foreground">Renews {{ dateTimeText(s.term.renews_at) }} · in {{ days(s.term.renews_at) }} {{ days(s.term.renews_at) === 1 ? 'day' : 'days' }}</p></template>
                    <template v-else><p class="text-muted-foreground">—</p><p class="text-[12.5px] text-muted-foreground">charged as it runs</p></template>
                  </td>
                  <td class="text-right font-mono">{{ s.so_far ? formatMoney(s.so_far.amount, s.so_far.currency) : '—' }}</td>
                  <td class="text-right">
                    <Button variant="ghost" size="icon" class="size-8" :aria-expanded="open === s.key" :aria-label="`Details of ${s.name}`" @click="open = open === s.key ? null : s.key">
                      <ChevronDown class="size-4 transition-transform" :class="open === s.key ? 'rotate-180' : ''" aria-hidden="true" />
                    </Button>
                  </td>
                </tr>
                <tr v-if="open === s.key" class="bg-muted/30">
                  <td colspan="6" class="sm:pl-[4.25rem]">
                    <div class="grid gap-4 text-[13px] sm:grid-cols-2 lg:grid-cols-4">
                      <div><p class="text-muted-foreground">What it is</p><p>{{ [boot(s) ? 'Boot disk' : kindText[s.kind], ...s.details.filter((d) => d !== 'Boot disk')].join(' · ') }}</p>
</div>
                      <div v-if="s.term?.commitment"><p class="text-muted-foreground">This year</p><p>Month {{ Math.max(1, s.term.commitment.installments.invoiced) }} of {{ s.term.commitment.installments.count }}</p>
                        <p v-if="s.term.commitment.term" class="text-muted-foreground">until {{ dateText(s.term.commitment.term.end) }}</p></div>
                      <div v-else-if="s.term?.period"><p class="text-muted-foreground">This term</p><p>{{ periodText(s.term.period) }}</p>
                        <p class="font-mono text-muted-foreground">{{ formatMoney(s.term.charged.amount, s.term.charged.currency) }}</p></div>
                      <div v-if="s.term?.commitment?.early_termination_fee_now"><p class="text-muted-foreground">Leaving now would cost</p><p class="font-mono">{{ formatMoney(s.term.commitment.early_termination_fee_now.amount, s.term.commitment.early_termination_fee_now.currency) }}</p><p class="text-muted-foreground">plus tax</p></div>
                      <div class="flex flex-col gap-2 lg:items-end">
                        <div v-if="canRenewal(s)" class="flex items-center gap-2">
                          <Switch :id="`renews-${s.key}`" :model-value="!s.term!.switch" :disabled="busy === s.key || (!s.term!.switch && !s.term!.renews_at && !s.term!.commitment)" @update:model-value="(v: boolean) => setRenews(s, v)" />
                          <label :for="`renews-${s.key}`" class="font-medium">Renews automatically</label>
                          <Tooltip>
                            <TooltipTrigger as-child><button type="button" class="text-muted-foreground hover:text-foreground" aria-label="What renewing means"><Info class="size-4" aria-hidden="true" /></button></TooltipTrigger>
                            <TooltipContent class="max-w-64">On: a new {{ s.term?.commitment ? 'year' : 'term' }} starts when this one ends. Off: it keeps running until this {{ s.term?.commitment ? 'year' : 'term' }} ends, then it's billed by the hour, so the next one is never charged.</TooltipContent>
                          </Tooltip>
                        </div>
                        <p v-else-if="boot(s) && s.term && !s.ended_at" class="text-muted-foreground">Billed like its machine</p>
                      </div>
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
        <div v-if="filtered.length > PER_PAGE" class="flex flex-wrap items-center justify-between gap-3 border-t px-5 py-3 text-[13px] text-muted-foreground">
          <span>{{ (page - 1) * PER_PAGE + 1 }}–{{ Math.min(page * PER_PAGE, filtered.length) }} of {{ filtered.length }}</span>
          <div class="flex gap-2">
            <Button variant="outline" size="sm" class="bg-card shadow-none" :disabled="page === 1" @click="page--">Previous</Button>
            <Button variant="outline" size="sm" class="bg-card shadow-none" :disabled="page === pages" @click="page++">Next</Button>
          </div>
        </div>
      </section>
    </template>
  </div>
</template>
