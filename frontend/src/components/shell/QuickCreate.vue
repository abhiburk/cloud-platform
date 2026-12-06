<script setup lang="ts">
import { Archive, Boxes, Camera, FolderPlus, HardDrive, KeyRound, Layers, Network, Plus, Server } from 'lucide-vue-next'
import { computed } from 'vue'
import { RouterLink, type RouteLocationRaw } from 'vue-router'

import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { useAuth } from '@/stores/auth'

/**
 * Create anything from anywhere: a "Create" menu in the top bar on wider screens (`variant` bar), a round "+" button at
 * the bottom right on phones (`variant` fab), where the top bar has no room. Only for roles that can create.
 */
defineProps<{ variant: 'bar' | 'fab' }>()
const auth = useAuth()
const closing = computed(() => !!auth.organization?.closes_at)
type Item = { label: string; hint?: string; icon: typeof Server; to: RouteLocationRaw; /** shown only while this cloud service is offered */ service?: string }
const offered = (i: Item) => !i.service || (auth.user?.offered_services ?? []).includes(i.service)
const items = computed(() => ([
  { label: 'Virtual machine', hint: 'A server with its disk and address', icon: Server, to: { name: 'virtual-machines.create' }, service: 'virtual_machines' },
  { label: 'Kubernetes cluster', hint: 'Managed Kubernetes with its nodes', icon: Boxes, to: { name: 'kubernetes.create' }, service: 'kubernetes' },
  { label: 'Volume', hint: 'Extra storage for a machine', icon: HardDrive, to: { name: 'volumes.create' }, service: 'volumes' },
  { label: 'Network', hint: 'A private network with its router', icon: Network, to: { name: 'networks.create' }, service: 'isolated_networks' },
  { label: 'Snapshot', hint: 'A copy of a machine or volume', icon: Camera, to: { name: 'snapshots.index', query: { take: '1' } }, service: 'vm_snapshots' },
] as Item[]).filter(offered))
const more = computed(() => ([
  { label: 'Autoscale group', icon: Layers, to: { name: 'autoscale.create' }, service: 'load_balancers' },
  { label: 'Bucket', icon: Archive, to: { name: 'buckets.create' }, service: 'object_storage' },
  { label: 'SSH key', icon: KeyRound, to: { name: 'ssh-keys.index', query: { add: '1' } }, service: 'ssh_keys' },
  { label: 'Project', icon: FolderPlus, to: { name: 'projects.create' } },
] as Item[]).filter(offered))
</script>

<template>
  <DropdownMenu v-if="auth.can('resources.manage') && !closing">
    <DropdownMenuTrigger as-child>
      <Button v-if="variant === 'bar'" class="shadow-none"><Plus class="size-4" aria-hidden="true" />Create</Button>
      <Button v-else size="icon" class="fixed right-4 bottom-5 z-40 size-14 rounded-full shadow-lg" aria-label="Create"><Plus class="size-6" aria-hidden="true" /></Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent :align="variant === 'bar' ? 'end' : 'end'" :side="variant === 'bar' ? 'bottom' : 'top'" class="w-72">
      <DropdownMenuLabel class="text-xs text-muted-foreground">Create</DropdownMenuLabel>
      <DropdownMenuItem v-for="i in items" :key="i.label" as-child class="items-start py-2">
        <RouterLink :to="i.to"><component :is="i.icon" class="mt-0.5 size-4" aria-hidden="true" /><span><span class="block font-medium">{{ i.label }}</span><span class="block text-xs text-muted-foreground">{{ i.hint }}</span></span></RouterLink>
      </DropdownMenuItem>
      <DropdownMenuSeparator />
      <DropdownMenuItem v-for="i in more" :key="i.label" as-child>
        <RouterLink :to="i.to"><component :is="i.icon" class="size-4" aria-hidden="true" />{{ i.label }}</RouterLink>
      </DropdownMenuItem>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
