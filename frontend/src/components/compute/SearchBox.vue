<script setup lang="ts">
import { Search, X } from 'lucide-vue-next'

/** The search above every list (same look everywhere): full width on phones, beside the filter chips on wider screens. */
const model = defineModel<string>({ required: true })
defineProps<{ label: string; placeholder?: string }>()
</script>

<template>
  <div class="relative w-full md:w-64">
    <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
    <input
      v-model="model"
      type="search"
      :aria-label="label"
      :placeholder="placeholder ?? 'Search'"
      class="h-9 w-full rounded-full border bg-card pr-9 pl-9 text-sm outline-none placeholder:text-muted-foreground focus-visible:border-primary focus-visible:ring-2 focus-visible:ring-ring/40 [&::-webkit-search-cancel-button]:hidden"
    >
    <button v-if="model" type="button" class="absolute top-1/2 right-2 flex size-6 -translate-y-1/2 items-center justify-center rounded-full text-muted-foreground hover:bg-muted" aria-label="Clear search" @click="model = ''">
      <X class="size-3.5" aria-hidden="true" />
    </button>
  </div>
</template>
