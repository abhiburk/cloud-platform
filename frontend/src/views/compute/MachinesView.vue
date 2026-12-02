<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import ImageIcon from '@/components/catalog/ImageIcon.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import { useProjects } from '@/lib/projects'
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { Plus, Server } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import MachineActions from '@/components/compute/MachineActions.vue'
import SpendSoFar from '@/components/billing/SpendSoFar.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import ViewToggle from '@/components/compute/ViewToggle.vue'
import ListPager from '@/components/layout/ListPager.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { matches } from '@/lib/search'
import { computeApi, cycleLabel, memory, type Machine } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useViewMode } from '@/lib/viewMode'
import { useAuth } from '@/stores/auth'

/** The organization's machines as cards (the list style every resource uses); refreshes while one is changing. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const view = useViewMode('virtual-machines')
// The filter and page live on the server: 10 a page, counts for every tab.
const filter = ref<'all' | 'running' | 'stopped' | 'gone'>('all')
const page = ref(1)
watch(filter, () => { page.value = 1 })
// The current project's (all of them when none is chosen).
const { currentId: projectId } = useProjects(org)
watch(projectId, () => { page.value = 1 })
const { data, error } = useQuery({
  queryKey: computed(() => ['machines', org.value, projectId.value, filter.value, page.value]),
  queryFn: () => computeApi.machines(org.value, { status: filter.value, page: page.value, project_id: projectId.value ?? undefined }),
  placeholderData: keepPreviousData,
  refetchInterval: (q) => (q.state.data?.data.some((m) => m.busy) ? 3000 : false),
})
const gone = (m: Machine) => ['destroyed', 'failed'].includes(m.status)
// This page's rows; the server already applied the filter.
const search = ref('')
const shown = computed(() => (data.value?.data ?? []).filter((m) => matches(search.value, m.name, m.image.name, m.region.name, m.region.location, m.size.name, m.project.name, m.public_ip, m.private_ip, m.network?.name)))
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: data.value?.meta.counts.all },
  { value: 'running' as const, label: 'Running', count: data.value?.meta.counts.running },
  { value: 'stopped' as const, label: 'Stopped', count: data.value?.meta.counts.stopped },
  { value: 'gone' as const, label: 'Destroyed', count: data.value?.meta.counts.gone },
])
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Virtual machines">
      <template #description><span v-if="data">{{ data.limits.machines }} of {{ data.limits.max_machines }} machines · {{ data.limits.vcpus }} of {{ data.limits.max_vcpus }} vCPUs in use</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child class="h-10 px-3 sm:h-11 sm:px-5"><RouterLink :to="{ name: 'virtual-machines.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New virtual machine</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!data" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-52 rounded-[22px]" /></div>

    <section v-else-if="!data.meta.counts.all" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Server class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No virtual machines yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Pick a region, an operating system and a size. Your machine is ready in about a minute.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1 h-11"><RouterLink :to="{ name: 'virtual-machines.create' }">Create your first virtual machine</RouterLink></Button>
    </section>

    <template v-else>
      <!-- Phones: the chips on one row, then the search (full width) beside the view switch. -->
      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="filter" :options="tabs" label="Filter virtual machines" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search virtual machines" class="min-w-0 flex-1 md:flex-none" />
        <ViewToggle v-model="view" class="shrink-0" />
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">{{ search ? 'Nothing matches your search.' : 'No machines with this status.' }}</p>
      <div v-else-if="view === 'cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="m in shown" :key="m.id" class="relative flex min-w-0 flex-col gap-4 rounded-[22px] border bg-card p-5 transition-colors hover:border-primary/40" :class="gone(m) ? 'opacity-70' : ''">
          <div class="flex items-start gap-3">
            <ImageIcon :image="m.image" />
            <div class="min-w-0 flex-1">
              <!-- The whole card opens the machine; the menu sits above the link. -->
              <RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: m.id } }" class="block truncate font-mono text-[15px] font-semibold after:absolute after:inset-0 after:rounded-[22px]">{{ m.name }}</RouterLink>
              <p class="truncate text-[13px] text-muted-foreground"><CountryFlag :code="m.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ m.region.name }} · {{ m.image.name }}<template v-if="!projectId"> · {{ m.project.name }}</template></p>
            </div>
            <StatusBadge :status="m.status" :busy="m.busy" />
            <MachineActions v-if="auth.can('resources.manage')" :org="org" :machine="m" variant="menu" />
          </div>
          <p class="font-mono text-sm" :class="m.public_ip ? '' : 'text-muted-foreground'">
            {{ m.status === 'destroyed' ? 'Destroyed' : m.status === 'failed' ? 'Not created' : (m.public_ip ?? m.private_ip ?? 'Address assigned when ready') }}
          </p>
          <div class="grid grid-cols-3 gap-2 rounded-2xl bg-muted p-3 text-center">
            <div><p class="text-[11px] text-muted-foreground uppercase">vCPU</p><p class="font-mono font-semibold">{{ m.size.cpu }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Memory</p><p class="font-mono font-semibold">{{ memory(m.size.memory_mb) }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Disk</p><p class="font-mono font-semibold">{{ m.boot_disk_gb }} GB</p></div>
          </div>
          <p v-if="m.price" class="text-sm text-muted-foreground">
            <span class="font-mono font-semibold text-foreground">{{ formatMoney(m.price.amount.amount, m.price.amount.currency) }}</span>/{{ m.price.unit }} · {{ (m.paid_monthly ? 'Yearly, paid monthly' : cycleLabel[m.billing_cycle]) }}
          </p>
          <p v-else-if="m.failure_message" class="text-sm text-destructive">{{ m.failure_message }}</p>
        </article>
      </div>
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="w-full min-w-[860px] text-sm">
          <thead class="border-b bg-muted/50 text-left text-[13px] text-muted-foreground">
            <tr><th class="px-5 py-3 font-medium">Machine</th><th class="px-3 py-3 font-medium">Status</th><th class="px-3 py-3 font-medium">Size</th><th class="px-3 py-3 font-medium">Addresses</th><th class="px-3 py-3 font-medium">Network</th><th class="px-3 py-3 font-medium">Billing</th><th class="px-5 py-3" /></tr>
          </thead>
          <tbody class="divide-y">
            <tr v-for="m in shown" :key="m.id" :class="gone(m) ? 'opacity-60' : ''">
              <td class="px-5 py-3"><div class="flex items-center gap-3"><ImageIcon :image="m.image" size="sm" /><div class="min-w-0"><RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: m.id } }" class="font-mono font-semibold hover:underline">{{ m.name }}</RouterLink><p class="text-[13px] text-muted-foreground">{{ m.image.name }} · <CountryFlag :code="m.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ m.region.name }}<template v-if="!projectId"> · {{ m.project.name }}</template></p></div></div></td>
              <td class="px-3 py-3"><StatusBadge :status="m.status" :busy="m.busy" /></td>
              <td class="px-3 py-3 font-mono whitespace-nowrap">{{ m.size.cpu }} vCPU · {{ memory(m.size.memory_mb) }}</td>
              <td class="px-3 py-3 font-mono">{{ m.public_ip ?? '—' }}<p class="text-[13px] text-muted-foreground">{{ m.private_ip ?? '' }}</p></td>
              <td class="px-3 py-3"><RouterLink v-if="m.network" :to="{ name: 'networks.show', params: { network: m.network.id } }" class="font-mono whitespace-nowrap hover:underline">{{ m.network.name }}</RouterLink><span v-else class="text-muted-foreground">—</span></td>
              <td class="px-3 py-3"><template v-if="m.price"><span class="font-mono">{{ formatMoney(m.price.amount.amount, m.price.amount.currency) }}/{{ m.price.unit }}</span> <span class="text-[12px] text-muted-foreground">{{ (m.paid_monthly ? 'Yearly, paid monthly' : cycleLabel[m.billing_cycle]) }}</span></template>
                <p><SpendSoFar kind="machine" :id="m.id" compact /></p></td>
              <td class="px-5 py-3 text-right"><MachineActions v-if="auth.can('resources.manage')" :org="org" :machine="m" variant="menu" /></td>
            </tr>
          </tbody>
        </table>
      </section>
      <ListPager v-if="data" v-model="page" :meta="data.meta" label="Machines" />
    </template>
  </div>
</template>
