<script setup lang="ts">
import { keepPreviousData, useQuery } from '@tanstack/vue-query'
import { Boxes, Plus } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import FilterTabs from '@/components/compute/FilterTabs.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import ListPager from '@/components/layout/ListPager.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { vpcApi } from '@/lib/compute'
import { dateText, dateTimeText } from '@/lib/dates'
import { useProjects } from '@/lib/projects'
import { useAuth } from '@/stores/auth'

/** The organization's VPCs (docs/NETWORKING.md, VPCs): each a private range in one region, with tiers for machines. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const filter = ref<'all' | 'live' | 'gone'>('all')
const page = ref(1)
watch(filter, () => { page.value = 1 })
const { currentId: projectId } = useProjects(org)
const { data, error } = useQuery({
  queryKey: computed(() => ['vpcs', org.value, projectId.value, filter.value, page.value]),
  queryFn: () => vpcApi.vpcs(org.value, { status: filter.value, page: page.value, project_id: projectId.value ?? undefined }),
  placeholderData: keepPreviousData,
  refetchInterval: (q) => (q.state.data?.data.some((v) => v.busy) ? 3000 : false),
})
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: data.value?.meta.counts.all },
  { value: 'live' as const, label: 'Active', count: data.value?.meta.counts.live },
  { value: 'gone' as const, label: 'Deleted', count: data.value?.meta.counts.gone },
])
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="VPCs">
      <template #description><span>Virtual private clouds: one private range in a region, split into tiers for your machines{{ data ? ` · up to ${data.limits.max_vpcs}` : '' }}.</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child><RouterLink :to="{ name: 'vpcs.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New VPC</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!data" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-48 rounded-[22px]" /></div>
    <section v-else-if="!data.meta.counts.all" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Boxes class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No VPCs yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">A VPC keeps a group of networks (tiers) together behind one router, like web, app and database tiers of one application.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1"><RouterLink :to="{ name: 'vpcs.create' }">Create a VPC</RouterLink></Button>
    </section>
    <template v-else>
      <FilterTabs v-model="filter" :options="tabs" label="Filter VPCs" />
      <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="v in data.data" :key="v.id" class="relative flex min-h-[190px] min-w-0 flex-col gap-3.5 rounded-[22px] border bg-card p-6 transition-colors hover:border-primary/40" :class="v.status === 'deleted' ? 'opacity-70' : ''">
          <div class="flex items-center gap-3">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Boxes class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0 flex-1">
              <RouterLink :to="{ name: 'vpcs.show', params: { vpc: v.id } }" class="block truncate font-mono text-base font-semibold after:absolute after:inset-0 after:rounded-[22px]">{{ v.name }}</RouterLink>
              <p class="flex min-w-0 items-center gap-1.5 text-[13px] text-muted-foreground"><span class="truncate">{{ v.type.name }} ·</span><CountryFlag :code="v.region.country_code" size="sm" /><span class="truncate">{{ v.region.name }}</span></p>
            </div>
            <StatusBadge :status="v.status" :busy="v.busy" />
          </div>
          <div>
            <p class="font-mono text-xl font-semibold tracking-tight">{{ v.cidr }}</p>
            <p class="mt-1 truncate text-[12.5px] text-muted-foreground">{{ v.tiers.length }} tier{{ v.tiers.length === 1 ? '' : 's' }}<template v-if="v.source_nat_ip"> · outbound {{ v.source_nat_ip }}</template></p>
          </div>
          <p class="mt-auto truncate text-[13px] text-muted-foreground" :title="dateTimeText(v.created_at)">Created {{ dateText(v.created_at) }}</p>
        </article>
      </div>
      <ListPager v-model="page" :meta="data.meta" label="VPCs" />
    </template>
  </div>
</template>
