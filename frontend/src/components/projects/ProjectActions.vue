<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { MoreHorizontal, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { toast } from 'vue-sonner'

import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { errorMessage } from '@/lib/api'
import { type Project, projectsApi } from '@/lib/projects'
import { useAuth } from '@/stores/auth'

/**
 * Deleting a project: only an empty one, never the default one (the server refuses too). Owners and admins only.
 * A "⋯" menu on cards, a button on the project page; when it can't be deleted, the reason says why.
 */
const props = defineProps<{ project: Project; variant?: 'menu' | 'button' }>()
const auth = useAuth()
const router = useRouter()
const queries = useQueryClient()
const org = computed(() => auth.organization!.id)
const left = computed(() => props.project.resources.machines + props.project.resources.volumes + props.project.resources.networks)
const blocked = computed(() => props.project.is_default ? 'The default project can’t be deleted.'
  : left.value ? `It has ${left.value} ${left.value === 1 ? 'resource' : 'resources'}: destroy or delete them first.` : null)
const confirmOpen = ref(false)
async function remove(): Promise<void> {
  try {
    await projectsApi.destroy(org.value, props.project.id)
    await queries.invalidateQueries({ queryKey: ['projects', org.value] })
    toast.success(`Deleted ${props.project.name}`)
    if (variant.value === 'button') await router.push({ name: 'projects.index' })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const variant = computed(() => props.variant ?? 'menu')
</script>

<template>
  <template v-if="auth.can('organization.update')">
    <Button v-if="variant === 'button'" variant="outline" class="bg-card text-destructive shadow-none hover:text-destructive" :disabled="!!blocked" :title="blocked ?? undefined" @click="confirmOpen = true">
      <Trash2 class="size-4" aria-hidden="true" />Delete
    </Button>
    <DropdownMenu v-else>
      <DropdownMenuTrigger as-child>
        <Button variant="ghost" size="icon" class="relative z-10 size-8" :aria-label="`Actions for ${project.name}`"><MoreHorizontal class="size-4" aria-hidden="true" /></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" class="w-60">
        <DropdownMenuItem class="text-destructive focus:text-destructive" :disabled="!!blocked" @select="confirmOpen = true"><Trash2 class="size-4" aria-hidden="true" />Delete project…</DropdownMenuItem>
        <DropdownMenuLabel v-if="blocked" class="text-[12px] font-normal text-muted-foreground">{{ blocked }}</DropdownMenuLabel>
      </DropdownMenuContent>
    </DropdownMenu>
    <ConfirmDialog v-model:open="confirmOpen" :title="`Delete ${project.name}?`" description="The project is removed for good. It is empty, so nothing else is deleted." confirm="Delete project" destructive @confirmed="remove" />
  </template>
</template>
