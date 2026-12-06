<script setup lang="ts">
import { TriangleAlert } from 'lucide-vue-next'

/** A note or warning for the customer (still billed, keep it private, can't be undone…): always the yellow warning style. */
withDefaults(defineProps<{ size?: 'sm' | 'md' }>(), { size: 'md' })
</script>

<template>
  <div role="note" class="flex items-start gap-2 rounded-xl bg-warning px-3 py-2 text-warning-foreground" :class="size === 'sm' ? 'text-[12px]' : 'text-[13px]'">
    <TriangleAlert class="mt-[3px] size-3.5 shrink-0" aria-hidden="true" />
    <div class="min-w-0"><slot /></div>
  </div>
</template>
