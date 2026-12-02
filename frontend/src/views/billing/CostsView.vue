<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { FileSpreadsheet } from 'lucide-vue-next'
import { computed, ref } from 'vue'

import BudgetCard from '@/components/billing/BudgetCard.vue'
import PageHeader from '@/components/layout/PageHeader.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage } from '@/lib/api'
import { billingApi, type CostKind, type CostMonth } from '@/lib/billing'
import { formatMoney } from '@/lib/onboarding'
import { useAuth } from '@/stores/auth'

/**
 * Costs: the last 12 months before tax, from invoices and usage statements (never top-ups), by kind (a stacked bar per
 * month) and by project (the month you pick); this month is CloudBill's estimate so far. Colours are the theme's
 * validated series in a fixed order; the table repeats every figure (for screen readers and the low-contrast hues).
 */
const auth = useAuth()
const org = computed(() => auth.organization!.id)
const { data, error } = useQuery({ queryKey: computed(() => ['billing-costs', org.value]), queryFn: () => billingApi.costs(org.value), enabled: computed(() => auth.can('billing.view')) })
const kinds: { key: CostKind; label: string; color: string }[] = [
  { key: 'compute', label: 'Compute', color: 'var(--series-1)' },
  { key: 'storage', label: 'Storage', color: 'var(--series-2)' },
  { key: 'network', label: 'Network', color: 'var(--series-3)' },
  { key: 'licences', label: 'Licences', color: 'var(--series-4)' },
  { key: 'other', label: 'Other', color: 'var(--series-other)' },
]
const money = (amount: string) => formatMoney(amount, data.value?.currency ?? 'INR')
const monthLabel = (m: string, long = false) => new Intl.DateTimeFormat(undefined, { month: long ? 'long' : 'short', year: long ? 'numeric' : undefined, timeZone: 'UTC' }).format(new Date(`${m}-01T00:00:00Z`))
// A round top for the axis, so gridlines fall on readable amounts.
const top = computed(() => {
  const max = Math.max(...(data.value?.months ?? []).map((m) => Number(m.total)), 0)
  if (max <= 0) return 1
  const step = 10 ** Math.floor(Math.log10(max))
  return Math.ceil(max / step) * step
})
const selected = ref<string | null>(null)
const shown = computed<CostMonth | undefined>(() => data.value?.months.find((m) => m.month === selected.value) ?? [...(data.value?.months ?? [])].reverse().find((m) => Number(m.total) > 0) ?? data.value?.months.at(-1))
const hovered = ref<CostMonth | null>(null)
const nonZero = (m: CostMonth) => kinds.filter((k) => Number(m.kinds[k.key]) > 0)

function csv(): void {
  const d = data.value!
  const rows = [['Month', ...kinds.map((k) => k.label), 'Total', 'Currency', 'Estimate']]
  for (const m of d.months) rows.push([m.month, ...kinds.map((k) => m.kinds[k.key]), m.total, d.currency, m.estimate ? 'yes' : 'no'])
  const blob = new Blob([rows.map((r) => r.map((c) => `"${c}"`).join(',')).join('\r\n')], { type: 'text/csv' })
  const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: 'costs.csv' })
  a.click()
  URL.revokeObjectURL(a.href)
}
</script>

<template>
  <div class="flex flex-col gap-5">
    <PageHeader title="Costs" :description="`What ${auth.organization?.name} spent each month before tax, all projects together; the breakdown shows each project's share. This month is an estimate so far.`">
      <template #actions><Button v-if="data" variant="outline" class="h-10 px-3 sm:h-11 sm:px-5" @click="csv"><FileSpreadsheet class="size-4" aria-hidden="true" />CSV</Button></template>
    </PageHeader>
    <BudgetCard v-if="auth.can('billing.view')" />
    <Alert v-if="!auth.can('billing.view')"><AlertDescription>Your role doesn't include billing. Ask an owner or admin.</AlertDescription></Alert>
    <Alert v-else-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!data" class="h-80 rounded-[22px]" />
    <template v-else>
      <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
          <h2 class="mr-auto text-[17px] font-bold">Last 12 months</h2>
          <ul class="flex flex-wrap gap-x-4 gap-y-1 text-[13px] text-muted-foreground" aria-label="Legend">
            <li v-for="k in kinds" :key="k.key" class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm" :style="{ background: k.color }" aria-hidden="true" />{{ k.label }}</li>
          </ul>
        </div>
        <div class="relative flex gap-2">
          <!-- Axis: three recessive gridlines with their amounts. -->
          <div class="flex h-56 w-16 shrink-0 flex-col justify-between pb-6 text-right font-mono text-[11px] text-muted-foreground" aria-hidden="true">
            <span>{{ money(String(top)) }}</span><span>{{ money(String(top / 2)) }}</span><span>{{ money('0') }}</span>
          </div>
          <div class="relative min-w-0 flex-1">
            <div class="pointer-events-none absolute inset-x-0 top-0 bottom-6 flex flex-col justify-between" aria-hidden="true">
              <div class="border-t border-dashed" /><div class="border-t border-dashed" /><div class="border-t" />
            </div>
            <div class="relative flex h-56 items-stretch gap-1 sm:gap-2">
              <button v-for="(m, n) in data.months" :key="m.month" type="button" class="group flex min-w-0 flex-1 flex-col items-center justify-end gap-1 rounded-lg pb-0 outline-none focus-visible:ring-2 focus-visible:ring-ring"
                :aria-label="`${monthLabel(m.month, true)}: ${money(m.total)}${m.estimate ? ' so far' : ''}`" :aria-pressed="shown?.month === m.month"
                @mouseenter="hovered = m" @mouseleave="hovered = null" @focus="hovered = m" @blur="hovered = null" @click="selected = m.month">
                <div class="flex w-full max-w-10 flex-col-reverse gap-[2px]" :style="{ height: `calc((100% - 1.5rem) * ${Number(m.total) / top})` }" :class="m.estimate ? 'opacity-60' : ''">
                  <div v-for="(k, n) in nonZero(m)" :key="k.key" :class="n === nonZero(m).length - 1 ? 'rounded-t-[4px]' : ''" :style="{ background: k.color, flex: `${Number(m.kinds[k.key])} 1 0` }" />
                </div>
                <!-- On phones every third month (and the last) is labelled, so the names never run together. -->
                <span class="h-5 text-[11px] whitespace-nowrap" :class="[shown?.month === m.month ? 'font-semibold text-foreground' : 'text-muted-foreground', (data.months.length - 1 - n) % 3 === 0 ? '' : 'invisible sm:visible']">{{ monthLabel(m.month) }}{{ m.estimate ? '*' : '' }}</span>
              </button>
            </div>
            <!-- Tooltip for the hovered or focused month. -->
            <div v-if="hovered" role="tooltip" class="pointer-events-none absolute top-2 left-1/2 z-10 w-56 -translate-x-1/2 rounded-xl border bg-popover p-3 text-[13px] shadow-lg">
              <p class="font-semibold">{{ monthLabel(hovered.month, true) }}<span v-if="hovered.estimate" class="font-normal text-muted-foreground"> · so far</span></p>
              <p v-for="k in kinds" :key="k.key" class="flex items-center gap-2"><span class="size-2 rounded-sm" :style="{ background: k.color }" />{{ k.label }}<span class="ml-auto font-mono">{{ money(hovered.kinds[k.key]) }}</span></p>
              <p class="mt-1 flex border-t pt-1 font-semibold">Total<span class="ml-auto font-mono">{{ money(hovered.total) }}</span></p>
            </div>
          </div>
        </div>
        <p class="text-[12px] text-muted-foreground">* This month so far: CloudBill's estimate, final when invoiced. Pick a month to see it by project.</p>
      </section>

      <section v-if="shown" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader :title="`${monthLabel(shown.month, true)} by project`" :hint="`${money(shown.total)} before tax${shown.estimate ? ', so far' : ''}`" />
        <p v-if="!shown.projects.length" class="text-sm text-muted-foreground">Nothing this month.</p>
        <ul v-else class="flex flex-col gap-2.5">
          <li v-for="p in shown.projects" :key="p.id ?? 'none'" class="flex flex-col gap-1">
            <div class="flex text-sm"><span class="font-medium">{{ p.name ?? 'Not in a project (removed resources, other charges)' }}</span><span class="ml-auto font-mono">{{ money(p.amount) }}</span></div>
            <div class="h-1.5 overflow-hidden rounded-full bg-muted"><div class="h-1.5 rounded-full bg-primary" :style="{ width: `${Number(shown.total) > 0 ? (Number(p.amount) / Number(shown.total)) * 100 : 0}%` }" /></div>
          </li>
        </ul>
      </section>

      <section class="rounded-[22px] border bg-card">
        <div class="px-6 pt-6 pb-3"><SectionHeader title="By month" hint="Every figure in the chart, before tax." /></div>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[640px] text-sm">
            <thead class="border-y bg-muted/50 text-[13px] text-muted-foreground"><tr><th class="px-6 py-3 text-left font-medium">Month</th><th v-for="k in kinds" :key="k.key" class="px-3 py-3 text-right font-medium">{{ k.label }}</th><th class="px-6 py-3 text-right font-medium">Total</th></tr></thead>
            <tbody class="divide-y">
              <tr v-for="m in [...data.months].reverse()" :key="m.month" class="cursor-pointer hover:bg-muted/40" @click="selected = m.month">
                <td class="px-6 py-2.5">{{ monthLabel(m.month, true) }}<span v-if="m.estimate" class="text-muted-foreground"> · so far</span></td>
                <td v-for="k in kinds" :key="k.key" class="px-3 py-2.5 text-right font-mono">{{ money(m.kinds[k.key]) }}</td>
                <td class="px-6 py-2.5 text-right font-mono font-semibold">{{ money(m.total) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>
  </div>
</template>
