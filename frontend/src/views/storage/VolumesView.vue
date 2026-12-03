<script setup lang="ts">
import PageHeader from '@/components/layout/PageHeader.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import { useProjects } from '@/lib/projects'
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { HardDrive, Plus } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import FilterTabs from '@/components/compute/FilterTabs.vue'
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
import { cycleLabel, storageApi, unitShort, type Volume } from '@/lib/compute'
import { dateText, dateTimeText, sinceText } from '@/lib/dates'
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
const shown = computed(() => (data.value?.data ?? []).filter((v) => matches(search.value, v.name, v.region.name, v.project.name, v.virtual_machine?.name, v.storage_class?.name, `${v.size_gb} GB`)))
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
        <Button v-if="auth.can('resources.manage')" as-child ><RouterLink :to="{ name: 'volumes.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New volume</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!data" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-52 rounded-[22px]" /></div>

    <section v-else-if="!data.meta.counts.all" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><HardDrive class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No volumes yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Add storage that outlives a machine: attach it, detach it, move it to another machine in the same region.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1"><RouterLink :to="{ name: 'volumes.create' }">Create a volume</RouterLink></Button>
    </section>

    <template v-else>
      <!-- Phones: the chips on one row, then the search (full width) beside the view switch. -->
      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="filter" :options="tabs" label="Filter volumes" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search volumes" class="min-w-0 flex-1 md:flex-none" />
        <ViewToggle v-model="view" class="shrink-0" />
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">{{ search ? 'Nothing matches your search.' : 'No volumes with this status.' }}</p>
      <!-- Listing design "Card B": name, kind and region, status; the size large with where it is attached; created and price. -->
      <div v-else-if="view === 'cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="v in shown" :key="v.id" class="relative flex min-h-[212px] min-w-0 flex-col gap-3.5 rounded-[22px] border bg-card p-6" :class="gone(v) ? 'opacity-70' : ''">
          <div class="flex items-center gap-3">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><HardDrive class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0 flex-1">
              <p class="truncate font-mono text-base font-semibold">{{ v.name }}</p>
              <p class="flex min-w-0 items-center gap-1.5 text-[13px] text-muted-foreground"><span class="truncate">{{ v.kind === 'boot' ? 'Boot disk' : 'SSD block storage' }} ·</span><CountryFlag :code="v.region.country_code" size="sm" /><span class="truncate">{{ v.region.name }}</span></p>
            </div>
            <StatusBadge :status="v.status" :busy="v.busy" />
          </div>
          <div>
            <p class="font-mono text-xl font-semibold tracking-tight">{{ v.size_gb }} GB<span v-if="v.storage_class" class="ml-2 font-sans text-[13px] font-normal text-muted-foreground">{{ v.storage_class.name }}</span></p>
            <p class="mt-1 truncate text-[12.5px] text-muted-foreground">
              <template v-if="v.virtual_machine">Attached to <RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: v.virtual_machine.id } }" class="relative z-10 font-mono font-semibold text-primary hover:underline">{{ v.virtual_machine.name }}</RouterLink><template v-if="v.device"> · {{ v.device }}</template></template>
              <template v-else>{{ v.status === 'deleted' ? 'Deleted' : v.status === 'failed' ? 'Not created' : 'Not attached' }}</template>
            </p>
          </div>
          <p v-if="v.failure_message" class="text-[13px] text-destructive">{{ v.failure_message }}</p>
          <div class="mt-auto flex items-center justify-between gap-3 text-[13px] text-muted-foreground">
            <span class="min-w-0 flex-1 truncate" :title="dateTimeText(v.created_at)">Created {{ dateText(v.created_at) }} · {{ sinceText(v.created_at) }}</span>
            <span v-if="v.price" class="shrink-0"><span class="font-mono font-semibold text-foreground">{{ formatMoney(v.price.amount.amount, v.price.amount.currency) }}</span>/{{ unitShort[v.price.unit] ?? v.price.unit }}</span>
            <VolumeActions v-if="auth.can('resources.manage')" :org="org" :volume="v" class="-mr-2" />
          </div>
        </article>
      </div>
      <!-- Listing design "Table 2". -->
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="list-table min-w-[900px]">
          <thead><tr><th>Volume</th><th>Status</th><th>Size</th><th>Attached to</th><th>Created</th><th class="text-right">Cost</th><th><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="v in shown" :key="v.id" :class="gone(v) ? 'opacity-60' : ''">
              <td><span class="font-mono font-semibold">{{ v.name }}</span><span class="sub">{{ v.kind === 'boot' ? 'Boot disk' : 'SSD block storage' }} · {{ v.region.name }}</span></td>
              <td><StatusBadge :status="v.status" :busy="v.busy" /></td>
              <td class="font-mono whitespace-nowrap">{{ v.size_gb }} GB<span class="sub">{{ [v.storage_class?.name, v.device].filter(Boolean).join(' · ') }}</span></td>
              <td><RouterLink v-if="v.virtual_machine" :to="{ name: 'virtual-machines.show', params: { virtualMachine: v.virtual_machine.id } }" class="font-mono hover:underline">{{ v.virtual_machine.name }}</RouterLink><span v-else class="text-muted-foreground">—</span></td>
              <td class="whitespace-nowrap" :title="dateTimeText(v.created_at)">{{ dateText(v.created_at) }}<span class="sub">{{ sinceText(v.created_at) }}</span></td>
              <td class="text-right whitespace-nowrap"><template v-if="v.price"><span class="font-mono font-semibold">{{ formatMoney(v.price.amount.amount, v.price.amount.currency) }}</span><span class="sub">per {{ v.price.unit }} · {{ v.paid_monthly ? 'yearly, paid monthly' : cycleLabel[v.billing_cycle].toLowerCase() }}</span></template><span v-else class="text-muted-foreground">—</span></td>
              <td class="w-12 text-right"><VolumeActions v-if="auth.can('resources.manage')" :org="org" :volume="v" /></td>
            </tr>
          </tbody>
        </table>
      </section>
      <ListPager v-if="data" v-model="page" :meta="data.meta" label="Volumes" />
    </template>
  </div>
</template>
