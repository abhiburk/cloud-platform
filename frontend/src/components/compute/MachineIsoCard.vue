<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Disc3 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage } from '@/lib/api'
import { isoApi, type Machine } from '@/lib/compute'

/** The machine's CD drive: one of the region's offered ISOs (installers, rescue media). Free. */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['machine-isos', props.org, props.machine.id])
const { data } = useQuery({ queryKey: key, queryFn: () => isoApi.list(props.org, props.machine.id),
  refetchInterval: (q) => (['attaching', 'detaching'].includes(q.state.data?.attached?.status ?? '') ? 4000 : false) })
const chosen = ref('')
const busy = ref(false)
const ejecting = ref(false)
const usable = computed(() => ['running', 'stopped'].includes(props.machine.status) && !props.machine.busy)

async function run(fn: () => Promise<unknown>, done: string) {
  busy.value = true
  try {
    await fn()
    toast.success(done)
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
  <section v-if="data && (data.offered.length || data.attached)" class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="CD drive" hint="Attach an ISO from the library to install or rescue the machine: restart it to boot from the ISO, or mount it while it runs." />
    <div v-if="data.attached" class="flex flex-wrap items-center gap-3 text-sm">
      <Disc3 class="size-5 text-primary" aria-hidden="true" />
      <span class="flex-1 font-semibold">{{ data.attached.name ?? 'ISO' }}</span>
      <span :class="data.attached.status === 'failed' ? 'text-destructive' : 'text-muted-foreground'" :title="data.attached.failure_message ?? undefined">{{ statusText[data.attached.status] }}</span>
      <Button v-if="canManage && data.attached.status === 'attached'" size="sm" variant="outline" class="bg-card shadow-none" :disabled="busy || !usable"
        @click="ejecting = true">Eject</Button>
    </div>
    <div v-if="canManage && (!data.attached || data.attached.status === 'failed')" class="flex flex-wrap items-center gap-2">
      <Select v-model="chosen">
        <SelectTrigger class="h-10 w-full sm:w-80" aria-label="ISO to attach"><SelectValue placeholder="Choose an ISO" /></SelectTrigger>
        <SelectContent><SelectItem v-for="i in data.offered" :key="i.id" :value="i.id">{{ i.name }}</SelectItem></SelectContent>
      </Select>
      <Button :disabled="!chosen || busy || !usable" @click="run(() => isoApi.attach(org, machine.id, chosen), 'Attaching the ISO.')">Attach</Button>
    </div>
    <ConfirmDialog v-model:open="ejecting" title="Eject the ISO?" description="The machine loses the disc in its drive. Anything running from it stops working." confirm="Eject ISO"
      @confirmed="run(() => isoApi.detach(org, machine.id), 'Ejecting the ISO.')" />
  </section>
</template>
