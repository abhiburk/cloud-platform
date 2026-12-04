<script setup lang="ts">
/**
 * The header card of a detail page (network, VPC, public IP, project…): icon, name with its status, a line about it, and
 * actions. On phones the name keeps the full width (it wraps, never squeezed by buttons) and the actions get a row of
 * their own; from sm up they sit on the right.
 */
import RefreshButton from '@/components/layout/RefreshButton.vue'

defineProps<{ title: string; mono?: boolean }>()
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-5 sm:flex-row sm:items-center sm:p-6">
    <div class="flex min-w-0 flex-1 items-start gap-3 sm:items-center sm:gap-4">
      <span v-if="$slots.icon" class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-secondary text-primary sm:size-14 [&_svg]:size-5 sm:[&_svg]:size-7"><slot name="icon" /></span>
      <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
          <h1 class="min-w-0 text-xl font-bold [overflow-wrap:anywhere] sm:text-2xl" :class="mono ? 'font-mono' : ''">{{ title }}</h1>
          <slot name="badges" />
        </div>
        <div v-if="$slots.default" class="mt-1 text-sm text-muted-foreground"><slot /></div>
      </div>
    </div>
    <!-- Refresh keeps its icon size; on phones the other actions share the rest of the row. -->
    <div class="flex flex-wrap gap-2 sm:shrink-0 [&>*]:flex-1 sm:[&>*]:flex-none"><RefreshButton class="!flex-none" /><slot name="actions" /></div>
  </section>
</template>
