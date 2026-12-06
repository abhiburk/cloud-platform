<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import { useSpend } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/** Dashboard: spend since the last invoice and the resources costing most (CloudBill's estimate, before tax). */
const auth = useAuth()
const { data: spend } = useSpend(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const top = computed(() => (spend.value?.resources ?? []).filter((r) => r.kind !== 'other').slice(0, 5))
const link = (r: { kind: string; id: string }) =>
  r.kind === 'machine' ? { name: 'virtual-machines.show', params: { virtualMachine: r.id } } : r.kind === 'kubernetes' ? { name: 'kubernetes.show', params: { cluster: r.id, tab: 'billing' } } : r.kind === 'autoscale' ? { name: 'autoscale.show', params: { group: r.id, tab: 'billing' } } : r.kind === 'bucket' ? { name: 'buckets.show', params: { bucket: r.id, tab: 'billing' } } : r.kind === 'network' ? { name: 'networks.show', params: { network: r.id } } : { name: 'volumes.index' }
</script>

<template>
  <section v-if="spend" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Spend since your last invoice" hint="Before tax, updated hourly. The invoice is the final amount.">
      <RouterLink :to="{ name: 'billing' }" class="text-[13px] font-semibold text-primary hover:underline">Billing</RouterLink>
    </SectionHeader>
    <p class="font-mono text-3xl font-bold">{{ formatMoney(spend.total.amount, spend.total.currency) }}</p>
    <ul v-if="top.length" class="divide-y text-sm">
      <li v-for="r in top" :key="`${r.kind}:${r.id}`" class="flex items-center gap-3 py-2">
        <span class="w-20 text-[12px] text-muted-foreground capitalize">{{ r.kind }}</span>
        <RouterLink :to="link(r)" class="min-w-0 flex-1 truncate font-mono hover:underline">{{ r.name ?? r.id }}</RouterLink>
        <span class="font-mono">{{ formatMoney(r.amount.amount, r.amount.currency) }}</span>
      </li>
    </ul>
    <p v-else class="text-sm text-muted-foreground">Nothing yet.</p>
  </section>
</template>
