<script setup lang="ts" generic="T extends string">
/** Radio choices drawn as cards (title + one-line hint), keyboard and screen-reader friendly. */
defineProps<{ options: { value: T; title: string; hint: string }[]; label: string; columns?: number }>()
const model = defineModel<T | null>({ required: true })
</script>

<template>
  <div role="radiogroup" :aria-label="label" class="grid gap-2.5" :class="columns === 1 ? 'grid-cols-1' : 'sm:grid-cols-2'">
    <button
      v-for="option in options"
      :key="option.value"
      type="button"
      role="radio"
      :aria-checked="model === option.value"
      class="flex items-start gap-3 rounded-xl border bg-card p-3.5 text-left transition-colors focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none"
      :class="model === option.value ? 'border-primary bg-accent ring-1 ring-primary' : 'hover:bg-muted'"
      @click="model = option.value"
    >
      <span class="mt-0.5 size-4 shrink-0 rounded-full border-2" :class="model === option.value ? 'border-[5px] border-primary' : 'border-muted-foreground/50'" aria-hidden="true" />
      <span>
        <span class="block text-sm font-semibold">{{ option.title }}</span>
        <span class="block text-[13px] text-muted-foreground">{{ option.hint }}</span>
      </span>
    </button>
  </div>
</template>
