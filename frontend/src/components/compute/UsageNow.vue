<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'

import { computeApi, type Machine } from '@/lib/compute'

/** The side panel's "Usage now": the latest reading as bars in the theme's colour, while the machine runs and readings are recent. */
const props = defineProps<{ org: string; machine: Machine }>()
const { data } = useQuery({
  queryKey: computed(() => ['machine-metrics', props.org, props.machine.id, '1h']),
  queryFn: () => computeApi.metrics(props.org, props.machine.id, '1h'),
  enabled: computed(() => props.machine.status === 'running'),
  refetchInterval: 60_000,
})
const gb = (mb: number) => (mb / 1024).toFixed(1)
const bars = computed(() => {
  const l = data.value?.latest
  if (!l || props.machine.status !== 'running') return []
  return [
    { label: 'CPU', value: `${l.cpu_percent.toFixed(0)}%`, pct: l.cpu_percent },
    // Some machines report no memory use (no guest agent): say so, rather than an empty division.
    l.memory_total_mb > 0
      ? { label: 'Memory', value: `${gb(l.memory_used_mb)} / ${gb(l.memory_total_mb)} GB`, pct: (l.memory_used_mb / l.memory_total_mb) * 100 }
      : { label: 'Memory', value: `Not reported (${gb(props.machine.size.memory_mb)} GB)`, pct: 0 },
    ...(l.boot_disk_used_gb === null ? [] : [{ label: 'Boot disk', value: `${l.boot_disk_used_gb.toFixed(1)} / ${l.boot_disk_gb} GB`, pct: (l.boot_disk_used_gb / l.boot_disk_gb) * 100 }]),
  ]
})
</script>

<template>
  <section v-if="bars.length" aria-labelledby="usage-now" class="flex flex-col gap-2.5 border-t pt-4">
    <h2 id="usage-now" class="text-[12px] font-bold tracking-wider text-muted-foreground uppercase">Usage now</h2>
    <div v-for="b in bars" :key="b.label" class="flex flex-col gap-1">
      <div class="flex justify-between text-[13px]"><span>{{ b.label }}</span><span class="font-mono text-muted-foreground">{{ b.value }}</span></div>
      <div class="h-1.5 overflow-hidden rounded-full bg-muted" role="meter" :aria-label="b.label" :aria-valuenow="Math.round(b.pct)" aria-valuemin="0" aria-valuemax="100">
        <div class="h-1.5 rounded-full bg-primary" :style="{ width: `${Number.isFinite(b.pct) ? Math.max(0, Math.min(100, b.pct)) : 0}%` }" />
      </div>
    </div>
  </section>
</template>
