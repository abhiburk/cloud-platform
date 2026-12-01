<script setup lang="ts">
import { Loader2 } from 'lucide-vue-next'

import { statusText, statusTone } from '@/lib/compute'

/** A resource's status: the same badge for machines and volumes; a spinner while something is in progress. */
defineProps<{ status: string; busy?: boolean }>()
</script>

<template>
  <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[13px] font-semibold whitespace-nowrap" :class="statusTone(status)">
    <Loader2 v-if="busy" class="size-3.5 animate-spin" aria-hidden="true" />
    <span v-else class="size-2 rounded-full bg-current" aria-hidden="true" />
    {{ statusText(status) }}
  </span>
</template>
