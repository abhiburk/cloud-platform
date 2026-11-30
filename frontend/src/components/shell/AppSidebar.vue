<script setup lang="ts">
import type { SidebarProps } from '@/components/ui/sidebar'
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarRail } from '@/components/ui/sidebar'

import OrganizationSwitcher from './OrganizationSwitcher.vue'
import NavMain from './NavMain.vue'
import NavUser from './NavUser.vue'
import { navigation } from './navigation'

// shadcn-vue block "sidebar-07": a sidebar that collapses to icons (Ctrl/⌘ B, the rail, or the header trigger).
const props = withDefaults(defineProps<SidebarProps>(), { collapsible: 'icon' })
</script>

<template>
  <Sidebar v-bind="props">
    <SidebarHeader><OrganizationSwitcher /></SidebarHeader>
    <SidebarContent><NavMain :sections="navigation" /></SidebarContent>
    <SidebarFooter><NavUser /></SidebarFooter>
    <SidebarRail />
  </Sidebar>
</template>
