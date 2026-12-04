<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Copy, Globe } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import FirewallPanel from '@/components/network/FirewallPanel.vue'
import LoadBalancerPanel from '@/components/network/LoadBalancerPanel.vue'
import PortForwardingPanel from '@/components/network/PortForwardingPanel.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { computeApi, monthlyEstimate, networkApi, publicIpApi, rateText, type PublicIp } from '@/lib/compute'
import { dateTimeText } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

/** One public IP (like CloudStack's IP page): what it is, its firewall, and for extra IPs port forwarding and load balancing. */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.publicIp))
const key = computed(() => ['public-ip', org.value, id.value])
const canManage = computed(() => auth.can('resources.manage'))
const queryClient = useQueryClient()
const { data: ip, error } = useQuery({
  queryKey: key, queryFn: () => publicIpApi.show(org.value, id.value),
  refetchInterval: (q) => {
    const d = q.state.data
    return d && (d.busy || d.firewall_rules.some((r) => r.busy) || d.port_forwarding_rules.some((r) => r.busy) || d.load_balancers.some((l) => l.busy)) ? 3000 : false
  },
})
const { data: network } = useQuery({
  queryKey: computed(() => ['network', org.value, ip.value?.network.id]),
  queryFn: () => networkApi.network(org.value, ip.value!.network.id),
  enabled: computed(() => !!ip.value?.extra),
})
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), enabled: computed(() => !!ip.value?.extra) })
const hourly = computed(() => catalog.value?.extras.find((e) => e.code === 'public_ipv4')?.prices.hourly ?? null)

type Tab = 'overview' | 'firewall' | 'forwarding' | 'balancing'
const tab = ref<Tab>((route.query.tab as Tab) ?? 'overview')
watch(tab, (t) => router.replace({ query: { ...route.query, tab: t === 'overview' ? undefined : t } }))
const tabs = computed(() => [['overview', 'Overview', ''], ['firewall', 'Firewall', String(ip.value?.firewall_rules.length ?? 0)],
  ...(ip.value?.extra ? [['forwarding', 'Port forwarding', String(ip.value.port_forwarding_rules.length)], ['balancing', 'Load balancing', String(ip.value.load_balancers.length)]] : [])] as [Tab, string, string][])
const statusText: Record<PublicIp['status'], string> = { acquiring: 'Acquiring…', ready: 'Ready', releasing: 'Releasing…', released: 'Released', failed: 'Failed' }

const releasing = ref(false)
async function release() {
  try {
    await publicIpApi.release(org.value, id.value)
    toast.success('Releasing the IP. Its charges stop once it is released.')
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
async function copy(text: string) {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!ip" class="h-40 rounded-[22px]" />
    <template v-else>
      <section class="flex flex-wrap items-center gap-4 rounded-[22px] border bg-card p-6">
        <span class="flex size-14 shrink-0 items-center justify-center rounded-2xl bg-secondary text-primary"><Globe class="size-7" aria-hidden="true" /></span>
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-3">
            <h1 class="font-mono text-2xl font-bold">{{ ip.address ?? 'Acquiring…' }}</h1>
            <button v-if="ip.address" type="button" class="rounded-md p-1 text-muted-foreground hover:text-foreground" aria-label="Copy the address" @click="copy(ip.address)"><Copy class="size-4" aria-hidden="true" /></button>
            <span class="text-sm" :class="ip.status === 'failed' ? 'text-destructive' : 'text-muted-foreground'" :title="ip.failure_message ?? undefined">{{ statusText[ip.status] }}</span>
          </div>
          <p class="mt-1 text-sm text-muted-foreground">
            {{ ip.extra ? 'Extra IP' : 'Machine IP' }} on <RouterLink :to="{ name: 'networks.show', params: { network: ip.network.id } }" class="font-mono text-primary hover:underline">{{ ip.network.name }}</RouterLink> ·
            <CountryFlag :code="ip.network.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ ip.network.region.name }}
          </p>
        </div>
        <Button v-if="canManage && ip.extra && ip.status === 'ready'" variant="outline" class="bg-card text-destructive shadow-none hover:text-destructive" @click="releasing = true">Release IP</Button>
      </section>

      <div role="tablist" aria-label="Public IP sections" class="flex flex-wrap gap-1 border-b">
        <button v-for="t in tabs" :key="t[0]" type="button" role="tab" :aria-selected="tab === t[0]"
          class="border-b-2 px-3.5 py-3 text-sm font-semibold" :class="tab === t[0] ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'" @click="tab = t[0]">
          {{ t[1] }} <span v-if="t[2]" class="font-mono text-[12px] text-muted-foreground">{{ t[2] }}</span>
        </button>
      </div>

      <section v-if="tab === 'overview'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Details" />
        <dl class="grid gap-x-8 gap-y-3 text-sm sm:grid-cols-2">
          <div><dt class="text-muted-foreground">Type</dt><dd>{{ ip.extra ? 'Extra IP, for port forwarding and load balancing' : 'A machine\'s own IP: all its ports, filtered by the firewall' }}</dd></div>
          <div v-if="ip.virtual_machine"><dt class="text-muted-foreground">Points at</dt>
            <dd><RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: ip.virtual_machine.id } }" class="font-mono text-primary hover:underline">{{ ip.virtual_machine.name }}</RouterLink></dd></div>
          <div><dt class="text-muted-foreground">Network</dt><dd class="font-mono">{{ ip.network.name }}</dd></div>
          <div><dt class="text-muted-foreground">Billing</dt>
            <dd v-if="!ip.extra">Included in the machine's price</dd>
            <dd v-else-if="hourly"><span class="font-mono font-semibold">{{ rateText(hourly) }}</span><span class="text-muted-foreground"> · about {{ monthlyEstimate(hourly) }} a month, until released</span></dd>
            <dd v-else>Hourly, until released</dd></div>
          <div><dt class="text-muted-foreground">Acquired</dt><dd>{{ dateTimeText(ip.created_at) }}</dd></div>
          <div><dt class="text-muted-foreground">Inbound rules</dt><dd>{{ ip.firewall_rules.length }} firewall {{ ip.firewall_rules.length === 1 ? 'rule' : 'rules' }}</dd></div>
        </dl>
      </section>
      <FirewallPanel v-else-if="tab === 'firewall'" :org="org" :public-ip-id="ip.id" :can-manage="canManage" />
      <section v-else-if="tab === 'forwarding'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <PortForwardingPanel :org="org" :ip="ip" :machines="network?.machines ?? []" :can-manage="canManage" :query-key="key" />
      </section>
      <LoadBalancerPanel v-else-if="tab === 'balancing'" :org="org" :ip="ip" :machines="network?.machines ?? []" :can-manage="canManage" :query-key="key" />

      <ConfirmDialog v-model:open="releasing" :title="`Release ${ip.address}?`" description="Its forwarded ports, load balancers and firewall rules go with it, and its charges stop. The address may go to someone else."
        confirm="Release IP" destructive @confirmed="release" />
    </template>
  </div>
</template>
