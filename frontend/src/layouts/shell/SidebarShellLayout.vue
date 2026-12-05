<script setup lang="ts">
import { computed, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

import AccountStatusBanner from '@/components/billing/AccountStatusBanner.vue'
import AnnouncementBanner from '@/components/notifications/AnnouncementBanner.vue'
import StaffSessionBanner from '@/components/shell/StaffSessionBanner.vue'
import BalanceChip from '@/components/billing/BalanceChip.vue'
import NotificationBell from '@/components/notifications/NotificationBell.vue'
import TaskIndicator from '@/components/shell/TaskIndicator.vue'
import TasksButton from '@/components/shell/TasksButton.vue'
import QuickCreate from '@/components/shell/QuickCreate.vue'
import CommandPalette from '@/components/layout/CommandPalette.vue'
import AppSidebar from '@/components/shell/AppSidebar.vue'
import ProjectSwitcher from '@/components/shell/ProjectSwitcher.vue'
import { Breadcrumb, BreadcrumbItem, BreadcrumbLink, BreadcrumbList, BreadcrumbPage, BreadcrumbSeparator } from '@/components/ui/breadcrumb'
import { Separator } from '@/components/ui/separator'
import { SidebarInset, SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar'
import { dateText } from '@/lib/dates'
import { useAuth } from '@/stores/auth'

// Layout of shadcn-vue's "sidebar-07" block: icon-collapsible sidebar + inset page with a breadcrumb header.
const route = useRoute()
const auth = useAuth()
const paletteOpen = ref(false)
const section = computed(() => route.meta.section)
const title = computed(() => route.meta.title ?? '')
const projectScoped = computed(() => !['Billing', 'Organization', 'Account'].includes(String(route.meta.section ?? '')) || route.name === 'projects.index' || String(route.name ?? '').startsWith('projects.'))
</script>

<template>
  <SidebarProvider>
    <AppSidebar @search="paletteOpen = true" />
    <SidebarInset class="min-w-0">
      <header class="flex h-16 shrink-0 items-center gap-2 border-b bg-card transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12">
        <div class="flex min-w-0 flex-1 items-center gap-2 px-4">
          <SidebarTrigger class="-ml-1" />
          <Separator orientation="vertical" class="mr-2 data-[orientation=vertical]:h-4" />
          <Breadcrumb class="min-w-0">
            <BreadcrumbList>
              <!-- Projects only group resources: billing, the organization and your account are the same whichever is picked. -->
              <template v-if="projectScoped">
                <BreadcrumbItem><ProjectSwitcher /></BreadcrumbItem>
                <BreadcrumbSeparator class="hidden sm:block" />
              </template>
              <BreadcrumbItem v-else class="min-w-0 max-w-[36vw] font-semibold text-foreground sm:max-w-56"><span class="block min-w-0 truncate">{{ auth.organization?.name }}</span></BreadcrumbItem>
              <BreadcrumbSeparator v-if="!projectScoped" class="hidden sm:block" />
              <template v-if="section">
                <BreadcrumbItem class="hidden md:block">
                  <BreadcrumbLink as-child><RouterLink to="/">{{ section }}</RouterLink></BreadcrumbLink>
                </BreadcrumbItem>
                <BreadcrumbSeparator class="hidden md:block" />
              </template>
              <BreadcrumbItem class="hidden sm:inline-flex"><BreadcrumbPage>{{ title }}</BreadcrumbPage></BreadcrumbItem>
            </BreadcrumbList>
          </Breadcrumb>
          <div class="ml-auto flex shrink-0 items-center gap-2"><span class="hidden md:inline-flex"><QuickCreate variant="bar" /></span><TasksButton /><NotificationBell /><BalanceChip /></div>
        </div>
      </header>
      <!-- Phones: no room in the top bar, so creating is a round button at the bottom right. -->
      <span class="md:hidden"><QuickCreate variant="fab" /></span>
      <div class="mx-auto flex w-full max-w-[1280px] flex-1 flex-col gap-4 p-6 max-md:pb-24">
        <!-- While the organization is being closed: on every page, with the way to keep it open (owner). -->
        <div v-if="auth.organization?.closes_at" role="status" class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-2xl border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive">
          <span class="font-semibold">{{ auth.organization.name }} closes on {{ dateText(auth.organization.closes_at) }}.</span>
          <span>Nothing new can be created until then.</span>
          <RouterLink v-if="auth.can('organization.transfer')" :to="{ name: 'organization-settings', params: { tab: 'close' } }" class="ml-auto font-semibold underline">Keep it open</RouterLink>
        </div>
        <StaffSessionBanner />
        <AnnouncementBanner />
        <AccountStatusBanner />
        <slot />
      </div>
      <TaskIndicator />
    </SidebarInset>
    <CommandPalette v-model:open="paletteOpen" />
  </SidebarProvider>
</template>
