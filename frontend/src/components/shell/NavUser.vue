<script setup lang="ts">
import { Activity, ChevronsUpDown, LogOut, Monitor, Moon, Sun, UserRound } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink, useRouter } from 'vue-router'

import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar'
import { DropdownMenu, DropdownMenuContent, DropdownMenuGroup, DropdownMenuItem, DropdownMenuLabel, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { SidebarMenu, SidebarMenuButton, SidebarMenuItem, useSidebar } from '@/components/ui/sidebar'
import { colorMode } from '@/lib/theme'
import { useAuth } from '@/stores/auth'
import { useSite } from '@/stores/site'

const { isMobile } = useSidebar()
const auth = useAuth()
const site = useSite()
const router = useRouter()
const initials = computed(() => (auth.user?.name ?? '?').split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase())

async function signOut(): Promise<void> {
  await auth.signOut()
  await router.push({ name: 'sign-in' })
}
</script>

<template>
  <SidebarMenu>
    <SidebarMenuItem>
      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <SidebarMenuButton size="lg" class="data-[state=open]:bg-sidebar-accent data-[state=open]:text-sidebar-accent-foreground">
            <Avatar class="h-8 w-8 rounded-lg">
              <AvatarImage v-if="auth.user?.avatar_url" :src="auth.user.avatar_url" alt="" />
              <AvatarFallback class="rounded-lg bg-sidebar-primary font-medium text-sidebar-primary-foreground">{{ initials }}</AvatarFallback>
            </Avatar>
            <div class="grid flex-1 text-left text-sm leading-tight">
              <span class="truncate font-medium">{{ auth.user?.name }}</span>
              <span class="truncate text-xs">{{ auth.user?.email }}</span>
            </div>
            <ChevronsUpDown class="ml-auto size-4" />
          </SidebarMenuButton>
        </DropdownMenuTrigger>
        <DropdownMenuContent class="w-(--reka-dropdown-menu-trigger-width) min-w-56 rounded-lg" :side="isMobile ? 'bottom' : 'right'" align="end" :side-offset="4">
          <DropdownMenuLabel class="p-0 font-normal">
            <div class="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
              <Avatar class="size-8 rounded-lg"><AvatarImage v-if="auth.user?.avatar_url" :src="auth.user.avatar_url" alt="" /><AvatarFallback class="rounded-lg bg-secondary font-medium text-secondary-foreground">{{ initials }}</AvatarFallback></Avatar>
              <div class="grid flex-1 text-left text-sm leading-tight">
                <span class="truncate font-semibold">{{ auth.user?.name }}</span>
                <span class="truncate text-xs text-muted-foreground">{{ auth.user?.email }}</span>
              </div>
            </div>
          </DropdownMenuLabel>
          <DropdownMenuSeparator />
          <DropdownMenuGroup>
            <DropdownMenuItem as-child><RouterLink :to="{ name: 'account' }"><UserRound />Account settings</RouterLink></DropdownMenuItem>
            <DropdownMenuItem v-if="site.brand.status_page_url" as-child><a :href="site.brand.status_page_url" target="_blank" rel="noopener"><Activity />Service status</a></DropdownMenuItem>
          </DropdownMenuGroup>
          <DropdownMenuSeparator />
          <DropdownMenuLabel class="text-xs font-normal text-muted-foreground">Theme</DropdownMenuLabel>
          <DropdownMenuRadioGroup v-model="colorMode">
            <DropdownMenuRadioItem value="light" @select.prevent><Sun />Light</DropdownMenuRadioItem>
            <DropdownMenuRadioItem value="dark" @select.prevent><Moon />Dark</DropdownMenuRadioItem>
            <DropdownMenuRadioItem value="auto" @select.prevent><Monitor />Same as my device</DropdownMenuRadioItem>
          </DropdownMenuRadioGroup>
          <DropdownMenuSeparator />
          <DropdownMenuItem @select="signOut"><LogOut />Sign out</DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </SidebarMenuItem>
  </SidebarMenu>
</template>
