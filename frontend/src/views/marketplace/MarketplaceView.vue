<script setup lang="ts">
import { Puzzle as PuzzleIcon, Store as StoreIcon } from 'lucide-vue-next'
import NotOffered from '@/components/layout/NotOffered.vue'
import { useQuery } from '@tanstack/vue-query'
import { computed, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import SearchBox from '@/components/compute/SearchBox.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import AppTile from '@/components/marketplace/AppTile.vue'
import OneTimeServices from '@/components/marketplace/OneTimeServices.vue'
import PriceBlock from '@/components/marketplace/PriceBlock.vue'
import ServicesTab from '@/components/marketplace/ServicesTab.vue'
import { Skeleton } from '@/components/ui/skeleton'
import { computeApi, type CatalogAddon } from '@/lib/compute'
import { appTags, useMarketplace } from '@/lib/marketplace'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** The marketplace (design A): search, category chips, a card per app. Each card opens the app; "Create machine" starts with it. */
const auth = useAuth()
const { data: apps, isLoading } = useMarketplace(computed(() => auth.organization?.id))
const search = ref('')
const category = ref('')
const categories = computed(() => {
  const counts = new Map<string, { name: string; count: number }>()
  for (const a of apps.value ?? []) counts.set(a.category, { name: a.category_name, count: (counts.get(a.category)?.count ?? 0) + 1 })
  return [...counts.entries()].map(([key, v]) => ({ key, ...v }))
})
const shown = computed(() => {
  const q = search.value.trim().toLowerCase()
  return (apps.value ?? []).filter((a) => (!category.value || a.category === category.value) && (!q || `${a.name} ${a.summary} ${a.category_name}`.toLowerCase().includes(q)))
})
// Tabs: apps (free, installed on first boot) and add-ons (paid services for a machine, docs/ADDONS.md).
const sections = [{ value: 'apps' as const, label: 'Apps' }, { value: 'addons' as const, label: 'Add-ons' }, { value: 'services' as const, label: 'Services' }]
const route = useRoute()
const router = useRouter()
const tab = computed<'apps' | 'addons' | 'services'>({ get: () => (route.query.tab === 'addons' || route.query.tab === 'services' ? route.query.tab : 'apps'), set: (t) => router.replace({ query: t === 'apps' ? {} : { tab: t } }) })
const { data: catalog, isLoading: catalogLoading } = useQuery({ queryKey: computed(() => ['catalog', auth.organization?.id]), queryFn: () => computeApi.catalog(auth.organization!.id), staleTime: 5 * 60 * 1000,
  enabled: computed(() => !!auth.organization) })
const addons = computed(() => {
  const q = search.value.trim().toLowerCase()
  return (catalog.value?.addons ?? []).filter((a) => !q || `${a.name} ${a.description ?? ''}`.toLowerCase().includes(q))
})
const per = { machine: 'Per machine', vcpu: 'Per vCPU', gb: 'Per GB of boot disk' }
const unitWord: Record<string, string> = { hour: 'hour', month: 'month', year: 'year' }
/** An add-on's main price (monthly, else hourly, else yearly) and its other prices, for the card's price block. */
function addonPrice(a: CatalogAddon): { amount: string; unit: string; lines: string[] } | null {
  const order = (['monthly', 'hourly', 'annual'] as const).filter((c) => a.prices[c])
  const main = order[0] ? a.prices[order[0]]! : null
  if (!main) return null
  const others = [...new Set(order.slice(1).map((c) => a.prices[c]!).filter((p) => p.unit !== main.unit)
    .map((p) => `or ${formatMoney(p.amount.amount, p.amount.currency)} a ${unitWord[p.unit] ?? p.unit}`))]
  // Always three lines (unit, other price, delivery) so every card's price box and button line up.
  return { amount: formatMoney(main.amount.amount, main.amount.currency), unit: `/ ${unitWord[main.unit] ?? main.unit}`,
    lines: [`${per[a.per]} · plus tax`, others[0] ?? 'Billed with the machine', a.delivery === 'staff' ? 'Set up by our team first' : 'Ready as soon as it\'s added'] }
}
const chip = (on: boolean) => (on ? 'border-primary bg-secondary text-primary' : 'border-border bg-card text-foreground/80 hover:bg-muted')
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Marketplace" description="Ready-made machines and extra services for them.">
      <template #actions><SearchBox v-model="search" label="Search the marketplace" placeholder="Search" class="w-40 sm:w-64" /></template>
    </PageHeader>

    <SectionTabs v-model="tab" :options="sections" label="Marketplace sections" />

    <template v-if="tab === 'services'">
      <ServicesTab :services="catalog?.services ?? []" :search="search" :loading="catalogLoading" />
      <OneTimeServices :services="catalog?.one_time ?? []" :search="search" />
    </template>

    <template v-else-if="tab === 'addons'">
      <p class="text-sm text-muted-foreground">Paid services for a machine, billed with it. Choose them when you create a machine, or add them from a machine's page.</p>
      <div v-if="catalogLoading" class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(260px,1fr))]"><Skeleton v-for="n in 4" :key="n" class="h-72 rounded-[20px]" /></div>
      <section v-else-if="!addons.length && search" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">No add-on matches your search.</section>
      <NotOffered v-else-if="!addons.length" :icon="PuzzleIcon" title="No add-ons yet" description="Extras for your machines (monitoring, backups, licences) will appear here once our team offers them."
        :ask="{ category: 'other', subject: 'Which machine add-ons can you offer?' }" />
      <div v-else class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(260px,1fr))]">
        <article v-for="a in addons" :key="a.code" class="flex flex-col gap-3 rounded-[20px] border bg-card p-5">
          <div class="flex items-center gap-3">
            <AppTile :name="a.name" :logo="null" />
            <span class="min-w-0"><span class="block text-base font-semibold">{{ a.name }}</span>
              <span class="block text-[12.5px] text-muted-foreground">{{ a.os_family === 'windows' ? 'Windows machines' : a.os_family === 'linux' ? 'Linux machines' : 'Any machine' }}</span></span>
          </div>
          <p class="text-sm leading-relaxed text-foreground/80">{{ a.description }}</p>
          <p v-if="a.details" class="flex-1 text-[13px] leading-relaxed whitespace-pre-line text-muted-foreground">{{ a.details }}</p>
          <div v-else class="flex-1" />
          <PriceBlock v-if="addonPrice(a)" v-bind="addonPrice(a)!" />
          <RouterLink :to="{ name: 'virtual-machines.create', query: { addon: a.code } }" class="rounded-[10px] border border-primary py-2.5 text-center text-sm font-semibold text-primary hover:bg-secondary">Create a machine with it</RouterLink>
        </article>
      </div>
    </template>

    <template v-else>
    <div v-if="categories.length > 1" class="flex flex-wrap gap-2" role="group" aria-label="Category">
      <button type="button" class="rounded-full border px-3.5 py-2 text-[13.5px] font-semibold" :class="chip(category === '')" :aria-pressed="category === ''" @click="category = ''">
        All <span class="opacity-70">{{ apps?.length ?? 0 }}</span></button>
      <button v-for="c in categories" :key="c.key" type="button" class="rounded-full border px-3.5 py-2 text-[13.5px] font-semibold" :class="chip(category === c.key)"
        :aria-pressed="category === c.key" @click="category = c.key">{{ c.name }} <span class="opacity-70">{{ c.count }}</span></button>
    </div>

    <div v-if="isLoading" class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(260px,1fr))]"><Skeleton v-for="n in 4" :key="n" class="h-56 rounded-[20px]" /></div>
    <section v-else-if="!shown.length && (apps ?? []).length" class="rounded-[22px] border bg-card p-10 text-center text-muted-foreground">No app matches your search.</section>
    <NotOffered v-else-if="!shown.length" :icon="StoreIcon" title="No apps yet" description="Ready-made apps that install on a new machine will appear here once our team offers them."
      :alternative="{ label: 'Create a machine', to: { name: 'virtual-machines.create' } }" :ask="{ category: 'other', subject: 'Which marketplace apps can you offer?' }" />
    <div v-else class="grid gap-4 [grid-template-columns:repeat(auto-fill,minmax(260px,1fr))]">
      <article v-for="a in shown" :key="a.id" class="flex flex-col gap-3 rounded-[20px] border bg-card p-5">
        <RouterLink :to="{ name: 'marketplace.app', params: { app: a.slug } }" class="flex items-center gap-3 hover:underline">
          <AppTile :name="a.name" :logo="a.logo_url" />
          <span class="min-w-0"><span class="block text-base font-semibold">{{ a.name }}</span><span class="block text-[12.5px] text-muted-foreground">{{ a.category_name }}</span></span>
        </RouterLink>
        <p class="flex-1 text-sm leading-relaxed text-foreground/80">{{ a.summary }}</p>
        <div class="flex flex-wrap gap-1.5"><span v-for="t in appTags(a)" :key="t" class="rounded-full bg-muted px-2.5 py-0.5 text-[12px]">{{ t }}</span></div>
        <RouterLink :to="{ name: 'virtual-machines.create', query: { app: a.slug } }" class="rounded-[10px] border border-primary py-2.5 text-center text-sm font-semibold text-primary hover:bg-secondary">Create machine</RouterLink>
      </article>
    </div>
    </template>
  </div>
</template>
