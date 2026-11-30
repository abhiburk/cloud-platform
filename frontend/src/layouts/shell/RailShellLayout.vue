<script setup lang="ts">
import { useStorage } from '@vueuse/core'
import { CreditCard, HardDrive, LayoutGrid, LogOut, Network, PanelLeft, Server, Settings, ShieldCheck, Users } from 'lucide-vue-next'
import type { Component } from 'vue'
import { computed } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'

import BrandMark from '@/components/brand/BrandMark.vue'
import { Avatar, AvatarFallback } from '@/components/ui/avatar'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip'
import { useAuth } from '@/stores/auth'

interface NavItem { label: string; icon: Component; to?: string }
interface NavGroup { heading?: string; items: NavItem[] }

// Items without a route arrive in later slices; they show as "coming soon" instead of linking nowhere.
const groups: NavGroup[] = [
  { items: [{ label: 'Dashboard', icon: LayoutGrid, to: '/' }] },
  { heading: 'Compute', items: [{ label: 'Machines', icon: Server }, { label: 'Volumes', icon: HardDrive }, { label: 'Networking', icon: Network }] },
  { heading: 'Billing', items: [{ label: 'Billing', icon: CreditCard }] },
  { heading: 'Organization', items: [{ label: 'Team', icon: Users }, { label: 'Settings', icon: Settings }] },
]

const collapsed = useStorage('shell.rail.collapsed', false)
const route = useRoute()
const router = useRouter()
const auth = useAuth()

const initials = computed(() => (auth.user?.name ?? '?').split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase())
const isActive = (to?: string) => to !== undefined && route.path === to

async function signOut(): Promise<void> {
  await auth.signOut()
  await router.push({ name: 'sign-in' })
}
</script>

<template>
  <TooltipProvider :delay-duration="200">
    <div class="flex min-h-svh bg-background">
      <aside
        class="sticky top-0 flex h-svh shrink-0 flex-col bg-sidebar px-3 py-4 text-sidebar-foreground transition-[width] duration-200"
        :class="collapsed ? 'w-[72px]' : 'w-[232px]'"
      >
        <RouterLink to="/" class="mb-4 flex h-10 items-center px-1.5" :aria-label="collapsed ? 'Dashboard' : undefined">
          <BrandMark :show-name="!collapsed" inverse />
        </RouterLink>

        <nav aria-label="Main" class="flex flex-1 flex-col gap-0.5 overflow-y-auto">
          <template v-for="(group, g) in groups" :key="g">
            <template v-if="group.heading">
              <p v-if="!collapsed" class="px-3 pt-4 pb-1.5 text-[11px] tracking-[0.08em] text-sidebar-foreground/70 uppercase">{{ group.heading }}</p>
              <div v-else class="mx-2 my-2.5 h-px bg-sidebar-border" />
            </template>
            <Tooltip v-for="item in group.items" :key="item.label" :disabled="!collapsed && item.to !== undefined">
              <TooltipTrigger as-child>
                <RouterLink
                  v-if="item.to"
                  :to="item.to"
                  class="flex h-[42px] items-center gap-3 rounded-[11px] text-sm font-medium transition-colors hover:text-white"
                  :class="[collapsed ? 'justify-center' : 'px-3', isActive(item.to) ? 'bg-sidebar-accent text-sidebar-accent-foreground' : '']"
                  :aria-current="isActive(item.to) ? 'page' : undefined"
                  :aria-label="collapsed ? item.label : undefined"
                >
                  <component :is="item.icon" class="size-[19px] shrink-0" aria-hidden="true" />
                  <span v-if="!collapsed" class="truncate">{{ item.label }}</span>
                </RouterLink>
                <span
                  v-else
                  role="link"
                  aria-disabled="true"
                  tabindex="0"
                  :aria-label="`${item.label} (coming soon)`"
                  class="flex h-[42px] cursor-not-allowed items-center gap-3 rounded-[11px] text-sm font-medium opacity-55"
                  :class="collapsed ? 'justify-center' : 'px-3'"
                >
                  <component :is="item.icon" class="size-[19px] shrink-0" aria-hidden="true" />
                  <span v-if="!collapsed" class="truncate">{{ item.label }}</span>
                </span>
              </TooltipTrigger>
              <TooltipContent side="right">{{ item.to ? item.label : `${item.label} · coming soon` }}</TooltipContent>
            </Tooltip>
          </template>
        </nav>

        <button
          type="button"
          class="mt-2 flex h-10 items-center gap-2.5 rounded-[10px] px-2.5 text-sm hover:text-white"
          :aria-expanded="!collapsed"
          :aria-label="collapsed ? 'Expand menu' : 'Collapse menu'"
          @click="collapsed = !collapsed"
        >
          <PanelLeft class="size-[18px] shrink-0" aria-hidden="true" />
          <span v-if="!collapsed">Collapse menu</span>
        </button>
      </aside>

      <div class="flex min-w-0 flex-1 flex-col">
        <header class="flex flex-wrap items-center gap-3 border-b bg-card px-7 py-3">
          <slot name="header" />
          <div class="ml-auto flex items-center gap-2.5">
            <DropdownMenu>
              <DropdownMenuTrigger class="rounded-xl focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:outline-none" aria-label="Account menu">
                <Avatar class="size-10 rounded-xl">
                  <AvatarFallback class="rounded-xl bg-secondary font-bold text-secondary-foreground">{{ initials }}</AvatarFallback>
                </Avatar>
              </DropdownMenuTrigger>
              <DropdownMenuContent align="end" class="w-60">
                <DropdownMenuLabel class="font-normal">
                  <p class="font-semibold">{{ auth.user?.name }}</p>
                  <p class="truncate text-xs text-muted-foreground">{{ auth.user?.email }}</p>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                <DropdownMenuItem as-child>
                  <RouterLink :to="{ name: 'security' }"><ShieldCheck aria-hidden="true" />Security</RouterLink>
                </DropdownMenuItem>
                <DropdownMenuItem @select="signOut"><LogOut aria-hidden="true" />Sign out</DropdownMenuItem>
              </DropdownMenuContent>
            </DropdownMenu>
          </div>
        </header>
        <main class="mx-auto w-full max-w-[1280px] flex-1 p-7">
          <slot />
        </main>
      </div>
    </div>
  </TooltipProvider>
</template>
