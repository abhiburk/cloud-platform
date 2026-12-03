<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import AppTile from '@/components/marketplace/AppTile.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { errorMessage, fieldErrors } from '@/lib/api'
import type { CatalogService, Price } from '@/lib/compute'
import { marketplaceApi, type ServiceSubscription } from '@/lib/marketplace'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** Account services (docs/ADDONS.md §2): what the organization has, and what it can subscribe to, monthly or yearly. */
const props = defineProps<{ services: CatalogService[]; search: string }>()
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

// Subscribing asks first: what is charged now, and which plan it replaces.
const asking = ref<{ service: CatalogService; cycle: 'monthly' | 'annual' } | null>(null)
const askOpen = computed({ get: () => asking.value !== null, set: (v) => { if (!v) asking.value = null } })
const askText = computed(() => {
  const a = asking.value
  if (!a) return ''
  const p = a.service.prices[a.cycle]!
  const replaces = sameGroup(a.service)
  return `${money(p)} plus tax is charged now for the first ${a.cycle === 'annual' ? 'year' : 'month'}${a.service.delivery === 'staff' ? ' once our team has set it up' : ''}, then each ${a.cycle === 'annual' ? 'year' : 'month'} until you cancel.`
    + (replaces ? ` It replaces ${replaces.name}, which ends now; its unused time is credited.` : '')
})
const ending = ref<ServiceSubscription | null>(null)
const endOpen = computed({ get: () => ending.value !== null, set: (v) => { if (!v) ending.value = null } })

async function subscribe(): Promise<void> {
  const a = asking.value
  if (!a) return
  try {
    const s = await marketplaceApi.subscribe(org.value, a.service.code, a.cycle)
    toast.success(s.status === 'pending' ? `${s.name} ordered` : `${s.name} is active`, { description: s.status === 'pending' ? 'Our team sets it up; billing starts once it is ready.' : undefined })
    await queries.invalidateQueries({ queryKey: ['services', org.value] })
    queries.invalidateQueries({ queryKey: ['billing-balance', org.value] })
  } catch (e) {
    const f = fieldErrors(e)
    toast.error(f?.billing_cycle ?? f?.code ?? errorMessage(e))
  }
}

async function cancel(): Promise<void> {
  const s = ending.value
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
            {{ s.status === 'pending' ? 'Being set up by our team · not billed yet' : `Active · billed ${s.billing_cycle === 'annual' ? 'yearly' : 'monthly'}` }}</p>
          <p v-if="s.note" class="mt-1 text-[13px] whitespace-pre-line text-foreground/80">{{ s.note }}</p>
        </div>
        <Button v-if="canManage" variant="outline" size="sm" @click="ending = s">Cancel</Button>
      </div>
    </section>

    <section v-if="!shown.length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">{{ search ? 'No service matches your search.' : 'No services are offered yet.' }}</section>
    <div v-else class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(260px,1fr))]">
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
        <div v-else class="grid gap-2" :class="s.prices.monthly && s.prices.annual ? 'grid-cols-2' : 'grid-cols-1'">
          <Button v-for="c in (['monthly', 'annual'] as const).filter((c) => s.prices[c])" :key="c" :variant="c === 'monthly' ? 'outline' : 'default'" class="h-auto flex-col gap-0 py-2"
            :disabled="!canManage" :title="canManage ? undefined : 'Only those who manage billing can subscribe.'" @click="asking = { service: s, cycle: c }">
            <span class="font-mono">{{ money(s.prices[c]!) }}</span><span class="text-[12px] font-normal opacity-80">{{ c === 'annual' ? 'a year' : 'a month' }}</span>
          </Button>
        </div>
      </article>
    </div>

    <ConfirmDialog v-model:open="askOpen" :title="`Subscribe to ${asking?.service.name ?? ''}?`" :description="askText" confirm="Subscribe" @confirmed="subscribe" />
    <ConfirmDialog v-model:open="endOpen" :title="`Cancel ${ending?.name ?? ''}?`"
      :description="ending?.status === 'pending' ? 'It hasn\'t been set up yet, so nothing is charged.' : 'It ends now; the unused part of what you paid is credited to your account.'" confirm="Cancel it" destructive @confirmed="cancel" />
  </div>
</template>
