<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { Building2, ChevronsUpDown, Plus } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { SidebarMenu, SidebarMenuButton, SidebarMenuItem, useSidebar } from '@/components/ui/sidebar'
import { api, errorMessage } from '@/lib/api'
import { roles } from '@/lib/roles'
import { useAuth, type Organization } from '@/stores/auth'

// shadcn-vue sidebar-07's TeamSwitcher, for organizations.
const { isMobile } = useSidebar()
const auth = useAuth()
const router = useRouter()
const current = computed(() => auth.organization)

const { data: organizations } = useQuery({
  queryKey: ['organizations'],
  queryFn: async () => (await api.get<{ data: Organization[] }>('/api/v1/organizations')).data.data,
})

async function choose(organization: Organization): Promise<void> {
  if (organization.id === current.value?.id) return
  try {
    await auth.switchOrganization(organization.id)
    await router.push('/')
    toast.success(`Switched to ${organization.name}`)
  } catch (error) {
    toast.error(errorMessage(error))
  }
}
</script>

<template>
  <SidebarMenu>
    <SidebarMenuItem>
      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <SidebarMenuButton size="lg" class="data-[state=open]:bg-sidebar-accent data-[state=open]:text-sidebar-accent-foreground">
            <div class="flex aspect-square size-8 items-center justify-center rounded-lg bg-sidebar-primary text-sidebar-primary-foreground">
              <Building2 class="size-4" aria-hidden="true" />
            </div>
            <div class="grid flex-1 text-left text-sm leading-tight">
              <span class="truncate font-medium">{{ current?.name ?? 'No organization' }}</span>
              <span class="truncate text-xs">{{ current ? `${roles[current.role].label}${current.account_number ? ` · ${current.account_number}` : ''}` : 'Create one to start' }}</span>
            </div>
            <ChevronsUpDown class="ml-auto" />
          </SidebarMenuButton>
        </DropdownMenuTrigger>
        <DropdownMenuContent class="w-(--reka-dropdown-menu-trigger-width) min-w-56 rounded-lg" align="start" :side="isMobile ? 'bottom' : 'right'" :side-offset="4">
          <DropdownMenuLabel class="text-xs text-muted-foreground">Organizations</DropdownMenuLabel>
          <DropdownMenuItem v-for="org in organizations ?? []" :key="org.id" class="gap-2 p-2" @select="choose(org)">
            <div class="flex size-6 items-center justify-center rounded-sm border"><Building2 class="size-3.5 shrink-0" aria-hidden="true" /></div>
            <span class="flex-1 truncate">{{ org.name }}</span>
            <span class="text-xs text-muted-foreground">{{ roles[org.role].label }}</span>
          </DropdownMenuItem>
          <DropdownMenuSeparator />
          <DropdownMenuItem class="gap-2 p-2" as-child>
            <RouterLink :to="{ name: 'organizations.create' }">
              <div class="flex size-6 items-center justify-center rounded-md border bg-transparent"><Plus class="size-4" aria-hidden="true" /></div>
              <div class="font-medium text-muted-foreground">Create organization</div>
            </RouterLink>
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </SidebarMenuItem>
  </SidebarMenu>
</template>
