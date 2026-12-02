<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import { useProjects } from '@/lib/projects'
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { Network as NetworkIcon, Plus } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import NetworkActions from '@/components/compute/NetworkActions.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import ViewToggle from '@/components/compute/ViewToggle.vue'
import ListPager from '@/components/layout/ListPager.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { matches } from '@/lib/search'
import { cycleLabel, networkApi, type Network } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useViewMode } from '@/lib/viewMode'
import { useAuth } from '@/stores/auth'

/** The organization's networks, as cards or a list (same style as machines and volumes). */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const view = useViewMode('networks')
// The filter and page live on the server: 10 a page, counts for every tab.
const filter = ref<'all' | 'active' | 'unused' | 'gone'>('all')
const page = ref(1)
watch(filter, () => { page.value = 1 })
// The current project's (all of them when none is chosen).
const { currentId: projectId } = useProjects(org)
watch(projectId, () => { page.value = 1 })
const { data, error } = useQuery({
  queryKey: computed(() => ['networks', org.value, projectId.value, filter.value, page.value]),
  queryFn: () => networkApi.networks(org.value, { status: filter.value, page: page.value, project_id: projectId.value ?? undefined }),
  placeholderData: keepPreviousData,
  refetchInterval: (q) => (q.state.data?.data.some((n) => n.busy) ? 3000 : false),
})
const gone = (n: Network) => n.status === 'deleted'
// This page's rows; the server already applied the filter.
const search = ref('')
const shown = computed(() => (data.value?.data ?? []).filter((n) => matches(search.value, n.name, n.region.name, n.project.name, n.cidr, n.offering.name, n.source_nat_ip)))
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: data.value?.meta.counts.all },
  { value: 'active' as const, label: 'Active', count: data.value?.meta.counts.active },
  { value: 'unused' as const, label: 'Not in use', count: data.value?.meta.counts.unused },
  { value: 'gone' as const, label: 'Deleted', count: data.value?.meta.counts.gone },
])
const priceText = (n: Network) => (n.price ? `${formatMoney(n.price.amount.amount, n.price.amount.currency)}/${n.price.unit}` : null)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Networks">
      <template #description><span>Private networks for your machines. Each has a router for outbound internet{{ data ? ` · ${data.limits.networks} of ${data.limits.max_networks} networks` : '' }}.</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child class="h-10 px-3 sm:h-11 sm:px-5"><RouterLink :to="{ name: 'networks.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New network</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!data" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-52 rounded-[22px]" /></div>

    <section v-else-if="!data.meta.counts.all" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><NetworkIcon class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No networks yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Your first machine in a region gets a default network automatically. Create one yourself to choose its type and private range.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1 h-11"><RouterLink :to="{ name: 'networks.create' }">Create a network</RouterLink></Button>
    </section>

    <template v-else>
      <!-- Phones: the chips on one row, then the search (full width) beside the view switch. -->
      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="filter" :options="tabs" label="Filter networks" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search networks" class="min-w-0 flex-1 md:flex-none" />
        <ViewToggle v-model="view" class="shrink-0" />
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">{{ search ? 'Nothing matches your search.' : 'No networks with this status.' }}</p>

      <div v-else-if="view === 'cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="n in shown" :key="n.id" class="relative flex min-w-0 flex-col gap-4 rounded-[22px] border bg-card p-5 transition-colors hover:border-primary/40" :class="gone(n) ? 'opacity-70' : ''">
          <div class="flex items-start gap-3">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><NetworkIcon class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0 flex-1">
              <RouterLink :to="{ name: 'networks.show', params: { network: n.id } }" class="block truncate font-mono text-[15px] font-semibold after:absolute after:inset-0 after:rounded-[22px]">{{ n.name }}</RouterLink>
              <p class="truncate text-[13px] text-muted-foreground">{{ n.offering.name }} · <CountryFlag :code="n.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ n.region.name }}<template v-if="!projectId"> · {{ n.project.name }}</template></p>
            </div>
            <StatusBadge :status="n.status" :busy="n.busy" />
            <NetworkActions v-if="auth.can('resources.manage')" :org="org" :network="n" />
          </div>
          <p class="text-sm"><template v-if="n.source_nat_ip"><span class="text-muted-foreground">Outbound</span> <span class="font-mono font-semibold">{{ n.source_nat_ip }}</span></template>
            <span v-else class="text-muted-foreground">{{ gone(n) ? 'Deleted' : 'No machines yet: its router starts with the first one.' }}</span></p>
          <div class="grid grid-cols-3 gap-2 rounded-2xl bg-muted p-3 text-center">
            <div><p class="text-[11px] text-muted-foreground uppercase">Range</p><p class="truncate font-mono text-sm font-semibold">{{ n.cidr }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Machines</p><p class="font-mono font-semibold">{{ n.machine_count ?? 0 }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Region</p><p class="truncate font-mono font-semibold">{{ n.region.code }}</p></div>
          </div>
          <p class="text-sm text-muted-foreground">
            <template v-if="n.status === 'allocated'">Not billed until a machine joins · {{ priceText(n) ?? '' }}</template>
            <template v-else-if="priceText(n)"><span class="font-mono font-semibold text-foreground">{{ priceText(n) }}</span> · {{ cycleLabel[n.billing_cycle] }}</template>
          </p>
        </article>
      </div>

      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="w-full min-w-[760px] text-sm">
          <thead class="border-b bg-muted/50 text-left text-[13px] text-muted-foreground">
            <tr><th class="px-5 py-3 font-medium">Network</th><th class="px-3 py-3 font-medium">Status</th><th class="px-3 py-3 font-medium">Range</th><th class="px-3 py-3 font-medium">Outbound</th><th class="px-3 py-3 font-medium">Machines</th><th class="px-3 py-3 font-medium">Billing</th><th class="px-5 py-3" /></tr>
          </thead>
          <tbody class="divide-y">
            <tr v-for="n in shown" :key="n.id" :class="gone(n) ? 'opacity-60' : ''">
              <td class="px-5 py-3"><RouterLink :to="{ name: 'networks.show', params: { network: n.id } }" class="font-mono font-semibold hover:underline">{{ n.name }}</RouterLink><p class="text-[13px] text-muted-foreground">{{ n.offering.name }} · <CountryFlag :code="n.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ n.region.name }}<template v-if="!projectId"> · {{ n.project.name }}</template></p></td>
              <td class="px-3 py-3"><StatusBadge :status="n.status" :busy="n.busy" /></td>
              <td class="px-3 py-3 font-mono">{{ n.cidr }}</td>
              <td class="px-3 py-3 font-mono">{{ n.source_nat_ip ?? '—' }}</td>
              <td class="px-3 py-3 font-mono">{{ n.machine_count ?? 0 }}</td>
              <td class="px-3 py-3"><template v-if="priceText(n)"><span class="font-mono">{{ priceText(n) }}</span> <span class="text-[12px] text-muted-foreground">{{ cycleLabel[n.billing_cycle] }}</span></template></td>
              <td class="px-5 py-3 text-right"><NetworkActions v-if="auth.can('resources.manage')" :org="org" :network="n" /></td>
            </tr>
          </tbody>
        </table>
      </section>
      <ListPager v-if="data" v-model="page" :meta="data.meta" label="Networks" />
    </template>
  </div>
</template>
