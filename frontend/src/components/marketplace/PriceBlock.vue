<script setup lang="ts">
/** A price on a marketplace card: the main amount large, its unit after it, and smaller lines under it. */
defineProps<{ amount: string; unit: string; lines?: string[] }>()
</script>

<template>
  <div class="rounded-2xl bg-muted/60 px-4 py-3">
    <p><span class="font-mono text-lg font-semibold">{{ amount }}</span> <span class="text-sm text-muted-foreground">{{ unit }}</span></p>
    <p v-for="l in lines ?? []" :key="l" class="truncate text-[12.5px] text-muted-foreground" :title="l">{{ l }}</p>
  </div>
</template>
