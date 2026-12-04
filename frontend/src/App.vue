<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core'
import { RouterView } from 'vue-router'

import { Toaster } from '@/components/ui/sonner'
import 'vue-sonner/style.css'

// Bottom centre on wider screens (clear of the tasks drawer on the right); on phones top centre, clear of thumbs and the page's own actions.
const wide = useMediaQuery('(min-width: 640px)')
</script>

<template>
  <RouterView />
  <Toaster :position="wide ? 'bottom-center' : 'top-center'" :mobile-offset="{ top: '72px' }" close-button close-button-position="top-right" :duration="4000" />
</template>
