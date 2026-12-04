<script setup lang="ts" generic="T extends string">
/** The status filter above every resource list (same look everywhere): one row of chips, scrolled sideways when narrow. */
const model = defineModel<T>({ required: true })
defineProps<{ options: { value: T; label: string; count?: number }[]; label: string }>()
</script>

<template>
  <div role="tablist" :aria-label="label" class="-mx-1 flex min-w-0 gap-2 overflow-x-auto px-1 pb-1 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
    <button
      v-for="o in options"
      :key="o.value"
      type="button"
      role="tab"
      :aria-selected="model === o.value"
      class="shrink-0 rounded-full border px-3.5 py-1.5 text-sm font-semibold whitespace-nowrap"
      :class="model === o.value ? 'border-primary bg-accent text-accent-foreground' : 'bg-card text-muted-foreground hover:bg-muted'"
      @click="model = o.value"
    >{{ o.label }}<span v-if="o.count !== undefined" class="ml-2 rounded-full px-2 py-0.5 text-[11.5px] leading-none font-semibold tabular-nums" :class="model === o.value ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground'">{{ o.count }}</span></button>
  </div>
</template>
