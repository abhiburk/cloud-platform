<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import PageHeader from '@/components/layout/PageHeader.vue'
import RequestLimitDialog from '@/components/quotas/RequestLimitDialog.vue'
import { Button } from '@/components/ui/button'
import { errorMessage } from '@/lib/api'
import { dateTimeText } from '@/lib/dates'
import { quotaAmount, quotaShare, quotasApi, quotaTone, useQuotas, type QuotaRequest, type QuotaResource } from '@/lib/quotas'
import { useAuth } from '@/stores/auth'

/**
 * What the organization can have at once, and how much of it is in use (docs/QUOTAS.md): every resource with a bar,
 * regions with limits of their own under it, and the way to ask for more (owner and admins). Requests below.
 */
const auth = useAuth()
const org = computed(() => auth.organization?.id)
const queries = useQueryClient()
const { data, isLoading } = useQuotas(org)
const canAsk = computed(() => auth.can('organization.update'))
const groups = computed(() => {
  const by = new Map<string, QuotaResource[]>()
  for (const r of data.value?.resources ?? []) by.set(r.group, [...(by.get(r.group) ?? []), r])
  return [...by.entries()]
})
const label = (key: string) => data.value?.resources.find((r) => r.key === key)?.label ?? key
const unitOf = (key: string) => data.value?.resources.find((r) => r.key === key)?.unit ?? 'count'
const regionName = (id: string | null) => (id ? data.value?.resources.flatMap((r) => r.regions).find((g) => g.region_id === id)?.region ?? 'a region' : null)
const statusText: Record<QuotaRequest['status'], string> = { pending: 'Waiting', approved: 'Approved', declined: 'Declined', withdrawn: 'Withdrawn' }
const statusClass: Record<QuotaRequest['status'], string> = { pending: 'bg-warning text-warning-foreground', approved: 'bg-success text-success-foreground', declined: 'bg-destructive/10 text-destructive', withdrawn: 'bg-muted text-muted-foreground' }

const asking = ref<QuotaResource | null>(null)
const dialog = ref(false)
const ask = (r: QuotaResource) => { asking.value = r; dialog.value = true }
const refresh = () => queries.invalidateQueries({ queryKey: ['quotas', org.value] })
function requested(): void {
  toast.success('Request sent', { description: 'We will let you know when it is decided.' })
  refresh()
}
async function withdraw(r: QuotaRequest): Promise<void> {
  try {
    await quotasApi.withdraw(org.value!, r.id)
    refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader title="Limits">
      <template #description>What {{ auth.organization?.name }} can have at once<template v-if="data">, on the <span class="font-semibold text-foreground">{{ data.tier.name }}</span> limits</template>. Removing something frees room at once; nothing running is ever stopped by a limit.</template>
    </PageHeader>

    <p v-if="isLoading" class="text-sm text-muted-foreground">Loading…</p>
    <section v-for="[group, resources] in groups" :key="group" class="rounded-[22px] border bg-card">
      <h2 class="border-b px-6 py-4 text-[17px] font-bold">{{ group }}</h2>
      <ul class="divide-y">
        <li v-for="r in resources" :key="r.key" class="flex flex-col gap-2 px-6 py-4 sm:flex-row sm:items-center sm:gap-6">
          <div class="min-w-0 sm:w-56">
            <p class="font-semibold">{{ r.label }}</p>
            <p class="text-[13px] text-muted-foreground">
              <template v-if="r.limit === null">No limit</template>
              <template v-else>{{ quotaAmount(r.used, r.unit) }} of {{ quotaAmount(r.limit, r.unit) }}<template v-if="r.source === 'override'"> · set for you</template></template>
            </p>
          </div>
          <div class="flex min-w-0 flex-1 flex-col gap-1.5">
            <div v-if="r.limit !== null" class="h-2 overflow-hidden rounded-full bg-muted" role="meter" :aria-valuenow="r.used" aria-valuemin="0" :aria-valuemax="r.limit" :aria-label="`${r.label} in use`">
              <div class="h-full rounded-full" :class="quotaTone(quotaShare(r.used, r.limit))" :style="{ width: `${quotaShare(r.used, r.limit)}%` }" />
            </div>
            <p v-for="g in r.regions" :key="g.region_id" class="text-[13px] text-muted-foreground">
              {{ g.region }}: {{ quotaAmount(g.used, r.unit) }} of {{ quotaAmount(g.limit, r.unit) }}
            </p>
          </div>
          <Button v-if="canAsk" variant="outline" size="sm" class="self-start sm:self-center" @click="ask(r)">Ask for more</Button>
        </li>
      </ul>
    </section>

    <section v-if="data?.requests.length" class="rounded-[22px] border bg-card">
      <h2 class="border-b px-6 py-4 text-[17px] font-bold">Your requests</h2>
      <ul class="divide-y">
        <li v-for="q in data.requests" :key="q.id" class="flex flex-col gap-1 px-6 py-4 sm:flex-row sm:items-start sm:gap-6">
          <div class="min-w-0 flex-1">
            <p class="font-semibold">{{ label(q.resource) }}<template v-if="regionName(q.region_id)"> in {{ regionName(q.region_id) }}</template>:
              {{ q.current_limit === null ? 'no limit' : quotaAmount(q.current_limit, unitOf(q.resource)) }} → {{ quotaAmount(q.requested_limit, unitOf(q.resource)) }}</p>
            <p class="text-[13px] text-muted-foreground">{{ q.reason }}</p>
            <p v-if="q.decision_note" class="mt-1 text-[13px]">Our answer: {{ q.decision_note }}</p>
          </div>
          <div class="flex shrink-0 items-center gap-3 sm:flex-col sm:items-end sm:gap-1.5">
            <span class="rounded-full px-2.5 py-0.5 text-[12px] font-semibold" :class="statusClass[q.status]">{{ statusText[q.status] }}</span>
            <span class="text-[12.5px] text-muted-foreground">{{ dateTimeText(q.decided_at ?? q.created_at) }}</span>
            <Button v-if="q.status === 'pending' && canAsk" variant="ghost" size="sm" @click="withdraw(q)">Withdraw</Button>
          </div>
        </li>
      </ul>
    </section>

    <RequestLimitDialog v-if="org" v-model:open="dialog" :org="org" :resource="asking" @requested="requested" />
  </div>
</template>
