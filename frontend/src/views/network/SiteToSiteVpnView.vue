<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { RotateCw, Router, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import CountryFlag from '@/components/catalog/CountryFlag.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { vpnApi, type VpnConnection } from '@/lib/compute'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

/** Site-to-site VPN across the organization's VPCs (CloudStack's Network → VPN gateways and VPN connections). */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const canManage = computed(() => auth.can('resources.manage'))
const queryClient = useQueryClient()
const key = computed(() => ['site-to-site-vpn', org.value])
const { data, error } = useQuery({
  queryKey: key, queryFn: () => vpnApi.overview(org.value),
  refetchInterval: (q) => (q.state.data?.data.some((r) => r.gateway?.busy || r.connections.some((c) => c.busy || c.status === 'pending')) ? 3000 : false),
})
const statusOf = (c: VpnConnection) => (c.status === 'connected' ? 'running' : c.status === 'disconnected' ? 'stopped' : c.status === 'error' ? 'failed' : c.status)
type Confirm = { title: string; description: string; confirm: string; go: () => Promise<unknown>; done: string }
const confirming = ref<Confirm | null>(null)
async function run(c: Confirm) {
  try {
    await c.go()
    startTask(c.done)
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Site-to-site VPN" description="IPsec tunnels from your VPCs to your offices and other clouds. Each VPC has one VPN gateway; connect it to customer gateways.">
      <template #actions><Button variant="outline" class="bg-card shadow-none" as-child><RouterLink :to="{ name: 'vpn-customer-gateways.index' }">Customer gateways</RouterLink></Button></template>
    </PageHeader>
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!data" class="h-48 rounded-[22px]" />
    <section v-else-if="!data.meta.offered" class="rounded-[22px] border bg-card p-6 text-sm text-muted-foreground">Site-to-site VPN isn't offered yet.</section>
    <section v-else-if="!data.data.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><Router class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No VPN gateways yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Turn one on from a VPC's Site-to-site VPN tab, then connect it to a customer gateway.</p>
      <div v-if="data.meta.vpcs.length" class="flex flex-wrap justify-center gap-2">
        <Button v-for="v in data.meta.vpcs" :key="v.id" size="sm" variant="outline" class="bg-card shadow-none" as-child><RouterLink :to="{ name: 'vpcs.show', params: { vpc: v.id }, query: { tab: 'vpn' } }">{{ v.name }}</RouterLink></Button>
      </div>
    </section>
    <section v-for="row in data?.data ?? []" v-else :key="row.vpc.id" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
      <div class="flex flex-wrap items-center gap-3">
        <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Router class="size-5" aria-hidden="true" /></span>
        <div class="min-w-0 flex-1 basis-[calc(100%-3.5rem)] sm:basis-0">
          <RouterLink :to="{ name: 'vpcs.show', params: { vpc: row.vpc.id }, query: { tab: 'vpn' } }" class="font-mono text-base font-semibold hover:underline">{{ row.vpc.name }}</RouterLink>
          <p class="flex items-center gap-1.5 text-[13px] text-muted-foreground"><CountryFlag :code="row.vpc.region.country_code" size="sm" />{{ row.vpc.region.name }}
            <template v-if="row.gateway?.public_ip"> · gateway <span class="font-mono text-foreground">{{ row.gateway.public_ip }}</span></template></p>
        </div>
        <StatusBadge v-if="row.gateway" :status="row.gateway.status" :busy="row.gateway.busy" />
        <Button size="sm" variant="outline" class="bg-card shadow-none" as-child><RouterLink :to="{ name: 'vpcs.show', params: { vpc: row.vpc.id }, query: { tab: 'vpn' } }">Manage</RouterLink></Button>
      </div>
      <p v-if="!row.connections.length" class="text-sm text-muted-foreground">No connections yet.</p>
      <div v-else class="table-bleed">
        <table class="list-table min-w-[620px]">
          <thead><tr><th>Customer gateway</th><th>Their networks</th><th>Mode</th><th>State</th><th><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="c in row.connections" :key="c.id">
              <td><span class="font-mono font-semibold">{{ c.customer_gateway.name }}</span><span class="sub font-mono">{{ c.customer_gateway.gateway }}</span></td>
              <td class="font-mono text-[13px]">{{ c.customer_gateway.cidrs.join(', ') }}</td>
              <td>{{ c.passive ? 'Passive' : 'Initiates' }}</td>
              <td :title="c.failure_message ?? undefined"><StatusBadge :status="statusOf(c)" :busy="c.busy" /></td>
              <td class="w-24 text-right whitespace-nowrap">
                <template v-if="canManage && ['pending', 'connected', 'disconnected', 'error'].includes(c.status)">
                  <Button variant="ghost" size="icon" class="size-8" :aria-label="`Reset the connection to ${c.customer_gateway.name}`"
                    @click="confirming = { title: `Reset the connection to ${c.customer_gateway.name}?`, description: 'The tunnel drops and is set up again.', confirm: 'Reset', go: () => vpnApi.reset(org, c.id), done: 'Resetting the connection.' }"><RotateCw class="size-4" aria-hidden="true" /></Button>
                  <Button variant="danger-ghost" size="icon-sm" :aria-label="`Delete the connection to ${c.customer_gateway.name}`"
                    @click="confirming = { title: `Delete the connection to ${c.customer_gateway.name}?`, description: 'The tunnel goes down and its charges stop.', confirm: 'Delete connection', go: () => vpnApi.disconnect(org, c.id), done: 'Deleting the connection.' }"><Trash2 class="size-4" aria-hidden="true" /></Button>
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
    <ConfirmDialog :open="confirming !== null" :title="confirming?.title ?? ''" :description="confirming?.description ?? ''" :confirm="confirming?.confirm ?? ''" destructive
      @update:open="(o: boolean) => { if (!o) confirming = null }" @confirmed="confirming && run(confirming)" />
  </div>
</template>
