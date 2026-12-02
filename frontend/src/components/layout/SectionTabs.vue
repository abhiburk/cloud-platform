<script setup lang="ts" generic="T extends string">
/** The section tabs used across the app (a machine's Metrics · Disks · …, Invoices' Tax invoices · Usage statements): one bar, scrolled sideways when narrow. */
const model = defineModel<T>({ required: true })
defineProps<{ options: { value: T; label: string }[]; label: string }>()
</script>

<template>
  <nav :aria-label="label" class="flex gap-1 overflow-x-auto rounded-2xl border bg-card p-1">
    <button v-for="o in options" :key="o.value" type="button" :aria-current="model === o.value ? 'page' : undefined" class="rounded-xl px-3.5 py-2 text-sm font-semibold whitespace-nowrap"
      :class="model === o.value ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:text-foreground'" @click="model = o.value">{{ o.label }}</button>
  </nav>
</template>
