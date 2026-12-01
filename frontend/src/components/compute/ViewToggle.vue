<script setup lang="ts">
import { LayoutGrid, List } from 'lucide-vue-next'

/** Cards or a list for a resource page (the choice is remembered per page by useViewMode). */
const model = defineModel<'cards' | 'list'>({ required: true })
</script>

<template>
  <div role="radiogroup" aria-label="Show as" class="flex rounded-lg border bg-card p-0.5">
    <button
      v-for="v in ([['cards', 'Cards', LayoutGrid], ['list', 'List', List]] as const)"
      :key="v[0]"
      type="button"
      role="radio"
      :aria-checked="model === v[0]"
      :aria-label="v[1]"
      :title="v[1]"
      class="flex size-8 items-center justify-center rounded-md"
      :class="model === v[0] ? 'bg-accent text-accent-foreground' : 'text-muted-foreground hover:text-foreground'"
      @click="model = v[0]"
    ><component :is="v[2]" class="size-4" aria-hidden="true" /></button>
  </div>
</template>
