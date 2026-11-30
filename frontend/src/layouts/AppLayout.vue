<script setup lang="ts">
import { RouterView } from 'vue-router'

import SidebarShellLayout from '@/layouts/shell/SidebarShellLayout.vue'
import { activeTheme } from '@/themes'

// The signed-in shell the active theme names (`sidebar`: shadcn-vue sidebar-07; more join the collection later).
const layouts = { sidebar: SidebarShellLayout }
const layout = layouts[activeTheme.layouts.shell]
</script>

<template>
  <component :is="layout"><RouterView /></component>
</template>
