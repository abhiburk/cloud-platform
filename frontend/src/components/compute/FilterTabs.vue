<script setup lang="ts" generic="T extends string">
/** The status filter above every resource list (same look everywhere). */
const model = defineModel<T>({ required: true })
defineProps<{ options: { value: T; label: string; count?: number }[]; label: string }>()
</script>

<template>
  <div role="tablist" :aria-label="label" class="flex flex-wrap gap-2">
    <button
      v-for="o in options"
      :key="o.value"
      type="button"
      role="tab"
      :aria-selected="model === o.value"
      class="rounded-full border px-3.5 py-1.5 text-sm font-semibold"
      :class="model === o.value ? 'border-primary bg-accent text-accent-foreground' : 'bg-card text-muted-foreground hover:bg-muted'"
      @click="model = o.value"
    >{{ o.label }}<span v-if="o.count !== undefined" class="ml-1.5 font-mono text-[12px] opacity-70">{{ o.count }}</span></button>
  </div>
</template>
