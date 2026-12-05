<script setup lang="ts">
import { addAmounts, multiplyAmount } from '@/lib/money'
import { Briefcase as BriefcaseIcon } from 'lucide-vue-next'
import NotOffered from '@/components/layout/NotOffered.vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import AppTile from '@/components/marketplace/AppTile.vue'
import PurchaseDialog from '@/components/marketplace/PurchaseDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import { cycleLabel, cycleMonths, cycleUnit, type BillingCycle, type CatalogService, type Price } from '@/lib/compute'
import { marketplaceApi, type ServiceSubscription } from '@/lib/marketplace'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** Account services (docs/ADDONS.md §2): what the organization has, and what it can subscribe to, monthly or yearly. */
const props = defineProps<{ services: CatalogService[]; search: string; loading?: boolean }>()
const auth = useAuth()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const canView = computed(() => auth.can('billing.view'))
const canManage = computed(() => auth.can('billing.manage'))
const { data: mine } = useQuery({ queryKey: computed(() => ['services', org.value]), queryFn: () => marketplaceApi.services(org.value), enabled: canView })
const live = computed(() => (mine.value ?? []).filter((s) => s.status === 'pending' || s.status === 'active'))
const shown = computed(() => {
  const q = props.search.trim().toLowerCase()
  return props.services.filter((s) => !q || `${s.name} ${s.description ?? ''}`.toLowerCase().includes(q))
})
const money = (p: Price) => formatMoney(p.amount.amount, p.amount.currency)
const has = (code: string) => live.value.find((s) => s.code === code)
const sameGroup = (s: CatalogService) => (s.group ? live.value.find((m) => m.group === s.group && m.code !== s.code) : undefined)

// Subscribing opens the purchase dialog: what is charged now, what it renews at, what it replaces.
const asking = ref<{ service: CatalogService; cycle: BillingCycle } | null>(null)
const askOpen = computed({ get: () => asking.value !== null, set: (v) => { if (!v) asking.value = null } })
const busy = ref(false)
const error = ref('')
const period = (c: BillingCycle) => cycleUnit(c)
/** What a long term costs less than paying monthly for as long, when both are offered (a display hint, not billing). */
function saving(s: CatalogService, c: BillingCycle): string | null {
  const m = s.prices.monthly
  const t = s.prices[c]
  const months = cycleMonths(c)
  if (!m || !t || !months || months < 2) return null
  const saved = addAmounts([multiplyAmount(m.amount.amount, months), `-${t.amount.amount}`])   // exact, never floats
  return !saved.startsWith('-') && /[1-9]/.test(saved) ? formatMoney(saved, t.amount.currency) : null
}
/** The cycles a service is priced for, shortest first (the catalogue's order). */
const cyclesOf = (s: CatalogService) => Object.keys(s.prices).filter((c) => s.prices[c])
const rows = computed(() => {
  const a = asking.value
  if (!a) return []
  const p = a.service.prices[a.cycle]!
  const replaces = sameGroup(a.service)
  return [
    { label: 'Service', value: a.service.name },
    { label: 'Billed', value: cycleLabel(a.cycle) },
    { label: 'Price', value: `${money(p)} / ${period(a.cycle)}`, strong: true },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'First charge', value: money(p), strong: true },
    { label: 'Charged', value: a.service.delivery === 'staff' ? 'Once our team has set it up' : 'Now' },
    ...(replaces ? [{ label: 'Replaces', value: `${replaces.name} (ends now)` }] : []),
  ]
})
const notes = computed(() => {
  const a = asking.value
  if (!a) return []
  const save = saving(a.service, a.cycle)
  return [
    `Renews every ${period(a.cycle)} until you cancel. Cancel anytime; the unused part is credited to your account.`,
    ...(save ? [`${cycleLabel(a.cycle)} saves ${save} compared with paying monthly.`] : []),
    ...(sameGroup(a.service) ? [`${sameGroup(a.service)!.name} ends now and its unused time is credited.`] : []),
  ]
})
function choose(service: CatalogService, cycle: BillingCycle): void {
  error.value = ''
  asking.value = { service, cycle }
}

async function subscribe(): Promise<void> {
  const a = asking.value
  if (!a) return
  busy.value = true
  error.value = ''
  try {
    const s = await marketplaceApi.subscribe(org.value, a.service.code, a.cycle)
    asking.value = null
    toast.success(s.status === 'pending' ? `${s.name} ordered` : `${s.name} is active`, { description: s.status === 'pending' ? 'Our team sets it up; billing starts once it is ready.' : undefined })
    await queries.invalidateQueries({ queryKey: ['services', org.value] })
    queries.invalidateQueries({ queryKey: ['billing-balance', org.value] })
  } catch (e) {
    const f = fieldErrors(e)
    error.value = f?.billing_cycle ?? f?.code ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}

// Kept after the dialog closes: its action runs after it has closed.
const ending = ref<ServiceSubscription | null>(null)
const endOpen = ref(false)

async function cancel(s: ServiceSubscription | null): Promise<void> {
  if (!s) return
  try {
    await marketplaceApi.cancel(org.value, s.id)
    toast.success(`${s.name} cancelled`)
    await queries.invalidateQueries({ queryKey: ['services', org.value] })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <p class="text-sm text-muted-foreground">Services for your whole organization, billed monthly or yearly until you cancel.</p>
    <section v-if="live.length" aria-labelledby="your-services" class="flex flex-col gap-3 rounded-[22px] border bg-card p-5">
      <h2 id="your-services" class="text-[15px] font-bold">Your services</h2>
      <div v-for="s in live" :key="s.id" class="flex flex-wrap items-center gap-3 border-t pt-3 first-of-type:border-0 first-of-type:pt-0">
        <div class="min-w-0 flex-1">
          <p class="font-semibold">{{ s.name }}</p>
          <p class="text-[13px]" :class="s.status === 'pending' ? 'text-warning-foreground' : 'text-muted-foreground'">
            {{ s.status === 'pending' ? 'Being set up by our team · not billed yet' : `Active · billed ${cycleLabel(s.billing_cycle).toLowerCase()}` }}</p>
          <p v-if="s.note" class="mt-1 text-[13px] whitespace-pre-line text-foreground/80">{{ s.note }}</p>
        </div>
        <Button v-if="canManage" variant="outline" size="sm" @click="ending = s; endOpen = true">Cancel</Button>
      </div>
    </section>

    <div v-if="loading" class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(min(100%,330px),1fr))]"><Skeleton v-for="n in 3" :key="n" class="h-72 rounded-[20px]" /></div>
    <section v-else-if="!shown.length && search" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">No service matches your search.</section>
    <NotOffered v-else-if="!shown.length" :icon="BriefcaseIcon" title="No services yet" description="Support plans and managed services for your organization will appear here once our team offers them."
      :ask="{ category: 'other', subject: 'Which services can you offer?' }" />
    <div v-else class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(min(100%,330px),1fr))]">
      <article v-for="s in shown" :key="s.code" class="flex flex-col gap-3 rounded-[20px] border bg-card p-5">
        <div class="flex items-center gap-3">
          <AppTile :name="s.name" :logo="null" />
          <span class="min-w-0"><span class="block text-base font-semibold">{{ s.name }}</span>
            <span class="block text-[12.5px] text-muted-foreground">{{ s.group === 'support' ? 'Support plan' : 'Service' }}</span></span>
        </div>
        <p class="text-sm leading-relaxed text-foreground/80">{{ s.description }}</p>
        <p v-if="s.details" class="flex-1 text-[13px] leading-relaxed whitespace-pre-line text-muted-foreground">{{ s.details }}</p>
        <div v-else class="flex-1" />
        <p v-if="s.delivery === 'staff'" class="text-[12.5px] text-muted-foreground">Our team sets it up; billed from when it's ready.</p>
        <p v-if="has(s.code)" class="rounded-[10px] bg-secondary py-2.5 text-center text-sm font-semibold text-primary">{{ has(s.code)!.status === 'pending' ? 'Being set up' : 'Active' }}</p>
        <div v-else class="flex flex-col divide-y rounded-2xl border">
          <div v-for="c in cyclesOf(s)" :key="c" class="flex items-center gap-3 px-4 py-3">
            <div class="min-w-0 flex-1">
              <p class="text-[12px] text-muted-foreground">{{ cycleLabel(c) }}</p>
              <p class="whitespace-nowrap"><span class="font-mono font-semibold">{{ money(s.prices[c]!) }}</span><span class="text-[13px] text-muted-foreground"> / {{ period(c) }}</span></p>
              <p v-if="saving(s, c)" class="text-[12px] font-medium text-primary">Save {{ saving(s, c) }} per {{ period(c) }}</p>
            </div>
            <Button variant="outline" size="sm" class="rounded-[10px] border-primary text-primary hover:bg-secondary" :disabled="!canManage" :title="canManage ? undefined : 'Only those who manage billing can subscribe.'" @click="choose(s, c)">Subscribe</Button>
          </div>
        </div>
      </article>
    </div>

    <PurchaseDialog v-model:open="askOpen" :title="`Subscribe to ${asking?.service.name ?? ''}`" :description="asking?.service.description ?? undefined" :rows="rows" :notes="notes"
      :due="asking ? asking.service.prices[asking.cycle]!.amount : null" confirm="Subscribe" :busy="busy" :error="error" @confirm="subscribe" />
    <ConfirmDialog v-model:open="endOpen" :title="`Cancel ${ending?.name ?? ''}?`"
      :description="ending?.status === 'pending' ? 'It hasn\'t been set up yet, so nothing is charged.' : 'It ends now; the unused part of what you paid is credited to your account.'" confirm="Cancel it" destructive @confirmed="cancel(ending)" />
  </div>
</template>
