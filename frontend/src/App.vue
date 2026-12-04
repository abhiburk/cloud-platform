<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core'
import { RouterView } from 'vue-router'

import { Toaster } from '@/components/ui/sonner'
import 'vue-sonner/style.css'

// Bottom right on wider screens; on phones top centre, clear of thumbs and the page's own actions.
const wide = useMediaQuery('(min-width: 640px)')
</script>

<template>
  <RouterView />
  <Toaster :position="wide ? 'bottom-right' : 'top-center'" close-button close-button-position="top-right" :duration="4000" />
</template>
