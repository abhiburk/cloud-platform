<script setup lang="ts">
import { Loader2 } from 'lucide-vue-next'

import { statusClass, statusLabel, type MachineStatus } from '@/lib/compute'

defineProps<{ status: MachineStatus; busy?: boolean }>()
</script>

<template>
  <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-[13px] font-semibold whitespace-nowrap" :class="statusClass(status)">
    <Loader2 v-if="busy" class="size-3.5 animate-spin" aria-hidden="true" />
    <span v-else class="size-2 rounded-full bg-current" aria-hidden="true" />
    {{ statusLabel[status] }}
  </span>
</template>
