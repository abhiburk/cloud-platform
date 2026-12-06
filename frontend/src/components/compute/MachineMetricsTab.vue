<script setup lang="ts">
import { BellRing } from 'lucide-vue-next'
import { useAuth } from '@/stores/auth'
import MachineAlertsPanel from '@/components/compute/MachineAlertsPanel.vue'
import { useQuery } from '@tanstack/vue-query'
import { computed, ref } from 'vue'

import MetricChart from '@/components/compute/MetricChart.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import { computeApi, machineAlertsApi, rate, type Machine, type MetricsRange } from '@/lib/compute'

/** The Metrics tab: CPU, memory, disk and network for a time range, refreshed every minute. */
const props = defineProps<{ org: string; machine: Machine }>()
const auth = useAuth()
// The alerts' state for the button (the same query as the Alerts section, so it is read once).
const { data: alerts } = useQuery({ queryKey: computed(() => ['machine-alerts', props.org, props.machine.id]), queryFn: () => machineAlertsApi.list(props.org, props.machine.id) })
const alertCount = computed(() => alerts.value?.data.length ?? 0)
const firing = computed(() => alerts.value?.data.filter((a) => a.state === 'firing').length ?? 0)
const toAlerts = () => document.getElementById('machine-alerts')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
const range = ref<MetricsRange>('24h')
const ranges: { key: MetricsRange; label: string }[] = [{ key: '1h', label: '1 h' }, { key: '24h', label: '24 h' }, { key: '7d', label: '7 d' }, { key: '30d', label: '30 d' }]
const { data } = useQuery({
  queryKey: computed(() => ['machine-metrics', props.org, props.machine.id, range.value]),
  queryFn: () => computeApi.metrics(props.org, props.machine.id, range.value),
  refetchInterval: 60_000,
})
const points = computed(() => data.value?.points ?? [])
const times = computed(() => points.value.map((p) => p.t))
const latest = computed(() => data.value?.latest ?? null)
const gb = (mb: number) => Math.round((mb / 1024) * 10) / 10
const sum = (a: number | null | undefined, b: number | null | undefined) => (a == null && b == null ? null : (a ?? 0) + (b ?? 0))
const peakOf = (values: (number | null)[]) => Math.max(0, ...values.filter((v): v is number => v !== null))
const second = 'var(--muted-foreground)'
const charts = computed(() => {
  const p = points.value
  const l = latest.value
  return [
    { title: 'CPU', hint: `% of ${props.machine.size.cpu} vCPU`, now: l ? `${l.cpu_percent.toFixed(0)}%` : '—', peak: p.length ? `peak ${peakOf(p.map((x) => x.cpu_max_percent)).toFixed(0)}%` : undefined, max: 100,
      series: [{ label: 'Average', values: p.map((x) => x.cpu_percent), color: 'var(--chart-1)' }, { label: 'Busiest moment', values: p.map((x) => x.cpu_max_percent), color: second }] },
    { title: 'Memory', hint: `used of ${gb(props.machine.size.memory_mb)} GB`, now: l && l.memory_total_mb > 0 ? `${gb(l.memory_used_mb)} GB` : (l ? 'Not reported' : '—'), peak: l && l.memory_total_mb > 0 ? `${Math.round((l.memory_used_mb / l.memory_total_mb) * 100)}%` : undefined, max: gb(props.machine.size.memory_mb),
      series: [{ label: 'Used', values: p.map((x) => gb(x.memory_used_mb)), color: 'var(--chart-2)' }] },
    { title: 'Disk', hint: 'read and write', now: rate(sum(l?.disk_read_kbps, l?.disk_write_kbps)), peak: p.length ? `peak ${rate(peakOf(p.map((x) => sum(x.disk_read_kbps, x.disk_write_kbps))))}` : undefined,
      series: [{ label: 'Write', values: p.map((x) => x.disk_write_kbps), color: 'var(--chart-4)' }, { label: 'Read', values: p.map((x) => x.disk_read_kbps), color: second }] },
    { title: 'Network', hint: 'in and out', now: rate(sum(l?.net_in_kbps, l?.net_out_kbps)), peak: p.length ? `peak ${rate(peakOf(p.map((x) => sum(x.net_in_kbps, x.net_out_kbps))))}` : undefined,
      series: [{ label: 'In', values: p.map((x) => x.net_in_kbps), color: 'var(--chart-3)' }, { label: 'Out', values: p.map((x) => x.net_out_kbps), color: second }] },
  ]
})
</script>

<template>
  <div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center gap-3">
      <p class="mr-auto text-[13px] text-muted-foreground">Read from the machine every five minutes{{ machine.status === 'running' ? '' : '; nothing is read while it is not running' }}.</p>
      <!-- Alerts are below the charts: this jumps to them, and says when one is firing. -->
      <button type="button" class="inline-flex h-10 items-center gap-1.5 text-[13px] font-semibold text-primary hover:underline" @click="toAlerts">
        <BellRing class="size-3.5" :class="firing ? 'text-warning-foreground' : ''" aria-hidden="true" />Alerts<span v-if="firing" class="rounded-full bg-warning px-1.5 text-[11px] text-warning-foreground no-underline">{{ firing }} firing</span><span v-else-if="alertCount" class="font-normal text-muted-foreground">({{ alertCount }})</span>
      </button>
      <div role="group" aria-label="Time range" class="flex rounded-xl bg-muted p-1">
        <button v-for="r in ranges" :key="r.key" type="button" :aria-pressed="range === r.key" class="h-8 rounded-lg px-3 text-[13px] font-semibold"
          :class="range === r.key ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'" @click="range = r.key">{{ r.label }}</button>
      </div>
    </div>
    <section v-if="data && !points.length" class="rounded-[22px] border bg-card p-6">
      <SectionHeader title="No readings yet" :hint="machine.status === 'running' ? 'The first ones arrive within five minutes of the machine running.' : 'Start the machine to see its CPU, memory, disk and network.'" />
    </section>
    <div v-else class="grid gap-4 md:grid-cols-2">
      <MetricChart v-for="c in charts" :key="c.title" v-bind="c" :times="times" :days="range === '7d' || range === '30d'" />
    </div>
    <MachineAlertsPanel id="machine-alerts" class="scroll-mt-6" :org="org" :machine="machine" :can-manage="auth.can('resources.manage')" />
  </div>
</template>
