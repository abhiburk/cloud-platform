<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import { useProjects } from '@/lib/projects'
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { HardDrive, Plus } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
import SpendSoFar from '@/components/billing/SpendSoFar.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import ViewToggle from '@/components/compute/ViewToggle.vue'
import ListPager from '@/components/layout/ListPager.vue'
import VolumeActions from '@/components/compute/VolumeActions.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { matches } from '@/lib/search'
import { cycleLabel, storageApi, type Volume } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useViewMode } from '@/lib/viewMode'
import { useAuth } from '@/stores/auth'

/** Data volumes, in the same card layout as machines; refreshes while one is changing. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const view = useViewMode('volumes')
// The filter and page live on the server: 10 a page, counts for every tab.
const filter = ref<'all' | 'attached' | 'available' | 'gone'>('all')
const page = ref(1)
watch(filter, () => { page.value = 1 })
// The current project's (all of them when none is chosen).
const { currentId: projectId } = useProjects(org)
watch(projectId, () => { page.value = 1 })
const { data, error } = useQuery({
  queryKey: computed(() => ['volumes', org.value, projectId.value, filter.value, page.value]),
  queryFn: () => storageApi.volumes(org.value, { status: filter.value, page: page.value, project_id: projectId.value ?? undefined }),
  placeholderData: keepPreviousData,
  refetchInterval: (q) => (q.state.data?.data.some((v) => v.busy) ? 3000 : false),
})
const gone = (v: Volume) => ['deleted', 'failed'].includes(v.status)
// This page's rows; the server already applied the filter.
const search = ref('')
const shown = computed(() => (data.value?.data ?? []).filter((v) => matches(search.value, v.name, v.region.name, v.project.name, v.virtual_machine?.name, `${v.size_gb} GB`)))
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: data.value?.meta.counts.all },
  { value: 'attached' as const, label: 'Attached', count: data.value?.meta.counts.attached },
  { value: 'available' as const, label: 'Not attached', count: data.value?.meta.counts.available },
  { value: 'gone' as const, label: 'Deleted', count: data.value?.meta.counts.gone },
])
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Volumes">
      <template #description><span v-if="data">{{ data.limits.volume_gb }} of {{ data.limits.max_volume_gb }} GB in use · billed per GB while they exist, attached or not</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child class="h-10 px-3 sm:h-11 sm:px-5"><RouterLink :to="{ name: 'volumes.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New volume</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!data" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-52 rounded-[22px]" /></div>

    <section v-else-if="!data.meta.counts.all" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><HardDrive class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No volumes yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Add storage that outlives a machine: attach it, detach it, move it to another machine in the same region.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1 h-11"><RouterLink :to="{ name: 'volumes.create' }">Create a volume</RouterLink></Button>
    </section>

    <template v-else>
      <!-- Phones: the chips on one row, then the search (full width) beside the view switch. -->
      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="filter" :options="tabs" label="Filter volumes" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search volumes" class="min-w-0 flex-1 md:flex-none" />
        <ViewToggle v-model="view" class="shrink-0" />
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">{{ search ? 'Nothing matches your search.' : 'No volumes with this status.' }}</p>
      <div v-else-if="view === 'cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="v in shown" :key="v.id" class="relative flex min-w-0 flex-col gap-4 rounded-[22px] border bg-card p-5" :class="gone(v) ? 'opacity-70' : ''">
          <div class="flex items-start gap-3">
            <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><HardDrive class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0 flex-1">
              <p class="truncate font-mono text-[15px] font-semibold">{{ v.name }}</p>
              <p class="truncate text-[13px] text-muted-foreground">{{ v.kind === 'boot' ? 'Boot disk' : 'SSD block storage' }} · <CountryFlag :code="v.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ v.region.name }}<template v-if="!projectId"> · {{ v.project.name }}</template></p>
            </div>
            <StatusBadge :status="v.status" :busy="v.busy" />
            <VolumeActions v-if="auth.can('resources.manage')" :org="org" :volume="v" />
          </div>
          <p class="text-sm">
            <template v-if="v.virtual_machine">Attached to <RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: v.virtual_machine.id } }" class="font-mono font-semibold text-primary hover:underline">{{ v.virtual_machine.name }}</RouterLink></template>
            <span v-else class="text-muted-foreground">{{ v.status === 'deleted' ? 'Deleted' : v.status === 'failed' ? 'Not created' : 'Not attached' }}</span>
          </p>
          <div class="grid grid-cols-3 gap-2 rounded-2xl bg-muted p-3 text-center">
            <div><p class="text-[11px] text-muted-foreground uppercase">Size</p><p class="font-mono font-semibold">{{ v.size_gb }} GB</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Region</p><p class="truncate font-mono font-semibold">{{ v.region.code }}</p></div>
            <div><p class="text-[11px] text-muted-foreground uppercase">Device</p><p class="font-mono font-semibold">{{ v.device ?? '—' }}</p></div>
          </div>
          <p v-if="v.price" class="text-sm text-muted-foreground">
            <span class="font-mono font-semibold text-foreground">{{ formatMoney(v.price.amount.amount, v.price.amount.currency) }}</span>/{{ v.price.unit }} · {{ cycleLabel[v.billing_cycle] }}
            <br><SpendSoFar kind="volume" :id="v.id" compact />
          </p>
          <p v-if="v.failure_message" class="text-sm text-destructive">{{ v.failure_message }}</p>
        </article>
      </div>
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="w-full min-w-[760px] text-sm">
          <thead class="border-b bg-muted/50 text-left text-[13px] text-muted-foreground">
            <tr><th class="px-5 py-3 font-medium">Volume</th><th class="px-3 py-3 font-medium">Status</th><th class="px-3 py-3 font-medium">Size</th><th class="px-3 py-3 font-medium">Attached to</th><th class="px-3 py-3 font-medium">Billing</th><th class="px-5 py-3" /></tr>
          </thead>
          <tbody class="divide-y">
            <tr v-for="v in shown" :key="v.id" :class="gone(v) ? 'opacity-60' : ''">
              <td class="px-5 py-3"><span class="font-mono font-semibold">{{ v.name }}</span><p class="text-[13px] text-muted-foreground">{{ v.kind === 'boot' ? 'Boot disk' : 'SSD block storage' }} · <CountryFlag :code="v.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ v.region.name }}<template v-if="!projectId"> · {{ v.project.name }}</template></p></td>
              <td class="px-3 py-3"><StatusBadge :status="v.status" :busy="v.busy" /></td>
              <td class="px-3 py-3 font-mono">{{ v.size_gb }} GB</td>
              <td class="px-3 py-3"><RouterLink v-if="v.virtual_machine" :to="{ name: 'virtual-machines.show', params: { virtualMachine: v.virtual_machine.id } }" class="font-mono hover:underline">{{ v.virtual_machine.name }}</RouterLink><span v-else class="text-muted-foreground">—</span>
                <span v-if="v.device" class="ml-1 font-mono text-[12px] text-muted-foreground">{{ v.device }}</span></td>
              <td class="px-3 py-3"><template v-if="v.price"><span class="font-mono">{{ formatMoney(v.price.amount.amount, v.price.amount.currency) }}/{{ v.price.unit }}</span> <span class="text-[12px] text-muted-foreground">{{ cycleLabel[v.billing_cycle] }}</span></template>
                <p><SpendSoFar kind="volume" :id="v.id" compact /></p></td>
              <td class="px-5 py-3 text-right"><VolumeActions v-if="auth.can('resources.manage')" :org="org" :volume="v" /></td>
            </tr>
          </tbody>
        </table>
      </section>
      <ListPager v-if="data" v-model="page" :meta="data.meta" label="Volumes" />
    </template>
  </div>
</template>
