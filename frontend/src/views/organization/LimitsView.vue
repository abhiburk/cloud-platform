<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { AlertTriangle, OctagonX } from 'lucide-vue-next'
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
 * What the organization can have at once (docs/QUOTAS.md), design "B": what is close to a limit first, then a tile per
 * resource, groups ordered by how full they are; regions with limits of their own under their tile; requests below.
 */
const auth = useAuth()
const org = computed(() => auth.organization?.id)
const queries = useQueryClient()
const { data, isLoading } = useQuotas(org)
const canAsk = computed(() => auth.can('organization.update'))

const share = (r: QuotaResource) => quotaShare(r.used, r.limit)
// Close to a limit (80 % or more, the notices' level), fullest first.
const close = computed(() => (data.value?.resources ?? []).filter((r) => r.limit !== null && share(r) >= 80).sort((a, b) => share(b) - share(a)))
const first = computed(() => close.value[0] ?? null)
const full = computed(() => first.value !== null && share(first.value) >= 100)
const groups = computed(() => {
  const by = new Map<string, QuotaResource[]>()
  for (const r of data.value?.resources ?? []) by.set(r.group, [...(by.get(r.group) ?? []), r])
  const fullest = (rs: QuotaResource[]) => Math.max(...rs.map(share))
  return [...by.entries()].map(([name, rs]) => ({ name, tiles: [...rs].sort((a, b) => share(b) - share(a)) })).sort((a, b) => fullest(b.tiles) - fullest(a.tiles))
})
const left = (r: QuotaResource) => quotaAmount(Math.max(0, (r.limit ?? 0) - r.used), r.unit)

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
      <template #description>{{ auth.organization?.name }}<template v-if="data"> is on the <span class="font-semibold text-foreground">{{ data.tier.name }}</span> limits</template>. Removing something frees room straight away; a limit never stops what is running.</template>
    </PageHeader>

    <p v-if="isLoading" class="text-sm text-muted-foreground">Loading…</p>

    <!-- The fullest resource at 80 % or more, with the others close too. -->
    <section v-if="first" class="flex flex-wrap items-center gap-x-5 gap-y-3 rounded-[22px] border bg-card px-5 py-4"
      :class="full ? 'border-destructive/40' : 'border-warning-foreground/30'">
      <span class="flex size-10 shrink-0 items-center justify-center rounded-full" :class="full ? 'bg-destructive/10 text-destructive' : 'bg-warning text-warning-foreground'">
        <component :is="full ? OctagonX : AlertTriangle" class="size-[18px]" aria-hidden="true" />
      </span>
      <div class="min-w-0 flex-[1_1_320px]">
        <p class="font-semibold">{{ full ? 'At the limit' : 'Close to a limit' }}: {{ first.label }}, {{ quotaAmount(first.used, first.unit) }} of {{ quotaAmount(first.limit ?? 0, first.unit) }}</p>
        <p class="mt-0.5 text-[13px] text-muted-foreground">
          {{ full ? 'Nothing more can be added until something is removed or the limit is raised.' : `${left(first)} left. Ask now if you will need more soon.` }}
          <template v-if="close.length > 1"> Also close: {{ close.slice(1).map((r) => `${r.label} (${quotaAmount(r.used, r.unit)} of ${quotaAmount(r.limit ?? 0, r.unit)})`).join(', ') }}.</template>
        </p>
      </div>
      <Button v-if="canAsk" @click="ask(first)">Ask for more {{ first.label }}</Button>
    </section>

    <div v-for="g in groups" :key="g.name" class="flex flex-col gap-3">
      <h2 class="mt-1 text-[13px] font-semibold tracking-[0.06em] text-muted-foreground uppercase">{{ g.name }}</h2>
      <div class="grid grid-cols-[repeat(auto-fill,minmax(240px,1fr))] gap-3.5">
        <div v-for="r in g.tiles" :key="r.key" class="flex flex-col gap-2.5 rounded-[18px] border bg-card px-5 py-4">
          <span class="text-sm text-muted-foreground">{{ r.label }}<template v-if="r.unit === 'gb'"> (GB)</template></span>
          <span class="font-mono text-[26px] font-semibold">{{ r.used.toLocaleString('en-IN') }}<span v-if="r.limit !== null" class="text-[15px] font-normal text-muted-foreground"> / {{ r.limit.toLocaleString('en-IN') }}</span></span>
          <div v-if="r.limit !== null" class="h-1.5 overflow-hidden rounded-full bg-muted" role="meter" :aria-valuenow="r.used" aria-valuemin="0" :aria-valuemax="r.limit" :aria-label="`${r.label} in use`">
            <div class="h-full rounded-full" :class="quotaTone(share(r))" :style="{ width: `${share(r)}%` }" />
          </div>
          <p v-for="reg in r.regions" :key="reg.region_id" class="text-[12.5px] text-muted-foreground">{{ reg.region }}: {{ quotaAmount(reg.used, r.unit) }} of {{ quotaAmount(reg.limit, r.unit) }}</p>
          <div class="mt-auto flex items-center justify-between gap-2 text-[13px]">
            <span class="text-muted-foreground">{{ r.limit === null ? 'No limit' : `${left(r)} left` }}</span>
            <button v-if="canAsk && r.limit !== null" type="button" class="py-1.5 font-semibold text-primary hover:underline" @click="ask(r)">Ask for more</button>
          </div>
        </div>
      </div>
    </div>

    <section v-if="data?.requests.length" class="rounded-[22px] border bg-card">
      <h2 class="border-b px-5 py-4 text-[15px] font-bold">Requests</h2>
      <ul class="divide-y">
        <li v-for="q in data.requests" :key="q.id" class="flex flex-wrap items-center gap-x-5 gap-y-2 px-5 py-3.5">
          <div class="min-w-0 flex-[1_1_300px] text-sm">
            <span class="font-semibold">{{ label(q.resource) }}<template v-if="regionName(q.region_id)"> in {{ regionName(q.region_id) }}</template>
              {{ q.current_limit === null ? 'no limit' : quotaAmount(q.current_limit, unitOf(q.resource)) }} → {{ quotaAmount(q.requested_limit, unitOf(q.resource)) }}</span>
            · <span class="text-muted-foreground">{{ q.reason }}</span>
            <p v-if="q.decision_note" class="mt-0.5 text-[13px]">Our answer: {{ q.decision_note }}</p>
          </div>
          <span class="rounded-full px-2.5 py-0.5 text-[12px] font-semibold whitespace-nowrap" :class="statusClass[q.status]">
            {{ statusText[q.status] }} {{ q.status === 'pending' ? 'since' : 'on' }} {{ dateTimeText(q.decided_at ?? q.created_at) }}
          </span>
          <Button v-if="q.status === 'pending' && canAsk" variant="ghost" size="sm" @click="withdraw(q)">Withdraw</Button>
        </li>
      </ul>
    </section>

    <RequestLimitDialog v-if="org" v-model:open="dialog" :org="org" :resource="asking" @requested="requested" />
  </div>
</template>
