<script setup lang="ts">
import SplitAuthLayout from '@/layouts/auth/SplitAuthLayout.vue'
import { activeTheme } from '@/themes'

// Sign-in screens use the layout the active theme names (more layouts join the collection later).
const layouts = { split: SplitAuthLayout }
const layout = layouts[activeTheme.layouts.auth]
</script>

<template>
  <component :is="layout"><slot /></component>
</template>
