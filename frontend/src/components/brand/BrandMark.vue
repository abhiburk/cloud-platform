<script setup lang="ts">
import { Cloud } from 'lucide-vue-next'

import { useSite } from '@/stores/site'

defineProps<{ showName?: boolean; inverse?: boolean }>()
const site = useSite()
</script>

<template>
  <span class="flex items-center gap-2.5">
    <!-- The dark-background logo in dark mode and on the dark sign-in panel (inverse), when there is one. -->
    <template v-if="site.brand.logo_url">
      <img v-if="inverse && site.brand.logo_dark_url" :src="site.brand.logo_dark_url" alt="" class="size-9 shrink-0 rounded-xl object-contain" />
      <template v-else>
        <img :src="site.brand.logo_url" alt="" class="size-9 shrink-0 rounded-xl object-contain" :class="site.brand.logo_dark_url ? 'dark:hidden' : ''" />
        <img v-if="site.brand.logo_dark_url" :src="site.brand.logo_dark_url" alt="" class="hidden size-9 shrink-0 rounded-xl object-contain dark:block" />
      </template>
    </template>
    <span v-else class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-sidebar-primary text-sidebar-primary-foreground">
      <Cloud class="size-5" aria-hidden="true" />
    </span>
    <span v-if="showName" class="text-base font-bold whitespace-nowrap" :class="inverse ? 'text-white' : 'text-foreground'">{{ site.brand.name }}</span>
  </span>
</template>
