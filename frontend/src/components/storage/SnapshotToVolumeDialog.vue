<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import ChargeRows from '@/components/billing/ChargeRows.vue'
import { useQuery } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { usePaymentModel } from '@/lib/billing'
import { rateText, snapshotApi, storageApi, usageChargedText, type ChargeRow, type Snapshot } from '@/lib/compute'
import { formatMoney } from '@/lib/onboarding'
import { startTask } from '@/lib/tasks'

/** A new volume from a volume snapshot (CloudStack's Create volume): its size and storage class, billed hourly as a new volume. */
const props = defineProps<{ org: string; snapshot: Snapshot | null }>()
const open = defineModel<boolean>('open', { required: true })
const queries = useQueryClient()
// Its price before it is made: hourly per GB of the snapshot's size, in its volume's storage class (as every purchase shows).
const model = usePaymentModel()
const { data: estimate } = useQuery({ queryKey: computed(() => ['volume-estimate', props.org, props.snapshot?.size_gb, 'hourly', 'from-snapshot', props.snapshot?.id]),
  queryFn: () => storageApi.estimate(props.org, props.snapshot!.size_gb, 'hourly', false, undefined, props.snapshot?.of?.storage_class_id ? { region_id: props.snapshot.of.region_id, storage_class_id: props.snapshot.of.storage_class_id } : undefined), enabled: computed(() => open.value && !!props.snapshot) })
const rows = computed((): ChargeRow[] => {
  const u = estimate.value?.unit_price
  return [
    { label: 'Price', value: u ? rateText(u, 'GB') : 'Not priced yet', strong: true },
    ...(estimate.value?.total ? [{ label: `About a month (${props.snapshot?.size_gb} GB)`, value: formatMoney(estimate.value.total.amount, estimate.value.total.currency), strong: true }] : []),
    { label: 'Billed', value: 'Hourly, while the volume exists' },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'Charged', value: usageChargedText(model.value) },
  ]
})
const name = ref('')
const error = ref('')
const busy = ref(false)
watch(open, (o) => { if (o && props.snapshot) { name.value = `${props.snapshot.of?.name ?? 'volume'}-restored`.toLowerCase().replace(/[^a-z0-9-]+/g, '-').slice(0, 63); error.value = '' } })
async function create(): Promise<void> {
  if (!props.snapshot) return
  busy.value = true
  error.value = ''
  try {
    await snapshotApi.toVolume(props.org, props.snapshot.id, { name: name.value.trim() })
    startTask(`Creating volume ${name.value.trim()}`, 'volume')
    await queries.invalidateQueries({ queryKey: ['volumes', props.org] })
    open.value = false
  } catch (e) {
    error.value = fieldErrors(e)?.name ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="sm:max-w-md">
      <DialogHeader>
        <DialogTitle>Create a volume from {{ snapshot?.name }}</DialogTitle>
        <DialogDescription>A new {{ snapshot?.size_gb }} GB volume with the snapshot's data, in the same region and storage class. It is billed hourly like any volume; attach it to a machine when it's ready.</DialogDescription>
      </DialogHeader>
      <form class="flex flex-col gap-4" @submit.prevent="create">
        <FormField id="stv-name" label="Name" :error="error" hint="Lowercase letters, numbers and hyphens."><Input id="stv-name" v-model="name" class="h-10 font-mono" maxlength="63" spellcheck="false" /></FormField>
        <ChargeRows :rows="rows" />
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || !name.trim()">{{ busy ? 'Creating…' : 'Create volume' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
