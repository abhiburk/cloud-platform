<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { Expand, Link2, MoreHorizontal, Trash2, Unlink } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ChooseMachineDialog from '@/components/compute/ChooseMachineDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { storageApi, type Volume } from '@/lib/compute'

/** A volume's actions in a "⋯" menu: grow, attach (choose a machine), detach and delete (both confirmed). A boot disk can only grow. */
const props = defineProps<{ org: string; volume: Volume }>()
const queries = useQueryClient()

const busy = ref(false)
const boot = computed(() => props.volume.kind === 'boot')
const can = computed(() => ({ grow: ['available', 'attached'].includes(props.volume.status), attach: !boot.value && props.volume.status === 'available',
  detach: !boot.value && props.volume.status === 'attached', delete: !boot.value && props.volume.status === 'available' }))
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

// Grow: a larger size, never smaller (CloudStack resizeVolume). The file system is extended inside the machine.
const growOpen = ref(false)
const growTo = ref(0)
const growError = ref('')
function openGrow(): void { growTo.value = props.volume.size_gb + 10; growError.value = ''; growOpen.value = true }
async function grow(): Promise<void> {
  busy.value = true
  growError.value = ''
  try {
    await storageApi.grow(props.org, props.volume.id, growTo.value)
    growOpen.value = false
    await refresh()
    await queries.invalidateQueries({ queryKey: ['machine', props.org] })
    toast.success(`Growing ${props.volume.name} to ${growTo.value} GB`)
  } catch (e) {
    growError.value = fieldErrors(e)?.size_gb ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}

const confirming = ref<'detach' | 'delete'>('detach')
const confirmOpen = ref(false)
const ask = (action: 'detach' | 'delete') => { confirming.value = action; confirmOpen.value = true }
const confirmText = computed(() => confirming.value === 'detach'
  ? { title: `Detach ${props.volume.name}?`, description: `${props.volume.virtual_machine?.name ?? 'The machine'} loses access to the disk: unmount it first so nothing is being written. The data stays on the volume, which is still billed.`, label: 'Detach volume', destructive: false }
  : { title: `Delete ${props.volume.name}?`, description: `The volume and all its data are deleted for good. Its charges stop once it is gone.${props.volume.paid_monthly ? ' It is paid monthly for a year: deleting it now ends that year early, and leaving early may cost the remaining instalments.' : ''}`, label: 'Delete volume', destructive: true })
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
  <div v-if="can.grow || can.attach || can.detach || can.delete">
    <DropdownMenu>
      <DropdownMenuTrigger as-child>
        <Button variant="ghost" size="icon" class="relative z-10 size-8" :aria-label="`Actions for ${volume.name}`" :disabled="busy || volume.busy"><MoreHorizontal class="size-4" aria-hidden="true" /></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" class="w-44">
        <DropdownMenuItem v-if="can.grow" @select="openGrow"><Expand class="size-4" aria-hidden="true" />Grow…</DropdownMenuItem>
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
      :project-id="volume.project.id"
      :title="`Attach ${volume.name}`"
      description="It appears as a new disk on the machine. Format and mount it the first time you use it."
      confirm="Attach"
      :busy="busy"
      :error="attachError"
      @chosen="attach"
    />
    <Dialog v-model:open="growOpen">
      <DialogContent class="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Grow {{ volume.name }}</DialogTitle>
          <DialogDescription>A disk can grow but never shrink. Billing follows the new size. Afterwards, extend the file system inside the machine{{ boot ? ' (most Linux images do this at the next boot)' : '' }}.</DialogDescription>
        </DialogHeader>
        <div class="flex items-center gap-3">
          <label for="grow-size" class="text-sm">New size</label>
          <Input id="grow-size" v-model.number="growTo" type="number" :min="volume.size_gb + 1" max="2000" step="10" class="h-10 w-28 font-mono" :aria-invalid="!!growError" />
          <span class="text-sm text-muted-foreground">GB (now {{ volume.size_gb }} GB)</span>
        </div>
        <p v-if="growError" class="text-sm text-destructive">{{ growError }}</p>
        <DialogFooter>
          <Button variant="outline" @click="growOpen = false">Cancel</Button>
          <Button :disabled="busy || growTo <= volume.size_gb" @click="grow">{{ busy ? 'Growing…' : `Grow to ${growTo} GB` }}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <ConfirmDialog v-model:open="confirmOpen" :title="confirmText.title" :description="confirmText.description" :confirm="confirmText.label" :destructive="confirmText.destructive" @confirmed="confirmed" />
  </div>
</template>
