<script setup lang="ts">
import { useMediaQuery } from '@vueuse/core'
import { RouterView } from 'vue-router'

import { Toaster } from '@/components/ui/sonner'
import 'vue-sonner/style.css'

// Bottom centre on wider screens (clear of the tasks drawer on the right); on phones top centre, clear of thumbs and the page's own actions.
const wide = useMediaQuery('(min-width: 640px)')

// A toast closes the moment its countdown band ends (sonner's own timer can lag behind it after hovers and updates).
document.addEventListener('animationend', (event) => {
  if (event.animationName !== 'app-toast-progress') return
  ;(event.target as Element).querySelector<HTMLButtonElement>(':scope [data-close-button]')?.click()
})
</script>

<template>
  <RouterView />
  <Toaster :position="wide ? 'bottom-center' : 'top-center'" :mobile-offset="{ top: '72px' }" close-button close-button-position="top-right" :duration="6000" />
</template>
