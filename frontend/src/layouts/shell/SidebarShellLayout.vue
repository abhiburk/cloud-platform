<script setup lang="ts">
import { Search } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import BalanceChip from '@/components/billing/BalanceChip.vue'
import CommandPalette from '@/components/layout/CommandPalette.vue'
import AppSidebar from '@/components/shell/AppSidebar.vue'
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb'
import { Separator } from '@/components/ui/separator'
import { SidebarInset, SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar'

// Layout of shadcn-vue's "sidebar-07" block: icon-collapsible sidebar + inset page with a breadcrumb header.
const route = useRoute()
const paletteOpen = ref(false)
const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform)
const section = computed(() => route.meta.section)
const title = computed(() => route.meta.title ?? '')
</script>

<template>
  <SidebarProvider>
    <AppSidebar />
    <SidebarInset>
      <header class="flex h-16 shrink-0 items-center gap-2 border-b bg-card transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12">
        <div class="flex flex-1 items-center gap-2 px-4">
          <SidebarTrigger class="-ml-1" />
          <Separator orientation="vertical" class="mr-2 data-[orientation=vertical]:h-4" />
          <Breadcrumb>
            <BreadcrumbList>
              <template v-if="section">
                <BreadcrumbItem class="hidden md:block">
                  <BreadcrumbLink as-child><RouterLink to="/">{{ section }}</RouterLink></BreadcrumbLink>
                </BreadcrumbItem>
                <BreadcrumbSeparator class="hidden md:block" />
              </template>
              <BreadcrumbItem><BreadcrumbPage>{{ title }}</BreadcrumbPage></BreadcrumbItem>
            </BreadcrumbList>
          </Breadcrumb>
          <button
            type="button"
            class="ml-auto flex h-9 w-full max-w-80 min-w-0 items-center gap-2.5 rounded-lg border bg-muted px-3 text-sm text-muted-foreground hover:bg-card"
            @click="paletteOpen = true"
          >
            <Search class="size-4" aria-hidden="true" />
            <span class="truncate">Search pages and actions…</span>
            <kbd class="ml-auto rounded-md border bg-card px-1.5 font-mono text-xs">{{ isMac ? '⌘K' : 'Ctrl K' }}</kbd>
          </button>
          <BalanceChip />
        </div>
      </header>
      <div class="mx-auto flex w-full max-w-[1280px] flex-1 flex-col gap-4 p-6">
        <slot />
      </div>
    </SidebarInset>
    <CommandPalette v-model:open="paletteOpen" />
  </SidebarProvider>
</template>
