<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { ShieldCheck } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { aclApi } from '@/lib/compute'
import { useAuth } from '@/stores/auth'

/** Every network ACL list of the organization's VPCs (CloudStack's Network → Network ACL lists); each is managed on its VPC. */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { data: lists, error } = useQuery({ queryKey: computed(() => ['acl-lists', org.value]), queryFn: () => aclApi.all(org.value), refetchInterval: (q) => (q.state.data?.some((l) => l.busy) ? 3000 : false) })
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Network ACL lists" description="Rules for what may enter and leave VPC tiers. Lists belong to a VPC; built-in default_allow and default_deny are always there." />
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!lists" class="h-40 rounded-[22px]" />
    <section v-else-if="!lists.length" class="flex flex-col items-center gap-3 rounded-[22px] border bg-card p-10 text-center">
      <span class="flex size-12 items-center justify-center rounded-2xl bg-secondary text-primary"><ShieldCheck class="size-6" aria-hidden="true" /></span>
      <h2 class="text-lg font-bold">No ACL lists yet</h2>
      <p class="max-w-md text-sm text-muted-foreground">Create one from a VPC's Network ACL lists tab, or add a rule on a tier's Network ACL tab.</p>
      <Button variant="outline" class="bg-card shadow-none" as-child><RouterLink :to="{ name: 'vpcs.index' }">Go to VPCs</RouterLink></Button>
    </section>
    <section v-else class="overflow-x-auto rounded-[22px] border bg-card">
      <table class="list-table min-w-[780px]">
        <thead><tr><th>Name</th><th>VPC</th><th>Rules</th><th>Used by</th><th>Status</th><th><span class="sr-only">Manage</span></th></tr></thead>
        <tbody>
          <tr v-for="l in lists" :key="l.id">
            <td><span class="font-mono font-semibold">{{ l.name }}</span><span v-if="l.description" class="sub">{{ l.description }}</span></td>
            <td><RouterLink :to="{ name: 'vpcs.show', params: { vpc: l.vpc.id } }" class="font-mono hover:underline">{{ l.vpc.name }}</RouterLink></td>
            <td class="tabular-nums">{{ l.rules.length }}</td>
            <td class="font-mono text-[13px]">{{ l.tiers.length ? l.tiers.map((t) => t.name).join(', ') : '—' }}</td>
            <td :title="l.failure_message ?? undefined"><StatusBadge :status="l.status" :busy="l.busy" /></td>
            <td class="text-right"><Button size="sm" variant="outline" class="bg-card shadow-none" as-child><RouterLink :to="{ name: 'vpcs.show', params: { vpc: l.vpc.id }, query: { tab: 'acl-lists' } }">Manage</RouterLink></Button></td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>
