<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { RefreshCw } from 'lucide-vue-next'
import { ref } from 'vue'

import { Button } from '@/components/ui/button'

/**
 * Refresh (icon only, its name in a tooltip): reads the page's data again from the server, every query it shows, and
 * spins until done. A page can pass its own `refresh` (e.g. one that also asks the cloud).
 */
const props = defineProps<{ refresh?: () => Promise<unknown> }>()
const queries = useQueryClient()
const spinning = ref(false)
async function run(): Promise<void> {
  if (spinning.value) return
  spinning.value = true
  try {
    await (props.refresh ? props.refresh() : queries.refetchQueries({ type: 'active' }))
  } finally {
    spinning.value = false
  }
}
</script>

<template>
  <Button variant="outline" size="icon" class="shrink-0 bg-card shadow-none" aria-label="Refresh" :aria-busy="spinning" @click="run">
    <RefreshCw class="size-4" :class="spinning ? 'animate-spin' : ''" aria-hidden="true" />
  </Button>
</template>
