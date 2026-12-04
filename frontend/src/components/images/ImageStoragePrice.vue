<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed } from 'vue'

import ChargeRows from '@/components/billing/ChargeRows.vue'
import { usePaymentModel } from '@/lib/billing'
import { imagesApi, monthlyEstimate, rateText, usageChargedText, type ChargeRow } from '@/lib/compute'

/**
 * What keeping a template or ISO costs, shown before one is added (as every purchase shows): its storage per GB-hour
 * from when it is ready until it is deleted, or no charge when staff haven't priced it. With the size when known (a
 * template from a disk); a registered or uploaded one's size is known once the cloud has the file.
 */
const props = defineProps<{ org: string; sizeGb?: number | null }>()
const { data } = useQuery({ queryKey: computed(() => ['private-images', props.org, 'price']), queryFn: () => imagesApi.list(props.org, { kind: 'template' }), staleTime: 60 * 1000 })
const model = usePaymentModel()
const rows = computed((): ChargeRow[] => {
  const meta = data.value?.meta
  if (!meta) return [{ label: 'Price', value: '…' }]
  if (!meta.billed) return [{ label: 'Price', value: 'No charge', strong: true }, { label: 'Storage', value: 'Kept free until you delete it' }]
  const price = meta.per_gb
  const each = price && props.sizeGb ? monthlyEstimate(price, props.sizeGb) : null
  return [
    { label: 'Price', value: price ? rateText(price, 'GB') : 'Priced once your billing is set up', strong: true },
    ...(price?.monthly ? [{ label: 'Per GB a month', value: `about ${monthlyEstimate(price)}` }] : []),
    { label: 'Size', value: props.sizeGb ? `about ${props.sizeGb} GB (the disk's size; the stored copy is often smaller)` : 'Known once the cloud has the file' },
    ...(each ? [{ label: 'It costs', value: `at most about ${each} a month while kept`, strong: true }] : []),
    { label: 'Billed', value: 'Per GB, hourly, from when it is ready until you delete it' },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'Charged', value: usageChargedText(model.value) },
  ]
})
</script>

<template>
  <ChargeRows :rows="rows" />
</template>
