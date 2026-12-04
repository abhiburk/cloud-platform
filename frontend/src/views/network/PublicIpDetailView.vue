<script setup lang="ts">
import DetailHeader from '@/components/layout/DetailHeader.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Copy, Globe, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import FirewallPanel from '@/components/network/FirewallPanel.vue'
import LoadBalancerPanel from '@/components/network/LoadBalancerPanel.vue'
import RemoteAccessVpnCard from '@/components/network/RemoteAccessVpnCard.vue'
import PortForwardingPanel from '@/components/network/PortForwardingPanel.vue'
import FormField from '@/components/forms/FormField.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { computeApi, ipKind, monthlyEstimate, networkApi, publicIpApi, rateText } from '@/lib/compute'
import { dateTimeText } from '@/lib/dates'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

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

type Tab = 'overview' | 'firewall' | 'forwarding' | 'balancing' | 'vpn'
const tab = ref<Tab>((route.query.tab as Tab) ?? 'overview')
watch(tab, (t) => router.replace({ query: { ...route.query, tab: t === 'overview' ? undefined : t } }))
// Static NAT sends every port to one machine: firewall only. An extra IP without NAT takes forwarding and balancing.
const forRules = computed(() => (!!ip.value?.extra && ip.value.nat === null) || !!ip.value?.source_nat)
// A VPC's IP has no firewall: its tier's network ACL decides what gets in.
const tabs = computed(() => [['overview', 'Overview', ''], ...(ip.value?.vpc ? [] : [['firewall', 'Firewall', String(ip.value?.firewall_rules.length ?? 0)]]),
  ...(forRules.value && ip.value ? [['forwarding', 'Port forwarding', String(ip.value.port_forwarding_rules.length)], ['balancing', 'Load balancing', String(ip.value.load_balancers.length)]] : []),
  // The network's outbound address carries its remote access VPN.
  ...(ip.value?.source_nat && !ip.value.vpc ? [['vpn', 'VPN', '']] : [])] as [Tab, string, string][])

const releasing = ref(false)
watch(forRules, (yes) => { if (!yes && (tab.value === 'forwarding' || tab.value === 'balancing')) tab.value = 'overview' })

// Static NAT on an extra IP: pick a machine of its network without a public IP.
const natOpen = ref(false)
const natMachine = ref('')
const natError = ref('')
const natBusy = ref(false)
const natOffOpen = ref(false)
const natChoices = computed(() => (network.value?.machines ?? []).filter((m) => ['running', 'stopped'].includes(m.status)))
async function enableNat() {
  natBusy.value = true
  natError.value = ''
  try {
    queryClient.setQueryData(key.value, await publicIpApi.enableStaticNat(org.value, id.value, natMachine.value))
    toast.success('Static NAT is on: every port of the IP goes to the machine. Allow ports in the Firewall tab.')
    natOpen.value = false
  } catch (e) {
    natError.value = errorMessage(e)
  } finally {
    natBusy.value = false
  }
}
async function disableNat() {
  try {
    queryClient.setQueryData(key.value, await publicIpApi.disableStaticNat(org.value, id.value))
    startTask('Turning off static NAT')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
async function release() {
  try {
    await publicIpApi.release(org.value, id.value)
    startTask('Releasing the IP')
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
      <DetailHeader :title="ip.address ?? 'Acquiring…'" mono>
        <template #icon><Globe aria-hidden="true" /></template>
        <template #badges>
          <button v-if="ip.address" type="button" class="rounded-md p-1 text-muted-foreground hover:text-foreground" aria-label="Copy the address" @click="copy(ip.address)"><Copy class="size-4" aria-hidden="true" /></button>
          <StatusBadge :status="ip.status === 'acquiring' ? 'creating' : ip.status === 'releasing' ? 'deleting' : ip.status" :busy="ip.busy" :title="ip.failure_message ?? undefined" />
        </template>
        {{ ipKind(ip).label }} on <template v-if="ip.vpc">tier </template><RouterLink :to="{ name: 'networks.show', params: { network: ip.network.id } }" class="font-mono text-primary hover:underline">{{ ip.network.name }}</RouterLink>
        <template v-if="ip.vpc"> of <RouterLink :to="{ name: 'vpcs.show', params: { vpc: ip.vpc.id } }" class="font-mono text-primary hover:underline">{{ ip.vpc.name }}</RouterLink></template> ·
        <CountryFlag :code="ip.network.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ ip.network.region.name }}
        <template v-if="canManage && ip.extra && ip.status === 'ready'" #actions>
          <Button variant="danger-outline" @click="releasing = true"><Trash2 class="size-4" aria-hidden="true" />Release IP</Button>
        </template>
      </DetailHeader>

      <SectionTabs v-model="tab" :options="tabs.map((t) => ({ value: t[0], label: t[1], count: t[2] }))" label="Public IP sections" />

      <section v-if="tab === 'overview'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Details" />
        <dl class="grid gap-x-8 gap-y-3 text-sm sm:grid-cols-2">
          <div><dt class="text-muted-foreground">Type</dt><dd>{{ ipKind(ip).label }}<span class="text-muted-foreground"> · {{ ipKind(ip).hint }}</span></dd></div>
          <div v-if="ip.virtual_machine"><dt class="text-muted-foreground">Points at</dt>
            <dd><RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: ip.virtual_machine.id } }" class="font-mono text-primary hover:underline">{{ ip.virtual_machine.name }}</RouterLink></dd></div>
          <div><dt class="text-muted-foreground">Network</dt><dd class="font-mono">{{ ip.network.name }}</dd></div>
          <div><dt class="text-muted-foreground">Billing</dt>
            <dd v-if="!ip.extra">Included in the machine's price</dd>
            <dd v-else-if="hourly"><span class="font-mono font-semibold">{{ rateText(hourly) }}</span><span class="text-muted-foreground"> · about {{ monthlyEstimate(hourly) }} a month, until released</span></dd>
            <dd v-else>Hourly, until released</dd></div>
          <div><dt class="text-muted-foreground">Acquired</dt><dd>{{ dateTimeText(ip.created_at) }}</dd></div>
          <div v-if="ip.vpc"><dt class="text-muted-foreground">Inbound rules</dt><dd>The <RouterLink :to="{ name: 'networks.show', params: { network: ip.network.id } }" class="text-primary hover:underline">tier's network ACL</RouterLink></dd></div>
          <div v-else><dt class="text-muted-foreground">Inbound rules</dt><dd>{{ ip.firewall_rules.length }} firewall {{ ip.firewall_rules.length === 1 ? 'rule' : 'rules' }}</dd></div>
        </dl>
        <p v-if="!ip.extra && ip.nat === 'static'" class="mt-2 rounded-2xl border p-4 text-sm text-muted-foreground">
          <span class="block font-semibold text-foreground">Static NAT</span>
          On: this is {{ ip.virtual_machine?.name }}'s own IP, ordered and billed with it, so it stays on until the machine is destroyed. For an IP you can switch between machines or use for port forwarding, acquire an extra IP on the network.
        </p>
        <div v-if="ip.extra && canManage && ip.status === 'ready'" class="mt-2 flex flex-wrap items-center gap-3 rounded-2xl border p-4 text-sm">
          <div class="min-w-0 flex-1">
            <p class="font-semibold">Static NAT</p>
            <p class="text-muted-foreground">{{ ip.nat === 'static' ? `On: every port goes to ${ip.virtual_machine?.name}. Only firewall rules apply.` : 'Off. Turn it on to send every port to one machine (instead of forwarding or balancing).' }}</p>
          </div>
          <Button v-if="ip.nat === 'static'" variant="outline" class="bg-card shadow-none" :disabled="ip.busy" @click="natOffOpen = true">Disable static NAT</Button>
          <Button v-else variant="outline" class="bg-card shadow-none" :disabled="ip.busy || ip.port_forwarding_rules.length > 0 || ip.load_balancers.length > 0"
            :title="ip.port_forwarding_rules.length || ip.load_balancers.length ? 'Remove its port forwarding and load balancers first' : undefined" @click="natError = ''; natMachine = ''; natOpen = true">Enable static NAT</Button>
        </div>
      </section>
      <FirewallPanel v-else-if="tab === 'firewall'" :org="org" :public-ip-id="ip.id" :can-manage="canManage" />
      <section v-else-if="tab === 'forwarding'" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <PortForwardingPanel :org="org" :ip="ip" :machines="network?.machines ?? []" :can-manage="canManage" :query-key="key" />
      </section>
      <RemoteAccessVpnCard v-else-if="tab === 'vpn'" :org="org" kind="networks" :id="ip.network.id" :name="ip.network.name" :can-manage="canManage" always />
      <LoadBalancerPanel v-else-if="tab === 'balancing'" :org="org" :ip="ip" :machines="network?.machines ?? []" :can-manage="canManage" :query-key="key" />

      <Dialog v-model:open="natOpen">
        <DialogContent class="sm:max-w-md">
          <DialogHeader><DialogTitle>Enable static NAT on {{ ip.address }}</DialogTitle>
            <DialogDescription>Every port of the IP goes to the machine you pick, filtered by the IP's firewall. The machine's outbound traffic uses this address too.</DialogDescription></DialogHeader>
          <p v-if="natError" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ natError }}</p>
          <FormField id="nat-machine" label="Machine">
            <Select v-model="natMachine">
              <SelectTrigger id="nat-machine" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a machine" /></SelectTrigger>
              <SelectContent empty="No machines on this network.">
                <SelectItem v-for="m in natChoices" :key="m.id" :value="m.id"><span class="font-mono">{{ m.name }}</span> <span class="text-muted-foreground">· {{ m.private_ip }}</span></SelectItem>
              </SelectContent>
            </Select>
          </FormField>
          <DialogFooter>
            <Button variant="outline" @click="natOpen = false">Cancel</Button>
            <Button :disabled="natBusy || !natMachine" @click="enableNat">{{ natBusy ? 'Enabling…' : 'Enable static NAT' }}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <ConfirmDialog v-model:open="natOffOpen" :title="`Disable static NAT on ${ip.address}?`" :description="`Traffic to the IP stops reaching ${ip.virtual_machine?.name ?? 'its machine'}. The IP stays yours (still billed) for port forwarding or load balancing.`"
        confirm="Disable static NAT" destructive @confirmed="disableNat" />
      <ConfirmDialog v-model:open="releasing" :title="`Release ${ip.address}?`" description="Its forwarded ports, load balancers and firewall rules go with it, and its charges stop. The address may go to someone else."
        confirm="Release IP" destructive @confirmed="release" />
    </template>
  </div>
</template>
