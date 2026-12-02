<script setup lang="ts">
import { ChevronsUpDown, Layers, Plus, Settings2 } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import ProjectIcon from '@/components/projects/ProjectIcon.vue'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { errorMessage } from '@/lib/api'
import { useProjects } from '@/lib/projects'
import { useAuth } from '@/stores/auth'

/**
 * The project you work in, first in the top bar's breadcrumb (as Google Cloud and Vercel do): resource lists and new
 * resources follow it. "All projects" shows everything.
 */
const auth = useAuth()
const org = computed(() => auth.organization?.id)
const { projects, current, currentId, choose } = useProjects(org)

async function pick(id: string | null, name: string): Promise<void> {
  try {
    await choose(id)
    toast.success(id ? `Working in ${name}` : 'Showing all projects')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <DropdownMenu v-if="org">
    <DropdownMenuTrigger as-child>
      <Button variant="ghost" size="sm" class="h-8 max-w-[38vw] gap-2 px-2 font-semibold sm:max-w-56" :aria-label="`Project: ${current?.name ?? 'All projects'}. Change project`">
        <ProjectIcon v-if="current" :icon="current.icon" :color="current.color" :image="current.icon_url" size="sm" />
        <Layers v-else class="size-4 text-muted-foreground" aria-hidden="true" />
        <span class="truncate">{{ current?.name ?? 'All projects' }}</span>
        <ChevronsUpDown class="size-3.5 text-muted-foreground" aria-hidden="true" />
      </Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent class="w-64" align="start">
      <DropdownMenuLabel class="text-xs text-muted-foreground">Projects</DropdownMenuLabel>
      <DropdownMenuItem v-for="p in projects" :key="p.id" class="gap-2" @select="pick(p.id, p.name)">
        <ProjectIcon :icon="p.icon" :color="p.color" :image="p.icon_url" size="sm" />
        <span class="flex-1 truncate">{{ p.name }}</span>
        <span v-if="p.id === currentId" class="text-xs text-primary">current</span>
      </DropdownMenuItem>
      <DropdownMenuItem class="gap-2" @select="pick(null, '')"><Layers class="size-4" aria-hidden="true" /><span class="flex-1">All projects</span><span v-if="!currentId" class="text-xs text-primary">current</span></DropdownMenuItem>
      <DropdownMenuSeparator />
      <DropdownMenuItem v-if="auth.can('resources.manage')" as-child><RouterLink :to="{ name: 'projects.create' }"><Plus class="size-4" aria-hidden="true" />New project</RouterLink></DropdownMenuItem>
      <DropdownMenuItem as-child><RouterLink :to="{ name: 'projects.index' }"><Settings2 class="size-4" aria-hidden="true" />Manage projects</RouterLink></DropdownMenuItem>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
