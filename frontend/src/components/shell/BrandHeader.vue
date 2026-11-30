<script setup lang="ts">
import { Cloud } from 'lucide-vue-next'
import { RouterLink } from 'vue-router'

import { SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar'
import { activeTheme } from '@/themes'

// Slice 2 turns this into the organization switcher (sidebar-07's TeamSwitcher): name, plan and "Add organization".
</script>

<template>
  <SidebarMenu>
    <SidebarMenuItem>
      <SidebarMenuButton size="lg" as-child>
        <RouterLink to="/">
          <div class="flex aspect-square size-8 items-center justify-center rounded-lg bg-sidebar-primary text-sidebar-primary-foreground">
            <Cloud class="size-4" aria-hidden="true" />
          </div>
          <div class="grid flex-1 text-left text-sm leading-tight">
            <span class="truncate font-medium">{{ activeTheme.brand.name }}</span>
            <span class="truncate text-xs">Customer portal</span>
          </div>
        </RouterLink>
      </SidebarMenuButton>
    </SidebarMenuItem>
  </SidebarMenu>
</template>
