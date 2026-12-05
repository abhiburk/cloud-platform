<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Boxes, Plus } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import ClusterActions from '@/components/kubernetes/ClusterActions.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { memory } from '@/lib/compute'
import { dateText, dateTimeText, sinceText } from '@/lib/dates'
import { kubernetesApi, nodeCount } from '@/lib/kubernetes'
import { matches } from '@/lib/search'
import { useAuth } from '@/stores/auth'

/** The organization's Kubernetes clusters (as CloudStack lists them): version, state, nodes, region. Polls while one changes. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { data: clusters, error } = useQuery({
  queryKey: computed(() => ['kubernetes', org.value]),
  queryFn: () => kubernetesApi.clusters(org.value),
  refetchInterval: (q) => (q.state.data?.some((c) => c.busy) ? 3000 : false),
})
const search = ref('')
const shown = computed(() => (clusters.value ?? []).filter((c) => matches(search.value, c.name, c.version.name, c.region.name, c.plan.name, c.public_ip)))
const gone = (status: string) => ['deleted', 'failed'].includes(status)
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Kubernetes">
      <template #description><span>Managed clusters: the control plane and worker nodes run as machines in your account.</span></template>
      <template #actions>
        <Button v-if="auth.can('resources.manage')" as-child><RouterLink :to="{ name: 'kubernetes.create' }"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">New cluster</span><span class="sm:hidden">New</span></RouterLink></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <div v-else-if="!clusters" class="grid gap-4 md:grid-cols-2 xl:grid-cols-3"><Skeleton v-for="i in 3" :key="i" class="h-48 rounded-[22px]" /></div>

    <section v-else-if="!clusters.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Boxes class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No Kubernetes clusters yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Choose a version, a plan for the nodes and how many workers. The cluster is ready in a few minutes; then download its kubeconfig and use kubectl.</p>
      <Button v-if="auth.can('resources.manage')" as-child class="mt-1"><RouterLink :to="{ name: 'kubernetes.create' }">Create your first cluster</RouterLink></Button>
    </section>

    <template v-else>
      <SearchBox v-model="search" label="Search clusters" class="self-end" />
      <p v-if="!shown.length" class="text-muted-foreground">Nothing matches your search.</p>
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="list-table min-w-[900px]">
          <thead><tr><th>Cluster</th><th>Status</th><th>Nodes</th><th>Endpoint</th><th>Created</th><th><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="c in shown" :key="c.id" :class="gone(c.status) ? 'opacity-60' : ''">
              <td><RouterLink :to="{ name: 'kubernetes.show', params: { cluster: c.id } }" class="font-mono font-semibold hover:underline">{{ c.name }}</RouterLink>
                <span class="sub">Kubernetes {{ c.version.name }} · {{ c.region.name }}</span></td>
              <td><StatusBadge :status="c.status" :busy="c.busy" /><span v-if="c.failure_message && gone(c.status)" class="sub text-destructive">{{ c.failure_message }}</span></td>
              <td class="whitespace-nowrap"><span class="font-mono">{{ c.control_nodes }} control · {{ c.workers }} worker{{ c.workers === 1 ? '' : 's' }}</span>
                <span class="sub">{{ c.plan.name }}<template v-if="c.plan.cpu"> ({{ c.plan.cpu }} vCPU · {{ memory(c.plan.memory_mb ?? 0) }})</template>{{ c.autoscaling ? ` · autoscaling ${c.autoscaling.min}–${c.autoscaling.max}` : '' }}{{ c.ha ? ' · HA' : '' }}</span></td>
              <td class="font-mono">{{ c.endpoint ?? '—' }}<span class="sub">{{ nodeCount(c) }} nodes</span></td>
              <td class="whitespace-nowrap" :title="dateTimeText(c.created_at)">{{ dateText(c.created_at) }}<span class="sub">{{ sinceText(c.created_at) }}</span></td>
              <td class="w-12 text-right"><ClusterActions v-if="auth.can('resources.manage')" :org="org" :cluster="c" variant="menu" /></td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>
  </div>
</template>
