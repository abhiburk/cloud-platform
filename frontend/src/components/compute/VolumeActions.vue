<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { Link2, MoreHorizontal, Trash2, Unlink } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ChooseMachineDialog from '@/components/compute/ChooseMachineDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { errorMessage } from '@/lib/api'
import { storageApi, type Volume } from '@/lib/compute'

/** A volume's actions in a "⋯" menu: attach (choose a machine), detach and delete (both confirmed). */
const props = defineProps<{ org: string; volume: Volume }>()
const queries = useQueryClient()

const busy = ref(false)
const can = computed(() => ({ attach: props.volume.status === 'available', detach: props.volume.status === 'attached', delete: props.volume.status === 'available' }))
const refresh = () => queries.invalidateQueries({ queryKey: ['volumes', props.org] })

const attachOpen = ref(false)
const attachError = ref('')
async function attach(machine: string): Promise<void> {
  busy.value = true
  attachError.value = ''
  try {
    await storageApi.attach(props.org, props.volume.id, machine)
    attachOpen.value = false
    await refresh()
    toast.success(`Attaching ${props.volume.name}`)
  } catch (e) {
    attachError.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

const confirming = ref<'detach' | 'delete'>('detach')
const confirmOpen = ref(false)
const ask = (action: 'detach' | 'delete') => { confirming.value = action; confirmOpen.value = true }
const confirmText = computed(() => confirming.value === 'detach'
  ? { title: `Detach ${props.volume.name}?`, description: `${props.volume.virtual_machine?.name ?? 'The machine'} loses access to the disk: unmount it first so nothing is being written. The data stays on the volume, which is still billed.`, label: 'Detach volume', destructive: false }
  : { title: `Delete ${props.volume.name}?`, description: 'The volume and all its data are deleted for good. Its charges stop once it is gone.', label: 'Delete volume', destructive: true })
async function confirmed(): Promise<void> {
  busy.value = true
  try {
    if (confirming.value === 'detach') await storageApi.detach(props.org, props.volume.id)
    else await storageApi.destroy(props.org, props.volume.id)
    await refresh()
    toast.success(`${confirming.value === 'detach' ? 'Detaching' : 'Deleting'} ${props.volume.name}`)
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="volume.kind !== 'boot' && (can.attach || can.detach || can.delete)">
    <DropdownMenu>
      <DropdownMenuTrigger as-child>
        <Button variant="ghost" size="icon" class="relative z-10 size-8" :aria-label="`Actions for ${volume.name}`" :disabled="busy || volume.busy"><MoreHorizontal class="size-4" aria-hidden="true" /></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" class="w-44">
        <DropdownMenuItem v-if="can.attach" @select="attachError = ''; attachOpen = true"><Link2 class="size-4" aria-hidden="true" />Attach…</DropdownMenuItem>
        <DropdownMenuItem v-if="can.detach" @select="ask('detach')"><Unlink class="size-4" aria-hidden="true" />Detach…</DropdownMenuItem>
        <template v-if="can.delete">
          <DropdownMenuSeparator />
          <DropdownMenuItem class="text-destructive focus:text-destructive" @select="ask('delete')"><Trash2 class="size-4" aria-hidden="true" />Delete…</DropdownMenuItem>
        </template>
      </DropdownMenuContent>
    </DropdownMenu>
    <ChooseMachineDialog
      v-model:open="attachOpen"
      :org="org"
      :region-id="volume.region.id"
      :title="`Attach ${volume.name}`"
      description="It appears as a new disk on the machine. Format and mount it the first time you use it."
      confirm="Attach"
      :busy="busy"
      :error="attachError"
      @chosen="attach"
    />
    <ConfirmDialog v-model:open="confirmOpen" :title="confirmText.title" :description="confirmText.description" :confirm="confirmText.label" :destructive="confirmText.destructive" @confirmed="confirmed" />
  </div>
</template>
