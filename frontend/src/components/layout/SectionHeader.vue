<script setup lang="ts">
/** The card header used everywhere (design pack §8): bold title, one-line hint, a summary chip or action on the right. */
defineProps<{ title: string; hint?: string }>()
</script>

<template>
  <div class="flex flex-wrap items-center gap-2.5">
    <div class="min-w-48 flex-1">
      <h2 class="text-[17px] font-bold">{{ title }}</h2>
      <p v-if="hint" class="mt-0.5 text-[13px] text-muted-foreground">{{ hint }}</p>
    </div>
    <slot />
  </div>
</template>
