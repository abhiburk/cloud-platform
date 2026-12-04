<script setup lang="ts">
import { ref, watch } from 'vue'
import { toast } from 'vue-sonner'

import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { errorMessage } from '@/lib/api'
import { startTask } from '@/lib/tasks'

/** Restarts a network's or VPC's router; with clean up it is made again from scratch (a short outage). */
const props = defineProps<{ what: 'network' | 'VPC'; name: string; restart: (cleanup: boolean) => Promise<unknown> }>()
const open = defineModel<boolean>('open', { required: true })
const cleanup = ref(false)
const busy = ref(false)
watch(open, (o) => { if (o) cleanup.value = false })
async function submit(): Promise<void> {
  busy.value = true
  try {
    await props.restart(cleanup.value)
    startTask(`Restarting ${props.what} ${props.name}`)
    open.value = false
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader><DialogTitle>Restart {{ name }}?</DialogTitle>
        <DialogDescription>Its router restarts and its rules are applied again. Machines keep running; connections through the router may drop for a moment.</DialogDescription></DialogHeader>
      <label class="flex items-start gap-3 rounded-xl border p-3">
        <Checkbox :model-value="cleanup" class="mt-0.5" @update:model-value="(v) => cleanup = v === true" />
        <span class="text-sm"><span class="block font-semibold">Clean up</span><span class="block text-[13px] text-muted-foreground">Make the router again from scratch: fixes a stuck router, with a longer outage{{ what === 'VPC' ? ' for every tier' : '' }}.</span></span>
      </label>
      <DialogFooter>
        <Button type="button" variant="outline" @click="open = false">Cancel</Button>
        <Button :disabled="busy" @click="submit">{{ busy ? 'Restarting…' : 'Restart' }}</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
