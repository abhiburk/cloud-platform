<script setup lang="ts">
import { ChevronLeft, ChevronRight } from 'lucide-vue-next'
import { computed } from 'vue'

import { Button } from '@/components/ui/button'
import type { ListMeta } from '@/lib/compute'

/** Under every paged list: "21–40 of 57" and previous / next. Hidden when everything fits on one page. */
const props = defineProps<{ meta: ListMeta; label: string }>()
const page = defineModel<number>({ required: true })
const from = computed(() => (props.meta.page - 1) * props.meta.per_page + 1)
const to = computed(() => Math.min(props.meta.page * props.meta.per_page, props.meta.total))
</script>

<template>
  <nav v-if="meta.last_page > 1" :aria-label="`${label} pages`" class="flex flex-wrap items-center gap-3 text-sm">
    <p class="mr-auto text-muted-foreground"><span class="font-mono">{{ from }}–{{ to }}</span> of <span class="font-mono">{{ meta.total }}</span></p>
    <Button variant="outline" size="sm" :disabled="meta.page <= 1" @click="page = meta.page - 1"><ChevronLeft class="size-4" aria-hidden="true" />Previous</Button>
    <span class="text-muted-foreground">Page <span class="font-mono">{{ meta.page }}</span> of <span class="font-mono">{{ meta.last_page }}</span></span>
    <Button variant="outline" size="sm" :disabled="meta.page >= meta.last_page" @click="page = meta.page + 1">Next<ChevronRight class="size-4" aria-hidden="true" /></Button>
  </nav>
</template>
