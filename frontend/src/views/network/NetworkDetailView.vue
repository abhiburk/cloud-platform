<script setup lang="ts">
import { dateText, dateTimeShort, dateTimeText } from '@/lib/dates'
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Copy, FolderInput, Network as NetworkIcon } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import ChangeBillingDialog from '@/components/billing/ChangeBillingDialog.vue'
import MoveToProjectDialog from '@/components/projects/MoveToProjectDialog.vue'
import CountryFlag from '@/components/catalog/CountryFlag.vue'
import SpendSoFar from '@/components/billing/SpendSoFar.vue'
import NetworkActions from '@/components/compute/NetworkActions.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import NetworkAclPanel from '@/components/network/NetworkAclPanel.vue'
import NetworkPublicIps from '@/components/network/NetworkPublicIps.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import { billingApi } from '@/lib/billing'
import { computeApi, cycleLabel, paidMonthlyLabel, networkApi, serviceLabel, type BillingCycle } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** One network: its addresses, what it includes, its price, and the machines on it. Polls while it changes. */
const auth = useAuth()
const route = useRoute()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.network))
const { data: network, error } = useQuery({
  queryKey: computed(() => ['network', org.value, id.value]),
  queryFn: () => networkApi.network(org.value, id.value),
  refetchInterval: (q) => (q.state.data?.busy || q.state.data?.machines?.some((m) => m.busy) ? 3000 : false),
})
type Tab = 'overview' | 'machines' | 'public-ips' | 'acl'
const tab = ref<Tab>('overview')
const tabs = computed(() => [['overview', 'Overview', ''], ['machines', 'Machines', String(network.value?.machine_count ?? 0)],
  ...(network.value?.kind === 'isolated' ? [['public-ips', 'Public IPs', '']] : []), ...(network.value?.kind === 'vpc_tier' ? [['acl', 'Network ACL', '']] : [])] as [Tab, string, string][])

// Change billing: the network type's prices, CloudBill's rules for paying monthly, and its year if it is paid monthly.
const queries = useQueryClient()
const billingOpen = ref(false)
const canChangeBilling = computed(() => auth.can('resources.manage') && ['allocated', 'implemented'].includes(network.value?.status ?? ''))
const billingBusy = ref(false)
const billingError = ref('')
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', org.value]), queryFn: () => computeApi.catalog(org.value), enabled: computed(() => billingOpen.value || canChangeBilling.value), staleTime: 5 * 60 * 1000 })
const offering = computed(() => catalog.value?.network_offerings.find((o) => o.id === network.value?.offering.id))
const { data: terms } = useQuery({ queryKey: computed(() => ['billing-terms', org.value]), queryFn: () => billingApi.terms(org.value),
  enabled: computed(() => !!network.value?.paid_monthly && auth.can('billing.view')) })
const commitment = computed(() => terms.value?.find((t) => t.key === `network:${id.value}`)?.commitment ?? null)
const billingLabel = computed(() => (network.value?.paid_monthly ? paidMonthlyLabel(network.value.billing_cycle) : cycleLabel(network.value?.billing_cycle ?? 'hourly')))
async function changeBilling(cycle: BillingCycle, paid: boolean, timing: 'now' | 'term_end'): Promise<void> {
  billingBusy.value = true
  billingError.value = ''
  try {
    queries.setQueryData(['network', org.value, id.value], { ...network.value, ...(await networkApi.changeBilling(org.value, id.value, cycle, timing, paid)) })
    queries.invalidateQueries({ queryKey: ['networks', org.value] })
    queries.invalidateQueries({ queryKey: ['billing-terms', org.value] })
    billingOpen.value = false
    toast.success(timing === 'term_end' ? 'Changes when its term ends' : 'Billing changed')
  } catch (e) {
    billingError.value = fieldErrors(e)?.billing_cycle ?? fieldErrors(e)?.paid_monthly ?? errorMessage(e)
  } finally {
    billingBusy.value = false
  }
}
// Move it, with its machines and their disks, to another project.
const moveOpen = ref(false)
const moving = ref(false)
const moveError = ref('')
async function move(projectId: string): Promise<void> {
  moving.value = true
  moveError.value = ''
  try {
    const moved = await networkApi.move(org.value, id.value, projectId)
    queries.setQueryData(['network', org.value, id.value], { ...network.value, ...moved })
    for (const key of ['networks', 'machines', 'volumes', 'projects']) queries.invalidateQueries({ queryKey: [key, org.value] })
    moveOpen.value = false
    toast.success(`Moved to ${moved.project.name}`, { description: 'Its machines and their disks went with it.' })
  } catch (e) {
    moveError.value = fieldErrors(e)?.project_id ?? errorMessage(e)
  } finally {
    moving.value = false
  }
}
async function keepBilling(): Promise<void> {
  try {
    queries.setQueryData(['network', org.value, id.value], { ...network.value, ...(await networkApi.cancelBillingSwitch(org.value, id.value)) })
    toast.success('It keeps its billing')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const when = dateTimeShort
async function copy(text: string): Promise<void> {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!network" class="h-64 rounded-[22px]" />

    <template v-else>
      <section class="flex flex-wrap items-center gap-4 rounded-[22px] border bg-card p-6">
        <span class="flex size-14 shrink-0 items-center justify-center rounded-2xl bg-secondary text-primary"><NetworkIcon class="size-7" aria-hidden="true" /></span>
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-3"><h1 class="truncate font-mono text-2xl font-bold">{{ network.name }}</h1><StatusBadge :status="network.status" :busy="network.busy" /></div>
          <p class="mt-1 text-sm text-muted-foreground">{{ network.offering.name }} · <CountryFlag :code="network.region.country_code" size="sm" class="mr-1 inline-block align-[-1px]" />{{ network.region.name }} · {{ network.cidr }}{{ network.status === 'implemented' ? ' · router running' : '' }}</p>
        </div>
        <div v-if="auth.can('resources.manage')" class="flex flex-wrap gap-2">
          <Button v-if="canChangeBilling" variant="outline" class="bg-card shadow-none" @click="moveError = ''; moveOpen = true"><FolderInput class="size-4" aria-hidden="true" />Move to project</Button>
          <NetworkActions :org="org" :network="network" variant="button" />
        </div>
      </section>

      <div role="tablist" aria-label="Network sections" class="flex flex-wrap gap-1 border-b">
        <button v-for="t in tabs" :key="t[0]" type="button" role="tab" :aria-selected="tab === t[0]"
          class="border-b-2 px-3.5 py-3 text-sm font-semibold" :class="tab === t[0] ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground'" @click="tab = t[0]">
          {{ t[1] }} <span v-if="t[2]" class="font-mono text-[12px] text-muted-foreground">{{ t[2] }}</span>
        </button>
      </div>

      <div v-if="tab === 'overview'" class="grid gap-4 lg:grid-cols-3">
        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Addresses" hint="The private range and how it reaches the internet." />
          <dl class="grid grid-cols-[110px_1fr] gap-x-3 gap-y-2 text-sm">
            <dt class="text-muted-foreground">Range</dt><dd class="font-mono">{{ network.cidr }}</dd>
            <dt class="text-muted-foreground">Gateway</dt><dd class="font-mono">{{ network.gateway }} <span class="font-sans text-[12px] text-muted-foreground">router</span></dd>
            <dt class="text-muted-foreground">DNS</dt><dd class="font-mono">{{ network.dns }}</dd>
            <dt class="text-muted-foreground">Outbound</dt>
            <dd><template v-if="network.source_nat_ip"><span class="font-mono">{{ network.source_nat_ip }}</span> <button type="button" class="align-middle text-muted-foreground hover:text-foreground" aria-label="Copy outbound address" @click="copy(network.source_nat_ip)"><Copy class="inline size-3.5" aria-hidden="true" /></button></template>
              <span v-else class="text-muted-foreground">assigned with the first machine</span></dd>
          </dl>
        </section>
        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader :title="network.offering.name" hint="What the network's router does." />
          <ul class="flex flex-wrap gap-2 text-[13px]"><li v-for="s in network.offering.services" :key="s" class="rounded-full bg-muted px-2.5 py-1">{{ serviceLabel[s] ?? s }}</li></ul>
          <p class="text-[13px] text-muted-foreground">Outbound traffic: <strong class="text-foreground">{{ network.offering.egress_default_allow ? 'allowed' : 'blocked by default' }}</strong>. Inbound: <strong class="text-foreground">blocked</strong> unless a firewall rule on a public IP allows it (public IPs come next).</p>
        </section>
        <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
          <SectionHeader title="Billing" hint="CloudBill's price for your account, before tax.">
            <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">{{ billingLabel }}</span>
          </SectionHeader>
          <p v-if="network.price"><span class="font-mono text-2xl font-bold">{{ formatMoney(network.price.amount.amount, network.price.amount.currency) }}</span><span class="text-muted-foreground">/{{ network.price.unit }}</span></p>
          <p v-if="network.price?.monthly && network.billing_cycle === 'hourly'" class="text-[13px] text-muted-foreground">≈ {{ formatMoney(network.price.monthly.amount, network.price.monthly.currency) }} for a month. Includes the router and its outbound address.</p>
          <p class="text-[13px] text-muted-foreground">
            <template v-if="network.implemented_at">Billed since {{ when(network.implemented_at) }}, until you delete it.</template>
            <template v-else-if="network.status === 'allocated'">Not billed yet: billing starts with its first machine.</template>
            <template v-else>No longer billed.</template>
          </p>
          <p v-if="commitment" class="text-[13px] text-muted-foreground">Month {{ Math.max(1, commitment.installments.invoiced) }} of {{ commitment.installments.count }}<template v-if="commitment.term">, until {{ dateText(commitment.term.end) }}</template>.</p>
          <p v-if="network.billing_switch" class="flex flex-wrap items-center gap-2 rounded-xl bg-warning px-3 py-2 text-[13px] text-warning-foreground">
            {{ network.billing_switch.paid_monthly ? paidMonthlyLabel(network.billing_switch.to) : cycleLabel(network.billing_switch.to) }} when this term ends{{ network.billing_switch.at ? ` (${dateTimeText(network.billing_switch.at)})` : '' }}.
            <button v-if="canChangeBilling" type="button" class="font-semibold underline" @click="keepBilling">Keep current billing</button>
          </p>
          <SpendSoFar kind="network" :id="network.id" />
          <Button v-if="canChangeBilling" variant="outline" class="h-9 self-start" @click="billingError = ''; billingOpen = true">Change billing</Button>
        </section>
      </div>

      <NetworkAclPanel v-else-if="tab === 'acl'" :org="org" :network-id="network.id" :can-manage="auth.can('resources.manage')" />
      <NetworkPublicIps v-else-if="tab === 'public-ips'" :org="org" :network="network" :can-manage="auth.can('resources.manage')" />
      <section v-else class="flex flex-col gap-2 rounded-[22px] border bg-card p-6">
        <SectionHeader title="Machines on this network" :hint="`Each has a private address from ${network.cidr}.`">
          <Button v-if="auth.can('resources.manage') && network.status !== 'deleting' && network.status !== 'deleted'" as-child variant="outline" size="sm">
            <RouterLink :to="{ name: 'virtual-machines.create', query: { network: network.id } }">New machine here</RouterLink></Button>
        </SectionHeader>
        <p v-if="!network.machines?.length" class="text-sm text-muted-foreground">No machines yet.</p>
        <ul class="divide-y">
          <li v-for="m in network.machines ?? []" :key="m.id" class="flex flex-wrap items-center gap-3 py-3 text-sm">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-secondary font-mono text-[13px] font-bold text-primary">{{ m.image.slice(0, 2) }}</span>
            <span class="min-w-40 flex-1"><RouterLink :to="{ name: 'virtual-machines.show', params: { virtualMachine: m.id } }" class="block font-mono font-semibold hover:underline">{{ m.name }}</RouterLink><span class="text-[13px] text-muted-foreground">{{ m.size }}</span></span>
            <span class="w-32 font-mono">{{ m.private_ip ?? '—' }}</span>
            <span class="w-36 font-mono text-[13px] text-muted-foreground">{{ m.public_ip ?? 'private only' }}</span>
            <StatusBadge :status="m.status" :busy="m.busy" />
          </li>
        </ul>
      </section>
    </template>
    <MoveToProjectDialog v-if="network" v-model:open="moveOpen" :org="org" :name="network.name" :current-project-id="network.project.id"
      what="Its machines and their disks move with it: a project's machines are on its own networks." :busy="moving" :error="moveError" @move="move" />
    <ChangeBillingDialog v-if="network" v-model:open="billingOpen" :name="network.name" :cycle="network.billing_cycle" :paid-monthly="network.paid_monthly"
      :prices="offering?.prices" :rules="offering?.paid_monthly" :commitment="commitment" :busy="billingBusy" :error="billingError" @change="changeBilling" />
  </div>
</template>
