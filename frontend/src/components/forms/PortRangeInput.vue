<script setup lang="ts">
/** A port or port range as one field (CloudStack style): Start – End joined, End optional. */
const start = defineModel<string>('start', { required: true })
const end = defineModel<string>('end', { required: true })
defineProps<{ id: string; label: string; invalid?: boolean; startPlaceholder?: string; endPlaceholder?: string }>()
</script>

<template>
  <div class="flex h-10 w-full items-stretch overflow-hidden rounded-md border bg-background text-sm shadow-xs focus-within:border-ring focus-within:ring-[3px] focus-within:ring-ring/50"
    :class="invalid ? 'border-destructive' : 'border-input'">
    <input :id="id" v-model="start" inputmode="numeric" :placeholder="startPlaceholder ?? 'Start'" :aria-label="`${label}, start`" :aria-invalid="invalid"
      class="min-w-0 flex-1 bg-transparent px-3 font-mono outline-none placeholder:text-muted-foreground" />
    <span class="flex items-center border-x bg-muted px-2.5 text-muted-foreground" aria-hidden="true">–</span>
    <input v-model="end" inputmode="numeric" :placeholder="endPlaceholder ?? 'End'" :aria-label="`${label}, end (optional)`"
      class="min-w-0 flex-1 bg-transparent px-3 font-mono outline-none placeholder:text-muted-foreground" />
  </div>
</template>
