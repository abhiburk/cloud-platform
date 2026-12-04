<script setup lang="ts" generic="T extends string">
import type { RouteLocationRaw } from 'vue-router'
import { RouterLink } from 'vue-router'

/**
 * The section tabs used across the app (Invoices' Tax invoices · Usage statements, a machine's or a VPC's sections): on
 * phones one full-width bar, the tabs sharing it and scrolling sideways when they don't fit; on wider screens as wide as
 * its tabs. A count shows in a badge; a tab with `to` is a link (the tab lives in the URL).
 */
const model = defineModel<T>({ required: true })
defineProps<{ options: { value: T; label: string; count?: number | string | null; to?: RouteLocationRaw }[]; label: string }>()
</script>

<template>
  <nav :aria-label="label" class="flex w-full max-w-full gap-1 overflow-x-auto rounded-2xl border bg-card p-1 [scrollbar-width:none] sm:w-fit [&::-webkit-scrollbar]:hidden">
    <component :is="o.to ? RouterLink : 'button'" v-for="o in options" :key="o.value" :to="o.to" :type="o.to ? undefined : 'button'"
      :aria-current="model === o.value ? 'page' : undefined"
      class="inline-flex flex-1 shrink-0 items-center justify-center gap-2 rounded-xl px-3.5 py-2 text-sm font-semibold whitespace-nowrap transition-colors sm:flex-none"
      :class="model === o.value ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:text-foreground'"
      @click="!o.to && (model = o.value)">
      {{ o.label }}
      <span v-if="o.count !== undefined && o.count !== null && o.count !== ''" class="rounded-full px-2 py-0.5 text-[11.5px] leading-none font-semibold tabular-nums"
        :class="model === o.value ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground'">{{ o.count }}</span>
    </component>
  </nav>
</template>
