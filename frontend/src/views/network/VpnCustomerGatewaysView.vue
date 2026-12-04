<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { KeyRound, Pencil, Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import CustomerGatewayDialog from '@/components/network/CustomerGatewayDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { computeApi, vpnApi, type VpnCustomerGateway } from '@/lib/compute'
import { useAuth } from '@/stores/auth'

/** The organization's VPN customer gateways (CloudStack's Network → VPN customer gateway): the other ends of site-to-site tunnels. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
const queryClient = useQueryClient()
const key = computed(() => ['vpn-customer-gateways', org.value])
const { data: gateways, error } = useQuery({ queryKey: key, queryFn: () => vpnApi.customerGateways(org.value), refetchInterval: (q) => (q.state.data?.some((g) => g.busy) ? 3000 : false) })
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value) })
const regions = computed(() => (catalog.value?.regions ?? []).map((r) => ({ id: r.id, name: r.name })))
const regionName = (id: string) => regions.value.find((r) => r.id === id)?.name ?? '—'

const dialogOpen = ref(false)
const editing = ref<VpnCustomerGateway | null>(null)
async function saved(g: VpnCustomerGateway) {
  toast.success(editing.value ? `Saving ${g.name}. Reset its connections to apply the change.` : `Adding ${g.name}.`)
  await queryClient.invalidateQueries({ queryKey: key.value })
}
const removing = ref<VpnCustomerGateway | null>(null)
async function remove() {
  const g = removing.value
  if (!g) return
  try {
    await vpnApi.deleteCustomerGateway(org.value, g.id)
    toast.success(`Deleting ${g.name}.`)
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="VPN customer gateways" description="Your side of site-to-site VPN: each device's public address, the networks behind it, and the IPsec settings it uses.">
      <template #actions><Button v-if="canManage" @click="editing = null; dialogOpen = true"><Plus class="size-4" aria-hidden="true" />Add customer gateway</Button></template>
    </PageHeader>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!gateways" class="h-40 rounded-[22px]" />
    <section v-else-if="!gateways.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><KeyRound class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No customer gateways yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Add your office router or another cloud's VPN endpoint, then connect a VPC to it.</p>
    </section>
    <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
      <table class="list-table min-w-[900px]">
        <thead><tr><th>Name</th><th>Region</th><th>Device</th><th>Networks behind it</th><th>IPsec</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="g in gateways" :key="g.id">
            <td class="font-mono font-semibold">{{ g.name }}</td>
            <td>{{ regionName(g.region_id) }}</td>
            <td class="font-mono">{{ g.gateway }}</td>
            <td class="font-mono text-[13px]">{{ g.cidrs.join(', ') }}</td>
            <td class="text-[13px]">{{ g.ike_version === 'ike' ? 'IKE auto' : g.ike_version.toUpperCase() }}<span class="sub font-mono">IKE {{ g.ike_policy }} · ESP {{ g.esp_policy }}{{ g.dead_peer_detection ? ' · DPD' : '' }}{{ g.force_encapsulation ? ' · NAT-T' : '' }}</span></td>
            <td :title="g.failure_message ?? undefined"><StatusBadge :status="g.status" :busy="g.busy" /></td>
            <td class="w-24 text-right whitespace-nowrap">
              <Button v-if="canManage && g.status === 'ready'" variant="ghost" size="icon" class="size-8" :aria-label="`Edit ${g.name}`" @click="editing = g; dialogOpen = true"><Pencil class="size-4" aria-hidden="true" /></Button>
              <Button v-if="canManage && ['ready', 'failed'].includes(g.status)" variant="ghost" size="icon" class="size-8 text-destructive hover:bg-destructive/10 hover:text-destructive" :aria-label="`Delete ${g.name}`" @click="removing = g"><Trash2 class="size-4" aria-hidden="true" /></Button>
            </td>
          </tr>
        </tbody>
      </table>
    </section>
    <CustomerGatewayDialog v-model:open="dialogOpen" :org="org" :gateway="editing" :regions="regions" @saved="saved" />
    <ConfirmDialog :open="removing !== null" :title="removing ? `Delete ${removing.name}?` : ''" description="Only if no VPN connection uses it." confirm="Delete" destructive
      @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="remove" />
  </div>
</template>
