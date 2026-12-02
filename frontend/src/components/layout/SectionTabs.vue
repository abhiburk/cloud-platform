<script setup lang="ts" generic="T extends string">
/**
 * The section tabs used across the app (Invoices' Tax invoices · Usage statements): on phones one full-width bar, the tabs
 * sharing it equally and scrolling sideways when they don't fit; on wider screens as wide as its tabs.
 */
const model = defineModel<T>({ required: true })
defineProps<{ options: { value: T; label: string }[]; label: string }>()
</script>

<template>
  <nav :aria-label="label" class="flex w-full max-w-full gap-1 overflow-x-auto rounded-2xl border bg-card p-1 [scrollbar-width:none] sm:w-fit [&::-webkit-scrollbar]:hidden">
    <button v-for="o in options" :key="o.value" type="button" :aria-current="model === o.value ? 'page' : undefined" class="flex-1 shrink-0 rounded-xl px-3.5 py-2 text-sm font-semibold whitespace-nowrap sm:flex-none"
      :class="model === o.value ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:text-foreground'" @click="model = o.value">{{ o.label }}</button>
  </nav>
</template>
