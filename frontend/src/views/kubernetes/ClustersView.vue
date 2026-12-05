<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Boxes, Plus } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import FilterTabs from '@/components/compute/FilterTabs.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import ViewToggle from '@/components/compute/ViewToggle.vue'
import ClusterActions from '@/components/kubernetes/ClusterActions.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { memory } from '@/lib/compute'
import { dateText, dateTimeText, sinceText } from '@/lib/dates'
import { kubernetesApi, nodeCount, type Cluster } from '@/lib/kubernetes'
import { formatMoney } from '@/lib/onboarding'
import { matches } from '@/lib/search'
import { useViewMode } from '@/lib/viewMode'
import { useAuth } from '@/stores/auth'

/** The organization's Kubernetes clusters as cards or a table (as the machines list); polls while one changes. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const view = useViewMode('kubernetes')
const { data: clusters, error } = useQuery({
  queryKey: computed(() => ['kubernetes', org.value]),
  queryFn: () => kubernetesApi.clusters(org.value),
  refetchInterval: (q) => (q.state.data?.some((c) => c.busy || c.status === 'provisioning') ? 3000 : false),
})
const gone = (c: Cluster) => ['deleted', 'failed'].includes(c.status)
const filter = ref<'all' | 'running' | 'stopped' | 'gone'>('all')
const inFilter = (c: Cluster) => filter.value === 'all' || (filter.value === 'gone' ? gone(c) : filter.value === 'stopped' ? c.status === 'stopped' : !gone(c) && c.status !== 'stopped')
const count = (f: typeof filter.value) => (clusters.value ?? []).filter((c) => (f === 'all' ? true : f === 'gone' ? gone(c) : f === 'stopped' ? c.status === 'stopped' : !gone(c) && c.status !== 'stopped')).length
const tabs = computed(() => [
  { value: 'all' as const, label: 'All', count: count('all') },
  { value: 'running' as const, label: 'Running', count: count('running') },
  { value: 'stopped' as const, label: 'Stopped', count: count('stopped') },
  { value: 'gone' as const, label: 'Deleted', count: count('gone') },
])
const search = ref('')
const shown = computed(() => (clusters.value ?? []).filter((c) => inFilter(c) && matches(search.value, c.name, c.version.name, c.region.name, c.plan.name, c.public_ip)))
const address = (c: Cluster) => (c.status === 'deleted' ? 'Deleted' : c.status === 'failed' ? 'Not created' : (c.public_ip ?? 'Address when ready'))
const specs = (c: Cluster) => `${c.plan.cpu ?? '?'} vCPU · ${memory(c.plan.memory_mb ?? 0)} per node`
const live = computed(() => (clusters.value ?? []).filter((c) => !gone(c)))
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Kubernetes">
      <template #description><span v-if="clusters">{{ live.length }} cluster{{ live.length === 1 ? '' : 's' }} · {{ live.reduce((n, c) => n + nodeCount(c), 0) }} nodes running as machines</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child><RouterLink :to="{ name: 'kubernetes.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New cluster</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!clusters" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-52 rounded-[22px]" /></div>

    <section v-else-if="!clusters.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Boxes class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No Kubernetes clusters yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Choose a version, a plan for the nodes and how many workers. The cluster is ready in a few minutes; then download its kubeconfig and use kubectl.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1"><RouterLink :to="{ name: 'kubernetes.create' }">Create your first cluster</RouterLink></Button>
    </section>

    <template v-else>
      <div class="flex flex-wrap items-center gap-3">
        <FilterTabs v-model="filter" :options="tabs" label="Filter clusters" class="min-w-0 flex-[1_1_100%] md:flex-1" />
        <SearchBox v-model="search" label="Search clusters" class="min-w-0 flex-1 md:flex-none" />
        <ViewToggle v-model="view" class="shrink-0" />
      </div>
      <p v-if="!shown.length" class="text-muted-foreground">{{ search ? 'Nothing matches your search.' : 'No clusters with this status.' }}</p>
      <!-- Cards as the machines': name, version and region, status; the address large with the nodes under it; created and cost. -->
      <div v-else-if="view === 'cards'" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="c in shown" :key="c.id" class="relative flex min-h-[212px] min-w-0 flex-col gap-3.5 rounded-[22px] border bg-card p-6 transition-colors hover:border-primary/40" :class="gone(c) ? 'opacity-70' : ''">
          <div class="flex items-center gap-3">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Boxes class="size-5" aria-hidden="true" /></span>
            <div class="min-w-0 flex-1">
              <RouterLink :to="{ name: 'kubernetes.show', params: { cluster: c.id } }" class="block truncate font-mono text-base font-semibold after:absolute after:inset-0 after:rounded-[22px]">{{ c.name }}</RouterLink>
              <p class="flex min-w-0 items-center gap-1.5 text-[13px] text-muted-foreground"><span class="truncate">Kubernetes {{ c.version.name }} ·</span><CountryFlag :code="c.region.country_code ?? null" size="sm" /><span class="truncate">{{ c.region.name }}</span></p>
            </div>
            <StatusBadge :status="c.status" :busy="c.busy" />
          </div>
          <div>
            <p class="font-mono text-xl font-semibold tracking-tight" :class="c.public_ip ? '' : 'text-muted-foreground'">{{ address(c) }}</p>
            <p class="mt-1 text-[12.5px] text-muted-foreground">{{ c.control_nodes }} control · {{ c.workers }} worker{{ c.workers === 1 ? '' : 's' }}{{ c.autoscaling ? ` (auto ${c.autoscaling.min}–${c.autoscaling.max})` : '' }} · {{ specs(c) }}</p>
          </div>
          <p v-if="c.failure_message && gone(c)" class="text-[13px] text-destructive">{{ c.failure_message }}</p>
          <div class="mt-auto flex items-center justify-between gap-3 text-[13px] text-muted-foreground">
            <span class="min-w-0 flex-1 truncate" :title="dateTimeText(c.created_at)">Created {{ dateText(c.created_at) }} · {{ sinceText(c.created_at) }}</span>
            <span v-if="c.cost" class="shrink-0" :title="`${formatMoney(c.cost.per_hour, c.cost.currency)} an hour`"><span class="font-mono font-semibold text-foreground">{{ formatMoney(c.cost.per_month, c.cost.currency) }}</span>/mo</span>
            <ClusterActions v-if="auth.can('resources.manage')" :org="org" :cluster="c" variant="menu" class="-mr-2" />
          </div>
        </article>
      </div>
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="list-table min-w-[960px]">
          <thead><tr><th>Cluster</th><th>Status</th><th>Nodes</th><th>Address</th><th>Created</th><th class="text-right">Cost</th><th><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="c in shown" :key="c.id" :class="gone(c) ? 'opacity-60' : ''">
              <td><RouterLink :to="{ name: 'kubernetes.show', params: { cluster: c.id } }" class="font-mono font-semibold hover:underline">{{ c.name }}</RouterLink>
                <span class="sub flex items-center gap-1">Kubernetes {{ c.version.name }} · {{ c.region.name }}</span></td>
              <td><StatusBadge :status="c.status" :busy="c.busy" /><span v-if="c.failure_message && gone(c)" class="sub text-destructive">{{ c.failure_message }}</span></td>
              <td class="whitespace-nowrap"><span class="font-mono">{{ c.control_nodes }} control · {{ c.workers }} worker{{ c.workers === 1 ? '' : 's' }}</span>
                <span class="sub">{{ specs(c) }}{{ c.autoscaling ? ` · auto ${c.autoscaling.min}–${c.autoscaling.max}` : '' }}{{ c.ha ? ' · HA' : '' }}</span></td>
              <td class="font-mono">{{ c.public_ip ?? '—' }}<span v-if="c.endpoint" class="sub font-mono">{{ c.endpoint }}</span></td>
              <td class="whitespace-nowrap" :title="dateTimeText(c.created_at)">{{ dateText(c.created_at) }}<span class="sub">{{ sinceText(c.created_at) }}</span></td>
              <td class="text-right whitespace-nowrap"><template v-if="c.cost"><span class="font-mono font-semibold">{{ formatMoney(c.cost.per_month, c.cost.currency) }}</span><span class="sub">a month · {{ formatMoney(c.cost.per_hour, c.cost.currency) }}/h</span></template><span v-else class="text-muted-foreground">—</span></td>
              <td class="w-12 text-right"><ClusterActions v-if="auth.can('resources.manage')" :org="org" :cluster="c" variant="menu" /></td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>
