<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Copy, Network as NetworkIcon } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import SpendSoFar from '@/components/billing/SpendSoFar.vue'
import NetworkActions from '@/components/compute/NetworkActions.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { cycleLabel, networkApi, serviceLabel } from '@/lib/compute'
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
const tab = ref<'overview' | 'machines'>('overview')
const when = (iso: string) => new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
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
          <p class="mt-1 text-sm text-muted-foreground">{{ network.offering.name }} · {{ network.region.name }} · {{ network.cidr }}{{ network.status === 'implemented' ? ' · router running' : '' }}</p>
        </div>
        <NetworkActions v-if="auth.can('resources.manage')" :org="org" :network="network" variant="button" />
      </section>

      <div role="tablist" aria-label="Network sections" class="flex flex-wrap gap-1 border-b">
        <button v-for="t in ([['overview', 'Overview', ''], ['machines', 'Machines', String(network.machine_count ?? 0)]] as const)" :key="t[0]" type="button" role="tab" :aria-selected="tab === t[0]"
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
            <span class="rounded-full bg-secondary px-3 py-1.5 text-[13px] font-semibold text-secondary-foreground">{{ cycleLabel[network.billing_cycle] }}</span>
          </SectionHeader>
          <p v-if="network.price"><span class="font-mono text-2xl font-bold">{{ formatMoney(network.price.amount.amount, network.price.amount.currency) }}</span><span class="text-muted-foreground">/{{ network.price.unit }}</span></p>
          <p v-if="network.price?.monthly && network.billing_cycle === 'hourly'" class="text-[13px] text-muted-foreground">≈ {{ formatMoney(network.price.monthly.amount, network.price.monthly.currency) }} for a month. Includes the router and its outbound address.</p>
          <p class="text-[13px] text-muted-foreground">
            <template v-if="network.implemented_at">Billed since {{ when(network.implemented_at) }}, until you delete it.</template>
            <template v-else-if="network.status === 'allocated'">Not billed yet: billing starts with its first machine.</template>
            <template v-else>No longer billed.</template>
          </p>
          <SpendSoFar kind="network" :id="network.id" />
        </section>
      </div>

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
  </div>
</template>
