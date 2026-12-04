<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { KeyRound, Plus, RotateCw, Router, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import PurchaseDialog from '@/components/marketplace/PurchaseDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { usePaymentModel } from '@/lib/billing'
import { monthlyEstimate, rateText, usageChargedText, vpnApi, type ChargeRow, type VpnConnection, type VpnCustomerGateway, type Vpc } from '@/lib/compute'

/**
 * A VPC's site-to-site VPN (CloudStack's VPC → VPN gateway and VPN connections, with the region's VPN customer
 * gateways): turn on the gateway, describe the other side, connect them. Connections can be billed per hour.
 */
const props = defineProps<{ org: string; vpc: Vpc; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['vpc-vpn', props.org, props.vpc.id])
const { data: vpn } = useQuery({
  queryKey: key, queryFn: () => vpnApi.show(props.org, props.vpc.id),
  refetchInterval: (q) => {
    const d = q.state.data
    return d && (d.gateway?.busy || d.connections.some((c) => c.busy || c.status === 'pending') || d.customer_gateways.some((g) => g.busy)) ? 3000 : false
  },
})
const refresh = () => queryClient.invalidateQueries({ queryKey: key.value })
const ready = computed(() => vpn.value?.gateway?.status === 'ready')
const usableCustomers = computed(() => (vpn.value?.customer_gateways ?? []).filter((g) => g.status === 'ready'))

async function act(fn: () => Promise<unknown>, done: string) {
  try {
    await fn()
    toast.success(done)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

// A connection: what it costs first (per hour, or free).
const model = usePaymentModel()
const connectOpen = ref(false)
const connectTo = ref('')
const passive = ref(false)
const connectBusy = ref(false)
const connectError = ref('')
const connectRows = computed((): ChargeRow[] => {
  const p = vpn.value?.connection_price
  const to = usableCustomers.value.find((g) => g.id === connectTo.value)
  return [
    { label: 'Connection', value: `${vpc.value.name} ↔ ${to?.name ?? '…'}` },
    ...(vpn.value?.connections_billed ? [
      { label: 'Price', value: p ? rateText(p) : 'Not priced yet', strong: true },
      ...(p?.monthly ? [{ label: 'About a month', value: monthlyEstimate(p) ?? '', strong: true }] : []),
      { label: 'Billed', value: 'Hourly, from now until you delete it' },
      { label: 'Tax', value: 'Added on the invoice' },
      { label: 'Charged', value: usageChargedText(model.value) },
    ] : [{ label: 'Price', value: 'No charge', strong: true }]),
  ]
})
const vpc = computed(() => props.vpc)
async function connect() {
  connectBusy.value = true
  connectError.value = ''
  try {
    await vpnApi.connect(props.org, props.vpc.id, { customer_gateway_id: connectTo.value, passive: passive.value })
    toast.success('Connecting. The tunnel comes up once both sides agree.')
    connectOpen.value = false
    await refresh()
  } catch (e) {
    connectError.value = errorMessage(e)
  } finally {
    connectBusy.value = false
  }
}

// The other side: address, networks, key, policies.
const customerOpen = ref(false)
const blank = () => ({ name: '', gateway: '', cidrs: '', key: '', ike: 'aes128-sha1;modp1536', esp: 'aes128-sha1', ikeLife: '86400', espLife: '3600', dpd: false, version: 'ike' as VpnCustomerGateway['ike_version'] })
const cg = ref(blank())
const cgErrors = ref<Record<string, string>>({})
const cgBusy = ref(false)
async function addCustomer() {
  cgBusy.value = true
  cgErrors.value = {}
  try {
    const f = cg.value
    await vpnApi.addCustomerGateway(props.org, { region_id: props.vpc.region.id, name: f.name.trim(), gateway: f.gateway.trim(), cidrs: f.cidrs.split(/[\s,]+/).filter(Boolean), preshared_key: f.key,
      ike_policy: f.ike.trim(), esp_policy: f.esp.trim(), ike_lifetime: Number(f.ikeLife), esp_lifetime: Number(f.espLife), dead_peer_detection: f.dpd, ike_version: f.version })
    toast.success('Adding the customer gateway.')
    customerOpen.value = false
    cg.value = blank()
    await refresh()
  } catch (e) {
    cgErrors.value = fieldErrors(e) ?? {}
    if (!Object.keys(cgErrors.value).length) toast.error(errorMessage(e))
  } finally {
    cgBusy.value = false
  }
}
const cidrError = computed(() => cgErrors.value.cidrs ?? Object.entries(cgErrors.value).find(([k]) => k.startsWith('cidrs.'))?.[1])

type Confirm = { title: string; description: string; confirm: string; go: () => Promise<unknown>; done: string }
const confirming = ref<Confirm | null>(null)
const askDelete = (c: VpnConnection) => { confirming.value = { title: `Delete the connection to ${c.customer_gateway.name}?`, description: 'The tunnel goes down and its charges stop.', confirm: 'Delete connection', go: () => vpnApi.disconnect(props.org, c.id), done: 'Deleting the connection.' } }
const statusOf = (c: VpnConnection) => (c.status === 'pending' ? 'pending' : c.status === 'connected' ? 'running' : c.status === 'disconnected' ? 'stopped' : c.status === 'error' ? 'failed' : c.status)
</script>

<template>
  <div v-if="vpn" class="flex flex-col gap-4">
    <section v-if="!vpn.offered" class="rounded-[22px] border bg-card p-6 text-sm text-muted-foreground">Site-to-site VPN isn't offered yet.</section>
    <template v-else>
      <!-- VPN gateway -->
      <section class="flex flex-wrap items-center gap-4 rounded-[22px] border bg-card p-6">
        <span class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-secondary text-primary"><Router class="size-5" aria-hidden="true" /></span>
        <div class="min-w-0 flex-1">
          <p class="font-semibold">VPN gateway</p>
          <p class="text-sm text-muted-foreground">
            <template v-if="!vpn.gateway">Off. Turn it on to connect this VPC to your office or another cloud over IPsec.</template>
            <template v-else-if="vpn.gateway.status === 'ready'">On, at <span class="font-mono text-foreground">{{ vpn.gateway.public_ip }}</span>: point your VPN device at this address.</template>
            <template v-else-if="vpn.gateway.status === 'failed'">Couldn't be turned on: {{ vpn.gateway.failure_message }}</template>
            <template v-else>Being {{ vpn.gateway.status === 'creating' ? 'turned on' : 'turned off' }}…</template>
          </p>
        </div>
        <StatusBadge v-if="vpn.gateway" :status="vpn.gateway.status" :busy="vpn.gateway.busy" />
        <template v-if="canManage && vpc.status === 'ready'">
          <Button v-if="!vpn.gateway" @click="act(() => vpnApi.enableGateway(org, vpc.id), 'Turning on the VPN gateway.')">Turn on</Button>
          <Button v-else-if="['ready', 'failed'].includes(vpn.gateway.status)" variant="outline" class="bg-card text-destructive shadow-none hover:text-destructive" :disabled="vpn.connections.length > 0"
            :title="vpn.connections.length ? 'Delete its connections first' : undefined"
            @click="confirming = { title: 'Turn off the VPN gateway?', description: 'The VPC can no longer reach your networks over VPN.', confirm: 'Turn off', go: () => vpnApi.deleteGateway(org, vpn!.gateway!.id), done: 'Turning off the VPN gateway.' }">Turn off</Button>
        </template>
      </section>

      <!-- Connections -->
      <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="VPN connections" :hint="vpn.connections_billed && vpn.connection_price ? `Each connection costs ${rateText(vpn.connection_price)}.` : 'Tunnels from the VPC to your customer gateways.'">
          <Button v-if="canManage" size="sm" :disabled="!ready || !usableCustomers.length" :title="!ready ? 'Turn on the VPN gateway first' : !usableCustomers.length ? 'Add a customer gateway first' : undefined"
            @click="connectError = ''; connectTo = usableCustomers[0]?.id ?? ''; passive = false; connectOpen = true"><Plus class="size-4" aria-hidden="true" />New connection</Button>
        </SectionHeader>
        <p v-if="!vpn.connections.length" class="text-sm text-muted-foreground">No connections yet.</p>
        <div v-else class="overflow-x-auto rounded-2xl border">
          <table class="w-full min-w-[620px] text-sm">
            <thead class="bg-muted/50"><tr class="text-left text-[12px] text-muted-foreground"><th class="px-3 py-2 font-semibold">Customer gateway</th><th class="font-semibold">Their networks</th><th class="font-semibold">Mode</th><th class="font-semibold">State</th><th><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="c in vpn.connections" :key="c.id" class="border-t">
                <td class="px-3 py-2"><span class="font-mono font-semibold">{{ c.customer_gateway.name }}</span><span class="block font-mono text-[12px] text-muted-foreground">{{ c.customer_gateway.gateway }}</span></td>
                <td class="font-mono text-[13px]">{{ c.customer_gateway.cidrs.join(', ') }}</td>
                <td>{{ c.passive ? 'Passive' : 'Initiates' }}</td>
                <td :title="c.failure_message ?? undefined"><span class="inline-flex items-center gap-2"><StatusBadge :status="statusOf(c)" :busy="c.busy" /><span v-if="['pending', 'disconnected', 'error'].includes(c.status)" class="text-[12px] text-muted-foreground">{{ c.status === 'pending' ? 'Waiting for the other side' : c.status }}</span></span></td>
                <td class="w-24 pr-2 text-right whitespace-nowrap">
                  <template v-if="canManage && ['pending', 'connected', 'disconnected', 'error'].includes(c.status)">
                    <Button variant="ghost" size="icon" class="size-8" :aria-label="`Reset the connection to ${c.customer_gateway.name}`"
                      @click="confirming = { title: `Reset the connection to ${c.customer_gateway.name}?`, description: 'The tunnel drops and is set up again.', confirm: 'Reset', go: () => vpnApi.reset(org, c.id), done: 'Resetting the connection.' }"><RotateCw class="size-4" aria-hidden="true" /></Button>
                    <Button variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Delete the connection to ${c.customer_gateway.name}`" @click="askDelete(c)"><Trash2 class="size-4" aria-hidden="true" /></Button>
                  </template>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <!-- Customer gateways -->
      <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Customer gateways" :hint="`Your side of a VPN: a device's address and the networks behind it, in ${vpc.region.name}.`">
          <Button v-if="canManage" size="sm" variant="outline" class="bg-card shadow-none" @click="cgErrors = {}; customerOpen = true"><Plus class="size-4" aria-hidden="true" />Add customer gateway</Button>
        </SectionHeader>
        <p v-if="!vpn.customer_gateways.length" class="text-sm text-muted-foreground">None yet.</p>
        <ul v-else class="divide-y rounded-2xl border">
          <li v-for="g in vpn.customer_gateways" :key="g.id" class="flex flex-wrap items-center gap-3 px-4 py-3 text-sm">
            <KeyRound class="size-4 text-muted-foreground" aria-hidden="true" />
            <span class="font-mono font-semibold">{{ g.name }}</span>
            <span class="font-mono text-muted-foreground">{{ g.gateway }} · {{ g.cidrs.join(', ') }}</span>
            <span class="flex-1 text-[12px] text-muted-foreground">{{ g.ike_version.toUpperCase() }} · IKE {{ g.ike_policy }} · ESP {{ g.esp_policy }}{{ g.dead_peer_detection ? ' · DPD' : '' }}</span>
            <StatusBadge :status="g.status" :busy="g.busy" :title="g.failure_message ?? undefined" />
            <Button v-if="canManage && ['ready', 'failed'].includes(g.status)" variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Delete customer gateway ${g.name}`"
              @click="confirming = { title: `Delete customer gateway ${g.name}?`, description: 'Only if no connection uses it.', confirm: 'Delete', go: () => vpnApi.deleteCustomerGateway(org, g.id), done: 'Deleting the customer gateway.' }"><Trash2 class="size-4" aria-hidden="true" /></Button>
          </li>
        </ul>
      </section>
    </template>

    <PurchaseDialog v-model:open="connectOpen" title="New VPN connection" :description="`From ${vpc.name}'s VPN gateway to one of your customer gateways.`" :rows="connectRows" :due="null"
      :notes="['The tunnel uses the customer gateway\'s key and policies; set the same on your device.']" confirm="Connect" :busy="connectBusy || !connectTo" :error="connectError" @confirm="connect">
      <FormField id="vpn-to" label="Customer gateway">
        <Select v-model="connectTo"><SelectTrigger id="vpn-to" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose one" /></SelectTrigger>
          <SelectContent><SelectItem v-for="g in usableCustomers" :key="g.id" :value="g.id"><span class="font-mono">{{ g.name }}</span> <span class="text-muted-foreground">· {{ g.gateway }}</span></SelectItem></SelectContent></Select>
      </FormField>
      <label class="flex items-center gap-2 text-sm"><Checkbox :model-value="passive" @update:model-value="(v) => (passive = v === true)" />Passive: wait for my device to start the tunnel</label>
    </PurchaseDialog>

    <Dialog v-model:open="customerOpen">
      <DialogContent class="sm:max-w-xl">
        <DialogHeader><DialogTitle>Add a customer gateway</DialogTitle><DialogDescription>The other end of the tunnel. Use the same key and policies on your device.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="addCustomer">
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField id="cg-name" label="Name" :error="cgErrors.name"><Input id="cg-name" v-model="cg.name" class="h-10 font-mono" placeholder="office" spellcheck="false" /></FormField>
            <FormField id="cg-gateway" label="Device's public IP" :error="cgErrors.gateway"><Input id="cg-gateway" v-model="cg.gateway" class="h-10 font-mono" placeholder="203.0.113.10" /></FormField>
          </div>
          <FormField id="cg-cidrs" label="Networks behind it" :error="cidrError"><Input id="cg-cidrs" v-model="cg.cidrs" class="h-10 font-mono" placeholder="192.168.10.0/24, 192.168.20.0/24" /></FormField>
          <FormField id="cg-key" label="Pre-shared key" :error="cgErrors.preshared_key" hint="At least 8 characters. It isn't shown again."><Input id="cg-key" v-model="cg.key" type="password" class="h-10 font-mono" autocomplete="new-password" /></FormField>
          <div class="grid gap-4 sm:grid-cols-[1fr_1fr_110px]">
            <FormField id="cg-ike" label="IKE policy" :error="cgErrors.ike_policy"><Input id="cg-ike" v-model="cg.ike" class="h-10 font-mono" /></FormField>
            <FormField id="cg-esp" label="ESP policy" :error="cgErrors.esp_policy"><Input id="cg-esp" v-model="cg.esp" class="h-10 font-mono" /></FormField>
            <FormField id="cg-version" label="IKE version">
              <Select v-model="cg.version"><SelectTrigger id="cg-version" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem value="ike">Auto</SelectItem><SelectItem value="ikev1">IKEv1</SelectItem><SelectItem value="ikev2">IKEv2</SelectItem></SelectContent></Select>
            </FormField>
          </div>
          <div class="grid gap-4 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
            <FormField id="cg-ike-life" label="IKE lifetime (s)" :error="cgErrors.ike_lifetime"><Input id="cg-ike-life" v-model="cg.ikeLife" class="h-10 font-mono" inputmode="numeric" /></FormField>
            <FormField id="cg-esp-life" label="ESP lifetime (s)" :error="cgErrors.esp_lifetime"><Input id="cg-esp-life" v-model="cg.espLife" class="h-10 font-mono" inputmode="numeric" /></FormField>
            <label class="flex h-10 items-center gap-2 text-sm"><Checkbox :model-value="cg.dpd" @update:model-value="(v) => (cg.dpd = v === true)" />Dead peer detection</label>
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" @click="customerOpen = false">Cancel</Button>
            <Button type="submit" :disabled="cgBusy || !cg.name || !cg.gateway || !cg.cidrs || cg.key.length < 8">{{ cgBusy ? 'Adding…' : 'Add customer gateway' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <ConfirmDialog :open="confirming !== null" :title="confirming?.title ?? ''" :description="confirming?.description ?? ''" :confirm="confirming?.confirm ?? ''" destructive
      @update:open="(o: boolean) => { if (!o) confirming = null }" @confirmed="confirming && act(confirming.go, confirming.done)" />
  </div>
</template>
