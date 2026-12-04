<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Disc3 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ChargeRows from '@/components/billing/ChargeRows.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { errorMessage } from '@/lib/api'
import { isoApi, type Machine } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/** The machine's CD drive: one of the region's offered ISOs (installers, rescue media). Free. */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['machine-isos', props.org, props.machine.id])
const { data } = useQuery({ queryKey: key, queryFn: () => isoApi.list(props.org, props.machine.id),
  refetchInterval: (q) => (['attaching', 'detaching'].includes(q.state.data?.attached?.status ?? '') ? 4000 : false) })
const chosen = ref('')
const busy = ref(false)
const ejecting = ref(false)
const picking = ref(false)
const usable = computed(() => ['running', 'stopped'].includes(props.machine.status) && !props.machine.busy)

async function run(fn: () => Promise<unknown>, done: string) {
  busy.value = true
  try {
    await fn()
    startTask(done, 'machine_iso')
    chosen.value = ''
    await Promise.all([queryClient.invalidateQueries({ queryKey: key.value }), queryClient.invalidateQueries({ queryKey: ['machine'] })])
  } catch (e) {
    toast.error(errorMessage(e))
  } finally {
    busy.value = false
  }
}
const statusText: Record<string, string> = { attaching: 'Attaching…', attached: 'In the drive', detaching: 'Ejecting…', failed: 'Failed' }
</script>

<template>
  <section v-if="data && (data.offered.length || data.attached)" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="CD drive" hint="Attach an ISO from the library to install or rescue the machine: restart it to boot from the disc, or mount it while it runs." />
    <!-- The drive: empty, or the disc in it. -->
    <div class="flex flex-wrap items-center gap-4 rounded-2xl border border-dashed p-4" :class="data.attached ? 'border-solid bg-muted/30' : ''">
      <span class="flex size-11 shrink-0 items-center justify-center rounded-xl" :class="data.attached ? 'bg-secondary text-primary' : 'bg-muted text-muted-foreground'">
        <Disc3 class="size-5" :class="data.attached?.status === 'attaching' || data.attached?.status === 'detaching' ? 'animate-spin motion-reduce:animate-none' : ''" aria-hidden="true" />
      </span>
      <div class="min-w-0 flex-1 basis-[calc(100%-3.5rem)] sm:basis-0">
        <p class="truncate font-semibold">{{ data.attached ? data.attached.name ?? 'ISO' : 'Empty drive' }}</p>
        <p class="text-[13px]" :class="data.attached?.status === 'failed' ? 'text-destructive' : 'text-muted-foreground'">
          {{ data.attached ? (data.attached.status === 'failed' ? `Couldn't attach: ${data.attached.failure_message ?? 'the cloud reported an error'}` : statusText[data.attached.status]) : `${data.offered.length} ${data.offered.length === 1 ? 'ISO' : 'ISOs'} in the library` }}
        </p>
      </div>
      <template v-if="canManage">
        <Button v-if="data.attached?.status === 'attached'" size="sm" variant="outline" class="bg-card shadow-none" :disabled="busy || !usable" @click="ejecting = true">Eject</Button>
        <Button v-else-if="!data.attached || data.attached.status === 'failed'" size="sm" variant="outline" class="bg-card shadow-none" :disabled="busy || !usable || !data.offered.length"
          :title="usable ? undefined : 'The machine must be running or stopped'" @click="chosen = ''; picking = true"><Disc3 class="size-4" aria-hidden="true" />Attach ISO</Button>
      </template>
    </div>

    <Dialog v-model:open="picking">
      <DialogContent class="sm:max-w-lg">
        <DialogHeader><DialogTitle>Attach an ISO to {{ machine.name }}</DialogTitle><DialogDescription>Pick a disc from the library. Restart the machine to boot from it.</DialogDescription></DialogHeader>
        <div role="radiogroup" aria-label="ISO" class="flex max-h-[320px] flex-col gap-2 overflow-y-auto">
          <label v-for="i in data.offered" :key="i.id" class="flex cursor-pointer items-center gap-3 rounded-2xl border p-3 text-sm transition-colors"
            :class="chosen === i.id ? 'border-primary bg-primary/5' : 'hover:border-primary/40'">
            <input v-model="chosen" type="radio" name="iso" :value="i.id" class="accent-primary" />
            <Disc3 class="size-4 text-muted-foreground" aria-hidden="true" />
            <span class="min-w-0 flex-1"><span class="block truncate font-semibold">{{ i.name }}</span><span v-if="i.os" class="block text-[12.5px] text-muted-foreground">{{ i.os }}</span></span>
            <span class="rounded-full bg-muted px-2 py-0.5 text-[11.5px] font-semibold text-muted-foreground">{{ i.bootable ? 'Bootable' : 'Data disc' }}</span>
          </label>
        </div>
        <ChargeRows :rows="[{ label: 'Price', value: 'No charge', strong: true }]" />
        <DialogFooter>
          <Button variant="outline" @click="picking = false">Cancel</Button>
          <Button :disabled="!chosen || busy" @click="picking = false; run(() => isoApi.attach(org, machine.id, chosen), 'Attaching the ISO.')">Attach ISO</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    <ConfirmDialog v-model:open="ejecting" title="Eject the ISO?" description="The machine loses the disc in its drive. Anything running from it stops working." confirm="Eject ISO"
      @confirmed="run(() => isoApi.detach(org, machine.id), 'Detaching the ISO.')" />
  </section>
</template>
