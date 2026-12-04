<script setup lang="ts">
/**
 * The top of every list page: the title with its actions on one row, the description under it at full width. On
 * phones that is two compact lines (actions shorten their labels), never title / text / button stacked in three.
 */
import RefreshButton from '@/components/layout/RefreshButton.vue'

// Every list page refreshes its data from here; `noRefresh` for a page with nothing to reload.
defineProps<{ title: string; description?: string; noRefresh?: boolean }>()
</script>

<template>
  <div class="flex flex-col gap-1">
    <div class="flex min-h-10 items-center gap-3">
      <h1 class="mr-auto min-w-0 truncate text-[22px] font-bold tracking-tight sm:text-[26px]">{{ title }}</h1>
      <div class="flex shrink-0 items-center gap-2"><RefreshButton v-if="!noRefresh" /><slot name="actions" /></div>
    </div>
    <p v-if="description || $slots.description" class="text-sm text-muted-foreground sm:text-base"><slot name="description">{{ description }}</slot></p>
  </div>
</template>
