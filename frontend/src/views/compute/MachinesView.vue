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
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import ViewToggle from '@/components/compute/ViewToggle.vue'
import ListPager from '@/components/layout/ListPager.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { matches } from '@/lib/search'
import { computeApi, cycleLabel, memory, unitShort, type Machine } from '@/lib/compute'
import { dateText, dateTimeText, sinceText } from '@/lib/dates'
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
const address = (m: Machine) => (m.status === 'destroyed' ? 'Destroyed' : m.status === 'failed' ? 'Not created' : (m.public_ip ?? m.private_ip ?? 'Address when ready'))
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
        <Button v-if="auth.can('resources.manage')" as-child ><RouterLink :to="{ name: 'virtual-machines.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New virtual machine</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!data" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-52 rounded-[22px]" /></div>

    <section v-else-if="!data.meta.counts.all" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Server class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No virtual machines yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Pick a region, an operating system and a size. Your machine is ready in about a minute.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1"><RouterLink :to="{ name: 'virtual-machines.create' }">Create your first virtual machine</RouterLink></Button>
    </section>

    <template v-else>
      <!-- Phones: the chips on one row, then the search (full width) beside the view switch. -->
      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="filter" :options="tabs" label="Filter virtual machines" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search virtual machines" class="min-w-0 flex-1 md:flex-none" />
        <ViewToggle v-model="view" class="shrink-0" />
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">{{ search ? 'Nothing matches your search.' : 'No machines with this status.' }}</p>
      <!-- Listing design "Card B": name, image and region, status; the address large with the size under it; created and price. -->
      <div v-else-if="view === 'cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="m in shown" :key="m.id" class="relative flex min-h-[212px] min-w-0 flex-col gap-3.5 rounded-[22px] border bg-card p-6 transition-colors hover:border-primary/40" :class="gone(m) ? 'opacity-70' : ''">
          <div class="flex items-center gap-3">
            <ImageIcon :image="m.image" />
            <div class="min-w-0 flex-1">
              <!-- The whole card opens the machine; the menu sits above the link. -->
              <RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: m.id } }" class="block truncate text-base font-semibold after:absolute after:inset-0 after:rounded-[22px]" :class="m.display_name ? '' : 'font-mono'">{{ m.display_name ?? m.name }}</RouterLink>
              <p class="flex min-w-0 items-center gap-1.5 text-[13px] text-muted-foreground"><span class="truncate">{{ m.image.name }} ·</span><CountryFlag :code="m.region.country_code" size="sm" /><span class="truncate">{{ m.region.name }}</span></p>
            </div>
            <StatusBadge :status="m.status" :busy="m.busy" />
          </div>
          <div>
            <p class="font-mono text-xl font-semibold tracking-tight" :class="m.public_ip ? '' : 'text-muted-foreground'">{{ address(m) }}</p>
            <p class="mt-1 text-[12.5px] text-muted-foreground">{{ m.size.cpu }} vCPU · {{ memory(m.size.memory_mb) }} · {{ m.boot_disk_gb }} GB</p>
          </div>
          <p v-if="m.failure_message && gone(m)" class="text-[13px] text-destructive">{{ m.failure_message }}</p>
          <div class="mt-auto flex items-center justify-between gap-3 text-[13px] text-muted-foreground">
            <span class="min-w-0 flex-1 truncate" :title="dateTimeText(m.created_at)">Created {{ dateText(m.created_at) }} · {{ sinceText(m.created_at) }}</span>
            <span v-if="m.price" class="shrink-0"><span class="font-mono font-semibold text-foreground">{{ formatMoney(m.price.amount.amount, m.price.amount.currency) }}</span>/{{ unitShort(m.price.unit) ?? m.price.unit }}</span>
            <MachineActions v-if="auth.can('resources.manage')" :org="org" :machine="m" variant="menu" class="-mr-2" />
          </div>
        </article>
      </div>
      <!-- Listing design "Table 2": six columns, each with its detail underneath. -->
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="list-table min-w-[960px]">
          <thead><tr><th>Machine</th><th>Status</th><th>Specs</th><th>Address</th><th>Created</th><th class="text-right">Cost</th><th><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="m in shown" :key="m.id" :class="gone(m) ? 'opacity-60' : ''">
              <td><RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: m.id } }" class="font-semibold hover:underline" :class="m.display_name ? '' : 'font-mono'">{{ m.display_name ?? m.name }}</RouterLink><span v-if="m.display_name" class="sub font-mono">{{ m.name }}</span>
                <span class="sub">{{ m.image.name }} · {{ m.size.name }} · {{ m.region.name }}</span></td>
              <td><StatusBadge :status="m.status" :busy="m.busy" /></td>
              <td class="whitespace-nowrap"><span class="font-mono">{{ m.size.cpu }} vCPU · {{ memory(m.size.memory_mb) }}</span><span class="sub">{{ m.boot_disk_gb }} GB disk</span></td>
              <td class="font-mono">{{ m.public_ip ?? m.private_ip ?? '—' }}<span v-if="m.public_ip && m.private_ip" class="sub font-mono">{{ m.private_ip }}</span></td>
              <td class="whitespace-nowrap" :title="dateTimeText(m.created_at)">{{ dateText(m.created_at) }}<span class="sub">{{ sinceText(m.created_at) }}</span></td>
              <td class="text-right whitespace-nowrap"><template v-if="m.price"><span class="font-mono font-semibold">{{ formatMoney(m.price.amount.amount, m.price.amount.currency) }}</span><span class="sub">per {{ m.price.unit }} · {{ m.paid_monthly ? 'yearly, paid monthly' : cycleLabel(m.billing_cycle).toLowerCase() }}</span></template><span v-else class="text-muted-foreground">—</span></td>
              <td class="w-12 text-right"><MachineActions v-if="auth.can('resources.manage')" :org="org" :machine="m" variant="menu" /></td>
            </tr>
          </tbody>
        </table>
      </section>
      <ListPager v-if="data" v-model="page" :meta="data.meta" label="Machines" />
    </template>
  </div>
</template>
