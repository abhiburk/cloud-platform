<script setup lang="ts">
import { RouterView } from 'vue-router'

import RailShellLayout from '@/layouts/shell/RailShellLayout.vue'
import { activeTheme } from '@/themes'

// The signed-in shell the active theme names (rail today; sidebar or top menu join the collection later).
const layouts = { rail: RailShellLayout }
const layout = layouts[activeTheme.layouts.shell]
</script>

<template>
  <component :is="layout"><RouterView /></component>
</template>
