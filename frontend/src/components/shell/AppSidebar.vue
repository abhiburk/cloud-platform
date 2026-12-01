<script setup lang="ts">
import type { SidebarProps } from '@/components/ui/sidebar'
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarRail } from '@/components/ui/sidebar'

import OrganizationSwitcher from './OrganizationSwitcher.vue'
import NavMain from './NavMain.vue'
import NavUser from './NavUser.vue'
import { computed } from 'vue'

import { useBalance } from '@/lib/billing'
import { useAuth } from '@/stores/auth'

import { navigation } from './navigation'

// shadcn-vue block "sidebar-07": a sidebar that collapses to icons (Ctrl/⌘ B, the rail, or the header trigger).
const props = withDefaults(defineProps<SidebarProps>(), { collapsible: 'icon' })
// Billing links follow how the organization pays (from CloudBill); unknown (no billing access yet) shows neither kind.
const auth = useAuth()
const { data: balance } = useBalance(computed(() => auth.organization?.id), computed(() => auth.can('billing.view')))
const sections = computed(() => navigation.map((s) => ({ ...s, items: s.items?.filter((i) => !i.model || i.model === balance.value?.payment_model) })))
</script>

<template>
  <Sidebar v-bind="props">
    <SidebarHeader><OrganizationSwitcher /></SidebarHeader>
    <SidebarContent><NavMain :sections="sections" /></SidebarContent>
    <SidebarFooter><NavUser /></SidebarFooter>
    <SidebarRail />
  </Sidebar>
</template>
