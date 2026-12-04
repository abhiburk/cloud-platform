<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, Route, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ChargeRows from '@/components/billing/ChargeRows.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { aclApi, networkApi, privateGatewayApi, type PrivateGateway, type Vpc } from '@/lib/compute'

/**
 * A VPC's private gateways (CloudStack's VPC → Private gateways): the VPC's address on another of your networks (L2 or
 * isolated, same region), and static routes sending chosen ranges through it. Free.
 */
const props = defineProps<{ org: string; vpc: Vpc; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['vpc-private-gateways', props.org, props.vpc.id])
const { data: gateways } = useQuery({ queryKey: key, queryFn: () => privateGatewayApi.list(props.org, props.vpc.id), refetchInterval: (q) => (q.state.data?.some((g) => g.busy) ? 3000 : false) })
const refresh = () => queryClient.invalidateQueries({ queryKey: key.value })

const creating = ref(false)
const { data: networks } = useQuery({
  queryKey: computed(() => ['networks', props.org, 'for-private-gateway', props.vpc.region.id]),
  queryFn: () => networkApi.networks(props.org, { per_page: 100, region_id: props.vpc.region.id }),
  enabled: creating,
})
const { data: lists } = useQuery({ queryKey: computed(() => ['vpc-acl-lists', props.org, props.vpc.id]), queryFn: () => aclApi.lists(props.org, props.vpc.id), enabled: creating })
const linkable = computed(() => (networks.value?.data ?? []).filter((n) => ['l2', 'isolated'].includes(n.kind) && ['allocated', 'implemented'].includes(n.status)))
const blank = () => ({ network: '', ip: '', gateway: '', netmask: '255.255.255.0', sourceNat: false, acl: 'default_allow' })
const form = ref(blank())
const errors = ref<Record<string, string>>({})
const failure = ref('')
const saving = ref(false)
async function create() {
  saving.value = true
  errors.value = {}
  failure.value = ''
  try {
    const f = form.value
    await privateGatewayApi.create(props.org, props.vpc.id, { network_id: f.network, ip_address: f.ip.trim(), gateway: f.gateway.trim(), netmask: f.netmask.trim(), source_nat: f.sourceNat,
      acl_list_id: f.acl === 'default_allow' ? null : f.acl })
    toast.success('Adding the private gateway.')
    creating.value = false
    form.value = blank()
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
const routeInput = ref<Record<string, string>>({})
const routeError = ref<Record<string, string>>({})
async function addRoute(g: PrivateGateway) {
  routeError.value[g.id] = ''
  try {
    await privateGatewayApi.addRoute(props.org, g.id, (routeInput.value[g.id] ?? '').trim())
    routeInput.value[g.id] = ''
    toast.success('Adding the route.')
    await refresh()
  } catch (e) {
    routeError.value[g.id] = fieldErrors(e)?.cidr ?? errorMessage(e)
  }
}
type Confirm = { title: string; description: string; confirm: string; go: () => Promise<unknown>; done: string }
const confirming = ref<Confirm | null>(null)
async function run(c: Confirm) {
  try {
    await c.go()
    toast.success(c.done)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Private gateways" hint="Connect the VPC to another of your networks in this region, and route chosen ranges (an office, another site) through it.">
      <Button variant="outline" class="bg-card shadow-none" v-if="canManage && vpc.status === 'ready'" size="sm" @click="errors = {}; failure = ''; creating = true"><Plus class="size-4" aria-hidden="true" />Add private gateway</Button>
    </SectionHeader>
    <p v-if="gateways && !gateways.length" class="text-sm text-muted-foreground">No private gateways yet.</p>

    <article v-for="g in gateways ?? []" :key="g.id" class="overflow-hidden rounded-2xl border">
      <header class="flex flex-wrap items-center gap-3 bg-muted/50 px-4 py-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Route class="size-4" aria-hidden="true" /></span>
        <div class="min-w-0 flex-1">
          <p class="font-mono font-semibold">{{ g.ip_address }} <span class="font-sans font-normal text-muted-foreground">on</span> {{ g.network.name }}</p>
          <p class="text-[12.5px] text-muted-foreground">Gateway {{ g.gateway }} · netmask {{ g.netmask }}{{ g.source_nat ? ' · source NAT' : '' }} · ACL {{ g.acl_list?.name ?? 'default_allow' }}</p>
        </div>
        <StatusBadge :status="g.status" :busy="g.busy" :title="g.failure_message ?? undefined" />
        <Button v-if="canManage && ['ready', 'failed'].includes(g.status)" variant="ghost" size="icon" class="size-8 text-destructive hover:bg-destructive/10 hover:text-destructive" :disabled="g.routes.length > 0"
          :title="g.routes.length ? 'Delete its static routes first' : undefined" :aria-label="`Delete the private gateway on ${g.network.name}`"
          @click="confirming = { title: `Delete the private gateway on ${g.network.name}?`, description: 'The VPC can no longer reach that network.', confirm: 'Delete gateway', go: () => privateGatewayApi.remove(org, g.id), done: 'Deleting the private gateway.' }">
          <Trash2 class="size-4" aria-hidden="true" /></Button>
      </header>
      <div class="flex flex-col gap-3 p-4">
        <p class="text-sm font-semibold">Static routes</p>
        <p v-if="!g.routes.length" class="text-sm text-muted-foreground">None: add a range to send it through this gateway.</p>
        <ul v-else class="flex flex-wrap gap-2">
          <li v-for="r in g.routes" :key="r.id" class="inline-flex items-center gap-2 rounded-full border bg-card px-3 py-1 text-[13px]" :title="r.failure_message ?? undefined">
            <span class="font-mono">{{ r.cidr }}</span><StatusBadge :status="r.status" :busy="r.busy" />
            <button v-if="canManage && r.status === 'active'" type="button" class="rounded-full p-0.5 text-destructive hover:bg-destructive/10" :aria-label="`Delete the route to ${r.cidr}`"
              @click="confirming = { title: `Delete the route to ${r.cidr}?`, description: 'Traffic for it stops going through this gateway.', confirm: 'Delete route', go: () => privateGatewayApi.removeRoute(org, r.id), done: 'Deleting the route.' }">
              <Trash2 class="size-3.5" aria-hidden="true" /></button>
          </li>
        </ul>
        <form v-if="canManage && g.status === 'ready'" class="flex flex-wrap items-start gap-2" @submit.prevent="addRoute(g)">
          <div class="flex flex-col gap-1">
            <Input v-model="routeInput[g.id]" class="h-9 w-56 font-mono" placeholder="192.168.50.0/24" :aria-label="`Range to route through ${g.ip_address}`" :aria-invalid="!!routeError[g.id]" />
            <p v-if="routeError[g.id]" class="text-[12.5px] text-destructive">{{ routeError[g.id] }}</p>
          </div>
          <Button type="submit" size="sm" variant="outline" class="bg-card shadow-none" :disabled="!(routeInput[g.id] ?? '').trim()">Add route</Button>
        </form>
      </div>
    </article>

    <Dialog v-model:open="creating">
      <DialogContent class="sm:max-w-lg">
        <DialogHeader><DialogTitle>Add a private gateway to {{ vpc.name }}</DialogTitle>
          <DialogDescription>The VPC gets an address on the network you pick; static routes then send ranges through its router.</DialogDescription></DialogHeader>
        <form class="flex min-w-0 flex-col gap-4" @submit.prevent="create">
          <p v-if="failure" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ failure }}</p>
          <FormField id="pg-network" label="Network" :error="errors.network_id">
            <Select v-model="form.network"><SelectTrigger id="pg-network" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a network" /></SelectTrigger>
              <SelectContent :empty="`No L2 or isolated networks in ${vpc.region.name}.`">
                <SelectItem v-for="n in linkable" :key="n.id" :value="n.id"><span class="font-mono">{{ n.name }}</span> <span class="text-muted-foreground">· {{ n.kind === 'l2' ? 'L2' : n.cidr }}</span></SelectItem>
              </SelectContent></Select>
          </FormField>
          <div class="grid gap-4 sm:grid-cols-3">
            <FormField id="pg-ip" label="VPC's address" :error="errors.ip_address"><Input id="pg-ip" v-model="form.ip" class="h-10 font-mono" placeholder="172.20.0.10" /></FormField>
            <FormField id="pg-gateway" label="Gateway" :error="errors.gateway"><Input id="pg-gateway" v-model="form.gateway" class="h-10 font-mono" placeholder="172.20.0.1" /></FormField>
            <FormField id="pg-netmask" label="Netmask" :error="errors.netmask"><Input id="pg-netmask" v-model="form.netmask" class="h-10 font-mono" /></FormField>
          </div>
          <FormField id="pg-acl" label="ACL list" :error="errors.acl_list_id">
            <Select v-model="form.acl"><SelectTrigger id="pg-acl" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="l in (lists ?? []).filter((x) => x.id === 'default_allow' || (!x.built_in && x.status === 'ready'))" :key="l.id" :value="l.id"><span class="font-mono">{{ l.name }}</span></SelectItem></SelectContent></Select>
          </FormField>
          <label class="flex items-center gap-2 text-sm"><Checkbox :model-value="form.sourceNat" @update:model-value="(v) => (form.sourceNat = v === true)" />Source NAT: the other side sees the VPC as this one address</label>
          <ChargeRows :rows="[{ label: 'Price', value: 'No charge', strong: true }]" />
          <DialogFooter>
            <Button type="button" variant="outline" @click="creating = false">Cancel</Button>
            <Button type="submit" :disabled="saving || !form.network || !form.ip || !form.gateway || !form.netmask">{{ saving ? 'Adding…' : 'Add private gateway' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="confirming !== null" :title="confirming?.title ?? ''" :description="confirming?.description ?? ''" :confirm="confirming?.confirm ?? ''" destructive
      @update:open="(o: boolean) => { if (!o) confirming = null }" @confirmed="confirming && run(confirming)" />
  </section>
</template>
