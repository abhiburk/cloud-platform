<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Globe, Plus } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import AcquireIpDialog from '@/components/network/AcquireIpDialog.vue'
import { Button } from '@/components/ui/button'
import { api } from '@/lib/api'
import { ipKind, type PublicIp, type Vpc } from '@/lib/compute'

/**
 * A VPC's public IP addresses (CloudStack's VPC → Public IP addresses): its source NAT, and IPs acquired for a tier.
 * Inbound traffic to them is decided by the tier's network ACL, not a firewall.
 */
const props = defineProps<{ org: string; vpc: Vpc; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['vpc-public-ips', props.org, props.vpc.id])
const { data: ips } = useQuery({
  queryKey: key,
  queryFn: async () => (await api.get<{ data: PublicIp[] }>(`/api/v1/organizations/${props.org}/vpcs/${props.vpc.id}/public-ips`)).data.data,
  refetchInterval: (q) => (q.state.data?.some((ip) => ip.busy) ? 3000 : false),
})
const tiers = computed(() => props.vpc.tiers.filter((t) => t.status !== 'deleting').map((t) => ({ id: t.id, name: t.name, region: t.cidr })))
const acquireOpen = ref(false)
async function acquired() {
  toast.success('Acquiring a public IP. It is ready in a few seconds.')
  await queryClient.invalidateQueries({ queryKey: key.value })
}
const statusText: Record<PublicIp['status'], string> = { acquiring: 'Acquiring…', ready: 'Ready', releasing: 'Releasing…', released: 'Released', failed: 'Failed' }
</script>

<template>
  <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Public IP addresses" hint="The VPC's outbound address, and IPs you acquire for a tier: forward ports, balance load or point one at a machine. The tier's network ACL decides what gets in.">
      <Button variant="outline" class="bg-card shadow-none" v-if="canManage && vpc.status === 'ready'" size="sm" :disabled="!tiers.length" :title="tiers.length ? undefined : 'Add a tier first'" @click="acquireOpen = true"><Plus class="size-4" aria-hidden="true" />Acquire IP</Button>
    </SectionHeader>
    <p v-if="ips && !ips.length" class="flex items-center gap-2 text-sm text-muted-foreground"><Globe class="size-4" aria-hidden="true" />No public IPs yet.</p>
    <div v-else class="table-bleed">
      <table class="list-table min-w-[640px]">
        <thead><tr><th>Address</th><th>Type</th><th>Tier</th><th>Status</th><th><span class="sr-only">Manage</span></th></tr></thead>
        <tbody>
          <tr v-for="ip in ips ?? []" :key="ip.id">
            <td class="font-mono font-semibold">{{ ip.address ?? '—' }}</td>
            <td><span class="rounded-full bg-muted px-2 py-0.5 text-[12px] font-semibold">{{ ipKind(ip).label }}</span><span class="sub">{{ ip.source_nat ? 'the VPC\'s outbound address' : ipKind(ip).hint }}</span></td>
            <td class="font-mono">{{ ip.source_nat ? '—' : ip.network.name }}</td>
            <td :class="ip.status === 'failed' ? 'text-destructive' : ip.busy ? 'text-muted-foreground' : ''" :title="ip.failure_message ?? undefined">{{ statusText[ip.status] }}</td>
            <td class="text-right"><Button v-if="!ip.source_nat" size="sm" variant="outline" class="bg-card shadow-none" as-child><RouterLink :to="{ name: 'public-ips.show', params: { publicIp: ip.id } }">Manage</RouterLink></Button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <AcquireIpDialog v-model:open="acquireOpen" :org="org" :networks="tiers" network-label="Tier" @acquired="acquired" />
  </section>
</template>
