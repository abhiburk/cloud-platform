<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import BalanceChip from '@/components/billing/BalanceChip.vue'
import NotificationBell from '@/components/notifications/NotificationBell.vue'
import CommandPalette from '@/components/layout/CommandPalette.vue'
import AppSidebar from '@/components/shell/AppSidebar.vue'
import ProjectSwitcher from '@/components/shell/ProjectSwitcher.vue'
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb'
import { Separator } from '@/components/ui/separator'
import { SidebarInset, SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar'

// Layout of shadcn-vue's "sidebar-07" block: icon-collapsible sidebar + inset page with a breadcrumb header.
const route = useRoute()
const paletteOpen = ref(false)
const section = computed(() => route.meta.section)
const title = computed(() => route.meta.title ?? '')
</script>

<template>
  <SidebarProvider>
    <AppSidebar @search="paletteOpen = true" />
    <SidebarInset>
      <header class="flex h-16 shrink-0 items-center gap-2 border-b bg-card transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12">
        <div class="flex min-w-0 flex-1 items-center gap-2 px-4">
          <SidebarTrigger class="-ml-1" />
          <Separator orientation="vertical" class="mr-2 data-[orientation=vertical]:h-4" />
          <Breadcrumb class="min-w-0">
            <BreadcrumbList>
              <BreadcrumbItem><ProjectSwitcher /></BreadcrumbItem>
              <BreadcrumbSeparator class="hidden sm:block" />
              <template v-if="section">
                <BreadcrumbItem class="hidden md:block">
                  <BreadcrumbLink as-child><RouterLink to="/">{{ section }}</RouterLink></BreadcrumbLink>
                </BreadcrumbItem>
                <BreadcrumbSeparator class="hidden md:block" />
              </template>
              <BreadcrumbItem class="hidden sm:inline-flex"><BreadcrumbPage>{{ title }}</BreadcrumbPage></BreadcrumbItem>
            </BreadcrumbList>
          </Breadcrumb>
          <div class="ml-auto flex shrink-0 items-center gap-1"><NotificationBell /><BalanceChip /></div>
        </div>
      </header>
      <div class="mx-auto flex w-full max-w-[1280px] flex-1 flex-col gap-4 p-6">
        <slot />
      </div>
    </SidebarInset>
    <CommandPalette v-model:open="paletteOpen" />
  </SidebarProvider>
</template>
