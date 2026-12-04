<script setup lang="ts">
import DetailHeader from '@/components/layout/DetailHeader.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Boxes, PenLine, Plus, RotateCw, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import ChargeRows from '@/components/billing/ChargeRows.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import VpcAclLists from '@/components/network/VpcAclLists.vue'
import VpcPrivateGateways from '@/components/network/VpcPrivateGateways.vue'
import VpcPublicIps from '@/components/network/VpcPublicIps.vue'
import VpcVpn from '@/components/network/VpcVpn.vue'
import EditNetworkDialog from '@/components/network/EditNetworkDialog.vue'
import RestartNetworkDialog from '@/components/network/RestartNetworkDialog.vue'
import RemoteAccessVpnCard from '@/components/network/RemoteAccessVpnCard.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors, type FieldErrors } from '@/lib/api'
import { usePaymentModel } from '@/lib/billing'
import { aclApi, cycleLabel, monthlyEstimate, nextTierAddress, networkApi, paidMonthlyLabel, rateText, usageChargedText, vpcApi, type ChargeRow, type Vpc, type VpcTier } from '@/lib/compute'
import { dateText, dateTimeText } from '@/lib/dates'
import { useAuth } from '@/stores/auth'
import { startTask } from '@/lib/tasks'

/** One VPC (docs/NETWORKING.md, VPCs): its range, router address and billing, and its tiers (add, delete). */
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.vpc))
const { data: vpc, error, refetch } = useQuery({
  queryKey: computed(() => ['vpc', org.value, id.value]),
  queryFn: () => vpcApi.vpc(org.value, id.value),
  refetchInterval: (q) => (q.state.data?.busy || q.state.data?.tiers.some((t) => t.status === 'deleting') ? 3000 : false),
})
const canManage = computed(() => auth.can('resources.manage'))

// Add a tier: a name and, optionally, its range inside the VPC.
const tierOpen = ref(false)
const tier = ref({ name: '', gateway: '', netmask: '', acl: 'default_allow' })
const tierErrors = ref<FieldErrors>({})
const tierFailure = ref('')
const tierBusy = ref(false)
type Tab = 'tiers' | 'public-ips' | 'acl-lists' | 'private-gateways' | 'vpn'
const tab = ref<Tab>((route.query.tab as Tab) ?? 'tiers')
watch(tab, (t) => router.replace({ query: { ...route.query, tab: t === 'tiers' ? undefined : t } }))
const tabs = computed(() => [['tiers', 'Tiers', String(vpc.value?.tiers.length ?? 0)], ['public-ips', 'Public IP addresses', ''], ['acl-lists', 'Network ACL lists', ''], ['private-gateways', 'Private gateways', ''], ['vpn', 'VPN', '']] as [Tab, string, string][])

// A tier's cost before it is added: free, or its hourly rate while it is in use.
const model = usePaymentModel()
const tierRows = computed((): ChargeRow[] => {
  const p = vpc.value?.tier_price
  if (!vpc.value?.tiers_billed) return [{ label: 'Price', value: 'No charge: tiers come with the VPC', strong: true }]
  return [
    { label: 'Price', value: p ? rateText(p) : 'Not priced yet', strong: true },
    ...(p?.monthly ? [{ label: 'About a month', value: monthlyEstimate(p) ?? '', strong: true }] : []),
    { label: 'Billed', value: 'Hourly, from when it is added until you delete it' },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'Charged', value: usageChargedText(model.value) },
  ]
})
// CloudStack's tier form: gateway, netmask and ACL list; prefilled with the next free /24 and default_allow.
const { data: aclLists } = useQuery({ queryKey: computed(() => ['vpc-acl-lists', org.value, id.value]), queryFn: () => aclApi.lists(org.value, id.value), enabled: tierOpen })
function openTier() {
  const next = vpc.value ? nextTierAddress(vpc.value.cidr, vpc.value.tiers.map((t) => t.cidr)) : null
  tier.value = { name: '', gateway: next?.gateway ?? '', netmask: next?.netmask ?? '255.255.255.0', acl: 'default_allow' }
  tierErrors.value = {}
  tierFailure.value = ''
  tierOpen.value = true
}
async function addTier(): Promise<void> {
  tierBusy.value = true
  tierErrors.value = {}
  tierFailure.value = ''
  try {
    const t = await vpcApi.addTier(org.value, id.value, { name: tier.value.name.trim(), gateway: tier.value.gateway.trim() || null, netmask: tier.value.netmask.trim() || null, acl_list_id: tier.value.acl })
    toast.success(`Tier ${t.name} is ready`, { description: `${t.cidr}: choose it as the network when you create a machine.` })
    tierOpen.value = false
    tier.value = { name: '', gateway: '', netmask: '', acl: 'default_allow' }
    await refetch()
    queries.invalidateQueries({ queryKey: ['networks', org.value] })
  } catch (e) {
    tierErrors.value = fieldErrors(e) ?? {}
    tierFailure.value = Object.keys(tierErrors.value).length ? '' : errorMessage(e)
  } finally {
    tierBusy.value = false
  }
}

const removing = ref<VpcTier | null>(null)
const removeOpen = computed({ get: () => removing.value !== null, set: (v) => { if (!v) removing.value = null } })
async function removeTier(): Promise<void> {
  const t = removing.value
  if (!t) return
  try {
    await networkApi.destroy(org.value, t.id)
    startTask(`Deleting tier ${t.name}`)
    await refetch()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}

const deleteOpen = ref(false)
const editOpen = ref(false)
const restartOpen = ref(false)
const savedVpc = (v: Vpc) => queries.setQueryData(['vpc', org.value, id.value], { ...vpc.value, ...v })
const saveVpc = async (body: { name: string; description: string | null }) => savedVpc(await vpcApi.update(org.value, id.value, body))
const restartVpc = async (cleanup: boolean) => savedVpc(await vpcApi.restart(org.value, id.value, cleanup))
async function deleteVpc(): Promise<void> {
  try {
    await vpcApi.destroy(org.value, id.value)
    startTask(`Deleting VPC ${vpc.value?.name}`)
    queries.invalidateQueries({ queryKey: ['vpcs', org.value] })
    await router.push({ name: 'vpcs.index' })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!vpc" class="h-64 rounded-[22px]" />
    <template v-else>
      <DetailHeader :title="vpc.name" mono>
        <template #icon><Boxes aria-hidden="true" /></template>
        <template #badges><StatusBadge :status="vpc.status" :busy="vpc.busy" /></template>
        <span class="inline-flex flex-wrap items-center gap-1.5">{{ vpc.type.name }} · <CountryFlag :code="vpc.region.country_code" size="sm" />{{ vpc.region.name }} · {{ vpc.project.name }}</span>
        <template v-if="canManage && vpc.status === 'ready'" #actions>
          <Button variant="outline" class="bg-card shadow-none" :disabled="vpc.busy" @click="editOpen = true"><PenLine class="size-4" aria-hidden="true" />Edit</Button>
          <Button variant="outline" class="bg-card shadow-none" :disabled="vpc.busy" @click="restartOpen = true"><RotateCw class="size-4" aria-hidden="true" />Restart</Button>
          <Button variant="danger-outline" @click="deleteOpen = true"><Trash2 class="size-4" aria-hidden="true" />Delete VPC</Button>
        </template>
      </DetailHeader>
      <Alert v-if="vpc.status === 'failed'" variant="destructive"><AlertDescription>The VPC could not be created: {{ vpc.failure_message ?? 'the cloud reported an error.' }}</AlertDescription></Alert>
      <Alert v-else-if="vpc.status === 'creating'"><AlertDescription>The VPC and its router are being created. Add tiers once it is ready.</AlertDescription></Alert>

      <section class="grid grid-cols-2 gap-4 rounded-[22px] border bg-card p-5 sm:p-6 lg:grid-cols-4">
        <div><p class="text-[13px] text-muted-foreground">Range</p><p class="font-mono text-lg font-semibold">{{ vpc.cidr }}</p></div>
        <div><p class="text-[13px] text-muted-foreground">Outbound address</p><p class="font-mono text-lg font-semibold">{{ vpc.source_nat_ip ?? '—' }}</p></div>
        <div><p class="text-[13px] text-muted-foreground">Billing</p><p class="text-lg font-semibold">{{ vpc.paid_monthly ? paidMonthlyLabel(vpc.billing_cycle) : cycleLabel(vpc.billing_cycle) }}</p></div>
        <div><p class="text-[13px] text-muted-foreground">Created</p><p class="text-lg font-semibold" :title="dateTimeText(vpc.created_at)">{{ dateText(vpc.created_at) }}</p></div>
      </section>

      <!-- Sections as CloudStack's VPC page: tiers, public IPs, and the VPC's network features. -->
      <SectionTabs v-model="tab" :options="tabs.map((t) => ({ value: t[0], label: t[1], count: t[2] }))" label="VPC sections" />

      <VpcPublicIps v-if="tab === 'public-ips'" :org="org" :vpc="vpc" :can-manage="canManage" />
      <VpcAclLists v-if="tab === 'acl-lists'" :org="org" :vpc="vpc" :can-manage="canManage" />
      <VpcPrivateGateways v-if="tab === 'private-gateways'" :org="org" :vpc="vpc" :can-manage="canManage" />
      <template v-if="tab === 'vpn'">
        <RemoteAccessVpnCard :org="org" kind="vpcs" :id="vpc.id" :name="vpc.name" :can-manage="canManage" />
        <VpcVpn :org="org" :vpc="vpc" :can-manage="canManage" />
      </template>

      <section v-if="tab === 'tiers'" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
        <div class="flex flex-wrap items-center gap-3">
          <div class="min-w-0 flex-1"><h2 class="text-[17px] font-bold">Tiers</h2><p class="text-[13px] text-muted-foreground">Networks inside the VPC. Choose a tier as the network when you create a machine.</p></div>
          <Button v-if="canManage" size="sm" variant="outline" class="bg-card shadow-none" :disabled="vpc.status !== 'ready'" @click="openTier"><Plus class="size-4" aria-hidden="true" />Add tier</Button>
        </div>
        <p v-if="!vpc.tiers.length" class="rounded-2xl bg-muted p-4 text-sm text-muted-foreground">No tiers yet. Add one for each part of your application, like web, app and db.</p>
        <div v-else class="table-bleed">
          <table class="list-table min-w-[640px]">
            <thead><tr><th>Tier</th><th>Range</th><th>Gateway</th><th>Machines</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="t in vpc.tiers" :key="t.id">
                <td><RouterLink :to="{ name: 'networks.show', params: { network: t.id } }" class="font-mono font-semibold hover:underline">{{ t.name }}</RouterLink><span v-if="t.billed" class="sub">billed per hour</span></td>
                <td class="font-mono">{{ t.cidr }}</td>
                <td class="font-mono">{{ t.gateway }}</td>
                <td class="font-mono">{{ t.machine_count }}</td>
                <td><StatusBadge :status="t.status" :busy="t.status === 'deleting'" /></td>
                <td class="w-12 text-right"><Button variant="danger-ghost" size="icon-sm" v-if="canManage && t.status !== 'deleting'" :aria-label="`Delete tier ${t.name}`" @click="removing = t"><Trash2 class="size-4" aria-hidden="true" /></Button></td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <Dialog v-model:open="tierOpen">
        <DialogContent class="sm:max-w-md">
          <DialogHeader><DialogTitle>Add a tier to {{ vpc.name }}</DialogTitle><DialogDescription>A network inside {{ vpc.cidr }} for machines.</DialogDescription></DialogHeader>
          <Alert v-if="tierFailure" variant="destructive"><AlertDescription>{{ tierFailure }}</AlertDescription></Alert>
          <FormField id="tier-name" label="Name" :error="tierErrors.name" hint="Lowercase letters, numbers and hyphens.">
            <Input id="tier-name" v-model="tier.name" class="h-10 font-mono" placeholder="web" autocomplete="off" spellcheck="false" />
          </FormField>
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField id="tier-gateway" label="Gateway" :error="tierErrors.gateway ?? tierErrors.cidr"><Input id="tier-gateway" v-model="tier.gateway" class="h-10 font-mono" placeholder="10.10.1.1" spellcheck="false" /></FormField>
            <FormField id="tier-netmask" label="Netmask" :error="tierErrors.netmask"><Input id="tier-netmask" v-model="tier.netmask" class="h-10 font-mono" placeholder="255.255.255.0" spellcheck="false" /></FormField>
          </div>
          <FormField id="tier-acl" label="ACL list" :error="tierErrors.acl_list_id">
            <Select v-model="tier.acl"><SelectTrigger id="tier-acl" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="l in (aclLists ?? []).filter((x) => x.built_in || x.status === 'ready')" :key="l.id" :value="l.id"><span class="font-mono">{{ l.name }}</span><span v-if="l.description" class="text-muted-foreground"> · {{ l.description }}</span></SelectItem></SelectContent></Select>
          </FormField>
          <ChargeRows :rows="tierRows" />
          <DialogFooter>
            <Button variant="outline" @click="tierOpen = false">Cancel</Button>
            <Button :disabled="tierBusy || !tier.name.trim()" @click="addTier">{{ tierBusy ? 'Adding…' : 'Add tier' }}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <ConfirmDialog v-model:open="removeOpen" :title="`Delete tier ${removing?.name}?`" description="Machines must be destroyed first. The tier's range becomes free again." confirm="Delete tier" destructive @confirmed="removeTier" />
      <ConfirmDialog v-model:open="deleteOpen" :title="`Delete ${vpc.name}?`" :description="`Its router and outbound address go with it and its charges stop. Delete its tiers first.`" confirm="Delete VPC" destructive @confirmed="deleteVpc" />
    </template>
    <EditNetworkDialog v-if="vpc" v-model:open="editOpen" what="VPC" :name="vpc.name" :description="vpc.description" :cidr="vpc.cidr" :save="saveVpc" />
    <RestartNetworkDialog v-if="vpc" v-model:open="restartOpen" what="VPC" :name="vpc.name" :restart="restartVpc" />
  </div>
</template>
