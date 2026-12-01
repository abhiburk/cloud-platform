<script setup lang="ts">
import { computed } from 'vue'

import { dayText, timeText } from '@/lib/dates'

/**
 * One metric over time: up to two lines (the first filled, the second dashed), gaps where there are no readings
 * (machine stopped), and the theme's chart colours. Values are drawn against `max` (e.g. 100 for %) or the highest value.
 */
const props = defineProps<{
  title: string
  hint: string
  now: string
  peak?: string
  times: string[]
  series: { label: string; values: (number | null)[]; color: string }[]
  max?: number
  days?: boolean
}>()
const W = 400
const H = 140
const top = computed(() => props.max ?? Math.max(1, ...props.series.flatMap((s) => s.values.filter((v): v is number => v !== null))) * 1.15)
const x = (i: number) => (props.times.length < 2 ? W / 2 : (i * W) / (props.times.length - 1))
const y = (v: number) => H - (Math.min(v, top.value) / top.value) * H
// Each run of readings without a gap becomes one line.
function runs(values: (number | null)[]): [number, number][][] {
  const out: [number, number][][] = []
  let run: [number, number][] = []
  values.forEach((v, i) => {
    if (v === null) { if (run.length) out.push(run); run = [] } else run.push([x(i), y(v)])
  })
  if (run.length) out.push(run)
  return out
}
const lines = computed(() => props.series.map((s, i) => ({ ...s, dashed: i > 0, runs: runs(s.values) })))
const area = (run: [number, number][]) => `M${run[0]![0]},${H} ${run.map(([a, b]) => `L${a},${b}`).join(' ')} L${run[run.length - 1]![0]},${H} Z`
const label = (iso: string | undefined) => (iso ? (props.days ? dayText(iso) : timeText(iso)) : '')
const ticks = computed(() => [props.times[0], props.times[Math.floor((props.times.length - 1) / 2)], props.times[props.times.length - 1]])
</script>

<template>
  <section class="flex flex-col gap-2.5 rounded-[20px] border bg-card p-5">
    <div class="flex items-start justify-between gap-3">
      <div><h3 class="text-[15px] font-bold">{{ title }}</h3><p class="text-[12px] text-muted-foreground">{{ hint }}</p></div>
      <div class="text-right"><p class="font-mono text-xl font-semibold">{{ now }}</p><p v-if="peak" class="text-[12px] text-muted-foreground">{{ peak }}</p></div>
    </div>
    <svg :viewBox="`0 0 ${W} ${H}`" preserveAspectRatio="none" class="h-[150px] w-full" role="img" :aria-label="`${title}: ${now}`">
      <line v-for="g in [0, H / 2]" :key="g" x1="0" :y1="g" :x2="W" :y2="g" class="stroke-border" vector-effect="non-scaling-stroke" />
      <line x1="0" :y1="H" :x2="W" :y2="H" class="stroke-muted-foreground/30" vector-effect="non-scaling-stroke" />
      <template v-for="(l, i) in lines" :key="l.label">
        <template v-for="(run, j) in l.runs" :key="j">
          <path v-if="i === 0 && run.length > 1" :d="area(run)" :fill="l.color" fill-opacity="0.12" />
          <polyline v-if="run.length > 1" :points="run.map((p) => p.join(',')).join(' ')" fill="none" :stroke="l.color" stroke-width="2" :stroke-dasharray="l.dashed ? '5 4' : undefined" vector-effect="non-scaling-stroke" />
          <circle v-else :cx="run[0]![0]" :cy="run[0]![1]" r="2.5" :fill="l.color" />
        </template>
      </template>
    </svg>
    <div class="flex justify-between font-mono text-[12px] text-muted-foreground"><span v-for="(t, i) in ticks" :key="i">{{ label(t) }}</span></div>
    <p class="flex flex-wrap gap-x-4 text-[12px] text-muted-foreground">
      <span v-for="(l, i) in lines" :key="l.label" class="inline-flex items-center gap-1.5"><span class="inline-block h-0.5 w-4" :class="i > 0 ? 'border-t-2 border-dashed bg-transparent' : ''" :style="i > 0 ? { borderColor: l.color } : { background: l.color }" />{{ l.label }}</span>
    </p>
  </section>
</template>
