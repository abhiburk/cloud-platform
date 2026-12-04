<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'

import ChargeRows from '@/components/billing/ChargeRows.vue'
import FormField from '@/components/forms/FormField.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, rateText, type ChargeRow, type Machine } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/**
 * Reinstall a machine from another image (CloudStack's restoreVirtualMachine): the boot disk starts over; data volumes,
 * address and size stay. When the licence changes, what is billed changes with it (shown before confirming).
 */
const props = defineProps<{ org: string; machine: Machine }>()
const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ updated: [machine: Machine] }>()
const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', props.org]), queryFn: () => computeApi.catalog(props.org), enabled: open })
const images = computed(() => (catalog.value?.images ?? []).flatMap((i) => {
  const here = i.regions.find((r) => r.region_id === props.machine.region.id)
  // Another image only: reinstalling the same one is not offered here.
  return here && here.image_id !== props.machine.image.id ? [{ ...i, id: here.image_id }] : []
}))
const chosen = ref('')
const confirmName = ref('')
const error = ref('')
const busy = ref(false)
watch(open, (o) => { if (o) { chosen.value = ''; confirmName.value = ''; error.value = '' } })
const image = computed(() => images.value.find((i) => i.id === chosen.value) ?? null)
const tooSmall = computed(() => !!image.value && image.value.min_disk_gb > props.machine.boot_disk_gb)
// The licence billed with the machine, before and after (per machine, or per vCPU at its size).
const licenceRate = (l: NonNullable<(typeof images.value)[number]['licence']>) => {
  const p = l.prices.hourly ?? Object.values(l.prices).find(Boolean)
  return p ? `${rateText(p)}${l.per === 'vcpu' ? ` × ${props.machine.size.cpu} vCPU` : ''}` : 'Priced at checkout'
}
const rows = computed((): ChargeRow[] => {
  if (!image.value) return []
  const before = props.machine.licence_name
  const after = image.value.licence
  if (!before && !after) return [{ label: 'Licence', value: 'None before or after: billing stays as it is' }]
  if (before && after?.name === before) return [{ label: 'Licence', value: `${before}, unchanged` }]
  return [
    { label: 'Licence now', value: before ?? 'None' },
    { label: 'Licence after', value: after ? `${after.name}, ${licenceRate(after)}` : 'None: it stops being billed', strong: true },
    { label: 'From', value: 'When the reinstall is done' },
  ]
})
async function reinstall(): Promise<void> {
  busy.value = true
  error.value = ''
  try {
    const m = await computeApi.reinstall(props.org, props.machine.id, chosen.value)
    startTask(`Reinstalling ${props.machine.name}`)
    emit('updated', m)
    open.value = false
  } catch (e) {
    error.value = fieldErrors(e)?.image_id ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-lg">
      <DialogHeader>
        <DialogTitle>Reinstall {{ machine.name }}</DialogTitle>
        <DialogDescription>It starts over from the image you choose. Its address, size and data volumes stay; it stays {{ machine.status }}.</DialogDescription>
      </DialogHeader>
      <form class="flex min-w-0 flex-col gap-4" @submit.prevent="reinstall">
        <Alert variant="destructive"><AlertDescription>Everything on its boot disk is erased: files, settings and installed software. Take a snapshot first if you may need them.</AlertDescription></Alert>
        <FormField id="reinstall-image" label="Image" :error="error || (tooSmall ? `It needs a ${image?.min_disk_gb} GB boot disk; this machine has ${machine.boot_disk_gb} GB.` : '')">
          <Select v-model="chosen">
            <SelectTrigger id="reinstall-image" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose an image" /></SelectTrigger>
            <SelectContent empty="No images offered in this region.">
              <SelectItem v-for="i in images" :key="i.id" :value="i.id">{{ i.name }}<span v-if="i.licence" class="text-muted-foreground"> · {{ i.licence.name }}</span></SelectItem>
            </SelectContent>
          </Select>
        </FormField>
        <ChargeRows v-if="rows.length" :rows="rows" />
        <p v-if="image?.access.password" class="text-[13px] text-muted-foreground">It signs in with a password: set one afterwards with Reset password.</p>
        <FormField id="reinstall-confirm" :label="`Type ${machine.name} to confirm`">
          <Input id="reinstall-confirm" v-model="confirmName" class="h-10 font-mono" autocomplete="off" spellcheck="false" />
        </FormField>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" variant="destructive" :disabled="busy || !chosen || tooSmall || confirmName.trim() !== machine.name">{{ busy ? 'Reinstalling…' : 'Reinstall' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
