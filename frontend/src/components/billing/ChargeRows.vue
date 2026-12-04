<script setup lang="ts">
import type { ChargeRow } from '@/lib/compute'

/** What something costs, line by line, before it is bought (the purchase dialogs' summary box). */
defineProps<{ rows: ChargeRow[] }>()
</script>

<template>
  <dl class="flex flex-col gap-2 rounded-2xl bg-muted/60 p-4 text-sm">
    <div v-for="r in rows" :key="r.label" class="flex justify-between gap-4">
      <dt class="text-muted-foreground">{{ r.label }}</dt>
      <dd class="text-right" :class="r.strong ? 'font-mono font-semibold' : ''">{{ r.value }}</dd>
    </div>
    <slot />
  </dl>
</template>
