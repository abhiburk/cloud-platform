<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Globe, Plus } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import SearchBox from '@/components/compute/SearchBox.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import AcquireIpDialog from '@/components/network/AcquireIpDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { hasPage, ipKind, networkApi, publicIpApi, type PublicIp } from '@/lib/compute'
import { dateText, dateTimeText } from '@/lib/dates'
import { useProjects } from '@/lib/projects'
import { matches } from '@/lib/search'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

/** Every public IP of the organization (like CloudStack's Public IP Addresses): machines' own and extra ones, each with its page. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { currentId: projectId } = useProjects(org)
const queryClient = useQueryClient()
const key = computed(() => ['public-ips', org.value, projectId.value])
const { data: ips, error } = useQuery({
  queryKey: key,
  queryFn: () => publicIpApi.all(org.value, { project_id: projectId.value ?? undefined }),
  refetchInterval: (q) => (q.state.data?.some((ip) => ip.busy) ? 3000 : false),
})
const search = ref('')
const shown = computed(() => (ips.value ?? []).filter((ip) => matches(search.value, ip.address, ip.network.name, ip.virtual_machine?.name, ip.network.region.name)))

// Extra IPs go on isolated networks in use.
const acquireOpen = ref(false)
const { data: networks } = useQuery({
  queryKey: computed(() => ['networks', org.value, projectId.value, 'for-ips']),
  queryFn: () => networkApi.networks(org.value, { per_page: 100, project_id: projectId.value ?? undefined }),
  enabled: acquireOpen,
})
const isolated = computed(() => (networks.value?.data ?? []).filter((n) => n.kind === 'isolated' && ['allocated', 'implemented'].includes(n.status))
  .map((n) => ({ id: n.id, name: n.name, region: n.region.name })))
async function acquired() {
  startTask('Acquiring a public IP')
  await queryClient.invalidateQueries({ queryKey: key.value })
}
const statusText: Record<PublicIp['status'], string> = { acquiring: 'Acquiring…', ready: 'Ready', releasing: 'Releasing…', released: 'Released', failed: 'Failed' }
const use = (ip: PublicIp) => (ip.nat === 'source' && !hasPage(ip) ? 'Outbound traffic of the network'
  : ip.nat === 'static' ? `${ip.firewall_rules.length} firewall ${ip.firewall_rules.length === 1 ? 'rule' : 'rules'}`
  : `${ip.port_forwarding_rules.length} forwarded ${ip.port_forwarding_rules.length === 1 ? 'port' : 'ports'} · ${ip.load_balancers.length} load ${ip.load_balancers.length === 1 ? 'balancer' : 'balancers'}`)
// Every IP has its page, a network's source NAT address too; a VPC's (or one the cloud hasn't named yet) is shown with its VPC or network.
const linkOf = (ip: PublicIp) => (hasPage(ip) ? { name: 'public-ips.show', params: { publicIp: ip.id } }
  : ip.vpc ? { name: 'vpcs.show', params: { vpc: ip.vpc.id } } : { name: 'networks.show', params: { network: ip.network.id } })
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Public IP addresses" description="Machines' own IPv4 addresses and extra ones you acquire for port forwarding and load balancing.">
      <template #actions>
        <Button v-if="auth.can('resources.manage')" @click="acquireOpen = true"><Plus class="size-4" aria-hidden="true" /><span class="hidden sm:inline">Acquire IP</span><span class="sm:hidden">Acquire</span></Button>
      </template>
    </PageHeader>

    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!ips" class="h-48 rounded-[22px]" />
    <section v-else-if="!ips.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Globe class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No public IPs yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Machines ordered with a public IPv4 get their own. Acquire an extra one on an isolated network to forward ports or balance load.</p>
    </section>
    <template v-else>
      <div class="flex justify-end"><SearchBox v-model="search" label="Search public IPs" class="w-full md:w-72" /></div>
      <p v-if="!shown.length" class="text-muted-foreground">Nothing matches your search.</p>
      <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
        <table class="list-table min-w-[820px]">
          <thead><tr><th>Address</th><th>Type</th><th>Network</th><th>Used for</th><th>Status</th><th>Acquired</th></tr></thead>
          <tbody>
            <tr v-for="ip in shown" :key="ip.id">
              <td><RouterLink :to="linkOf(ip)" class="font-mono font-semibold hover:underline">{{ ip.address ?? '—' }}</RouterLink></td>
              <td><span class="rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="ip.nat === 'source' ? 'bg-muted text-muted-foreground' : ip.nat === 'static' ? 'bg-secondary text-secondary-foreground' : 'bg-primary/10 text-primary'">{{ ipKind(ip).label }}</span>
                <span class="sub">{{ ipKind(ip).hint }}</span></td>
              <td><RouterLink :to="ip.vpc && ip.source_nat ? { name: 'vpcs.show', params: { vpc: ip.vpc.id } } : { name: 'networks.show', params: { network: ip.network.id } }" class="font-mono hover:underline">{{ ip.vpc && !ip.source_nat ? `${ip.vpc.name} / ${ip.network.name}` : ip.network.name }}</RouterLink>
                <span class="sub flex items-center gap-1"><CountryFlag :code="ip.network.region.country_code" size="sm" />{{ ip.network.region.name }}</span></td>
              <td class="text-muted-foreground">{{ use(ip) }}</td>
              <td :class="ip.status === 'failed' ? 'text-destructive' : ip.busy ? 'text-muted-foreground' : ''" :title="ip.failure_message ?? undefined">{{ statusText[ip.status] }}</td>
              <td class="whitespace-nowrap" :title="dateTimeText(ip.created_at)">{{ dateText(ip.created_at) }}</td>
            </tr>
          </tbody>
        </table>
      </section>
    </template>

    <AcquireIpDialog v-model:open="acquireOpen" :org="org" :networks="isolated" @acquired="acquired" />
  </div>
</template>
