<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Globe, Plus } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import FirewallPanel from '@/components/network/FirewallPanel.vue'
import LoadBalancerPanel from '@/components/network/LoadBalancerPanel.vue'
import PortForwardingPanel from '@/components/network/PortForwardingPanel.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { errorMessage } from '@/lib/api'
import { computeApi, publicIpApi, unitShort, type Network, type PublicIp } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'

/** A network's public IPs (docs/NETWORKING.md, N2/N3): machines' own, and extra ones acquired for port forwarding. */
const props = defineProps<{ org: string; network: Network; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['network-public-ips', props.org, props.network.id])
const { data: ips } = useQuery({
  queryKey: key, queryFn: () => publicIpApi.ofNetwork(props.org, props.network.id),
  refetchInterval: (q) => (q.state.data?.some((ip) => ip.busy || ip.port_forwarding_rules.some((r) => r.busy) || ip.load_balancers.some((l) => l.busy)) ? 4000 : false),
})
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', props.org]), queryFn: () => computeApi.catalog(props.org) })
const hourly = computed(() => catalog.value?.extras.find((e) => e.code === 'public_ipv4')?.prices.hourly ?? null)
const priceText = computed(() => (hourly.value ? `${formatMoney(hourly.value.amount.amount, hourly.value.amount.currency)}/${unitShort(hourly.value.unit) ?? hourly.value.unit}` : null))
const machineName = (id: string | null) => props.network.machines?.find((m) => m.id === id)?.name ?? 'a machine'
const usable = computed(() => props.network.kind === 'isolated' && ['allocated', 'implemented'].includes(props.network.status))

const acquireOpen = ref(false)
const busy = ref(false)
async function acquire() {
  busy.value = true
  try {
    await publicIpApi.acquire(props.org, props.network.id)
    toast.success('Acquiring a public IP. It is ready in a few seconds.')
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
const releasing = ref<PublicIp | null>(null)
async function release() {
  if (!releasing.value) return
  try {
    await publicIpApi.release(props.org, releasing.value.id)
    toast.success('Releasing the IP. Its charges stop once it is released.')
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const statusText: Record<PublicIp['status'], string> = { acquiring: 'Acquiring…', ready: 'Ready', releasing: 'Releasing…', released: 'Released', failed: 'Failed' }
</script>

<template>
  <div class="flex flex-col gap-4">
    <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
      <SectionHeader title="Public IPs" :hint="`Machines' own addresses, and extra IPs that forward ports to machines on this network.${priceText ? ` An extra IP costs ${priceText}, from acquire until release.` : ''}`">
        <Button v-if="canManage && usable" size="sm" variant="outline" class="bg-card shadow-none" :disabled="busy" @click="acquireOpen = true"><Plus class="size-4" aria-hidden="true" />Acquire IP</Button>
      </SectionHeader>
      <p v-if="!usable" class="text-sm text-muted-foreground">Public IPs are acquired on isolated networks in use.</p>
      <p v-else-if="ips && !ips.length" class="flex items-center gap-2 text-sm text-muted-foreground"><Globe class="size-4" aria-hidden="true" />No public IPs yet. Machines ordered with a public IPv4 get their own; acquire one to forward ports.</p>
      <ul v-else class="divide-y">
        <li v-for="ip in ips ?? []" :key="ip.id" class="flex flex-wrap items-center gap-3 py-3 text-sm">
          <span class="w-36 font-mono font-semibold">{{ ip.address ?? '—' }}</span>
          <span class="min-w-48 flex-1 text-muted-foreground">
            <template v-if="ip.extra">Extra IP · {{ ip.port_forwarding_rules.length }} forwarded {{ ip.port_forwarding_rules.length === 1 ? 'port' : 'ports' }}</template>
            <template v-else>Points at <RouterLink v-if="ip.virtual_machine_id" :to="{ name: 'virtual-machines.show', params: { virtualMachine: ip.virtual_machine_id, tab: 'networking' } }" class="text-primary hover:underline">{{ machineName(ip.virtual_machine_id) }}</RouterLink> (all ports, firewall on its page)</template>
          </span>
          <span :class="ip.status === 'failed' ? 'text-destructive' : ip.busy ? 'text-muted-foreground' : ''" :title="ip.failure_message ?? undefined">{{ statusText[ip.status] }}</span>
          <Button v-if="canManage && ip.extra && ip.status === 'ready'" size="sm" variant="ghost" class="text-destructive hover:text-destructive" @click="releasing = ip">Release</Button>
        </li>
      </ul>
    </section>

    <template v-for="ip in (ips ?? []).filter((x) => x.extra && x.status === 'ready')" :key="ip.id">
      <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader :title="ip.address ?? 'Extra IP'" hint="Forwarded and balanced ports reach machines only when the firewall allows them." />
        <PortForwardingPanel :org="org" :ip="ip" :machines="network.machines ?? []" :can-manage="canManage" :query-key="key" />
        <LoadBalancerPanel :org="org" :ip="ip" :machines="network.machines ?? []" :can-manage="canManage" :query-key="key" />
      </section>
      <FirewallPanel :org="org" :public-ip-id="ip.id" :can-manage="canManage" />
    </template>

    <ConfirmDialog v-model:open="acquireOpen" title="Acquire a public IP?" :description="`An extra IPv4 address on ${network.name}${priceText ? `, billed ${priceText} until you release it` : ''}. Forward its ports to machines here, and allow them in its firewall.`"
      confirm="Acquire IP" @confirmed="acquire" />
    <ConfirmDialog :open="releasing !== null" :title="releasing ? `Release ${releasing.address}?` : ''" description="Its forwarded ports and firewall rules go with it, and its charges stop. The address may go to someone else."
      confirm="Release IP" destructive @update:open="(o: boolean) => { if (!o) releasing = null }" @confirmed="release" />
  </div>
</template>
