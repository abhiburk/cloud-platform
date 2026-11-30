<script setup lang="ts">
import { Cloud } from 'lucide-vue-next'

import { activeTheme } from '@/themes'

defineProps<{ showName?: boolean; inverse?: boolean }>()
</script>

<template>
  <span class="flex items-center gap-2.5">
    <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-sidebar-primary text-sidebar-primary-foreground">
      <Cloud class="size-5" aria-hidden="true" />
    </span>
    <span v-if="showName" class="text-base font-bold whitespace-nowrap" :class="inverse ? 'text-white' : 'text-foreground'">
      {{ activeTheme.brand.name }}
    </span>
  </span>
</template>
