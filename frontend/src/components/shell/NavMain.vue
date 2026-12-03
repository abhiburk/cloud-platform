<script setup lang="ts">
import { ChevronRight } from 'lucide-vue-next'
import { RouterLink, useRoute } from 'vue-router'

import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible'
import {
  SidebarGroup,
  SidebarGroupLabel,
  SidebarMenu,
  SidebarMenuBadge,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarMenuSub,
  SidebarMenuSubButton,
  SidebarMenuSubItem,
} from '@/components/ui/sidebar'

import type { NavSection } from './navigation'

defineProps<{ sections: NavSection[] }>()
const route = useRoute()
// A top-level link is active on its pages too (/support/tickets, /marketplace/wordpress); the dashboard only on "/".
const sectionActive = (section: NavSection) => !!section.to && (route.path === section.to || (section.to !== '/' && route.path.startsWith(`${section.to}/`)))
const opensOnCurrent = (section: NavSection) => section.items?.some((i) => i.to === route.path) ?? false
</script>

<template>
  <SidebarGroup>
    <SidebarGroupLabel>Portal</SidebarGroupLabel>
    <SidebarMenu>
      <template v-for="section in sections" :key="section.title">
        <SidebarMenuItem v-if="section.to">
          <SidebarMenuButton as-child :tooltip="section.title" :is-active="sectionActive(section)">
            <RouterLink :to="section.to"><component :is="section.icon" /><span>{{ section.title }}</span></RouterLink>
          </SidebarMenuButton>
        </SidebarMenuItem>
        <Collapsible v-else as-child :default-open="opensOnCurrent(section) || section.title === 'Compute'" class="group/collapsible">
          <SidebarMenuItem>
            <CollapsibleTrigger as-child>
              <SidebarMenuButton :tooltip="section.title">
                <component :is="section.icon" />
                <span>{{ section.title }}</span>
                <ChevronRight class="ml-auto transition-transform duration-200 group-data-[state=open]/collapsible:rotate-90" />
              </SidebarMenuButton>
            </CollapsibleTrigger>
            <CollapsibleContent>
              <SidebarMenuSub>
                <SidebarMenuSubItem v-for="link in section.items" :key="link.title">
                  <SidebarMenuSubButton v-if="link.to" as-child :is-active="route.path === link.to">
                    <RouterLink :to="link.to"><span>{{ link.title }}</span></RouterLink>
                  </SidebarMenuSubButton>
                  <SidebarMenuSubButton v-else aria-disabled="true" class="cursor-not-allowed opacity-60">
                    <span>{{ link.title }}</span>
                    <SidebarMenuBadge class="text-[10px] tracking-wide uppercase">soon</SidebarMenuBadge>
                  </SidebarMenuSubButton>
                </SidebarMenuSubItem>
              </SidebarMenuSub>
            </CollapsibleContent>
          </SidebarMenuItem>
        </Collapsible>
      </template>
    </SidebarMenu>
  </SidebarGroup>
</template>
