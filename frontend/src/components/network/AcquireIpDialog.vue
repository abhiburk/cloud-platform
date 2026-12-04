<script setup lang="ts">
import { useQuery } from '@tanstack/vue-query'
import { computed, ref, watch } from 'vue'

import FormField from '@/components/forms/FormField.vue'
import PurchaseDialog from '@/components/marketplace/PurchaseDialog.vue'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage } from '@/lib/api'
import { usePaymentModel } from '@/lib/billing'
import { computeApi, monthlyEstimate, publicIpApi, rateText, usageChargedText, type ChargeRow, type PublicIp } from '@/lib/compute'

/**
 * Acquire an extra public IPv4, with what it costs first (hourly rate, about a month, when it is charged).
 * `network` fixes the network (from its page); otherwise the person picks one of `networks` (the Public IPs page).
 */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; network?: { id: string; name: string } | null; networks?: { id: string; name: string; region: string }[]; networkLabel?: string }>()
const emit = defineEmits<{ acquired: [PublicIp] }>()

const { data: catalog } = useQuery({ queryKey: computed(() => ['catalog', props.org]), queryFn: () => computeApi.catalog(props.org), enabled: open })
const price = computed(() => catalog.value?.extras.find((e) => e.code === 'public_ipv4')?.prices.hourly ?? null)
const model = usePaymentModel()
const chosen = ref('')
const busy = ref(false)
const error = ref('')
watch(open, (o) => { if (o) { chosen.value = props.network?.id ?? props.networks?.[0]?.id ?? ''; error.value = '' } })
const networkName = computed(() => props.network?.name ?? props.networks?.find((n) => n.id === chosen.value)?.name ?? '')

const rows = computed((): ChargeRow[] => [
  { label: 'Item', value: 'Extra public IPv4 address' },
  ...(networkName.value ? [{ label: props.networkLabel ?? 'Network', value: networkName.value }] : []),
  { label: 'Price', value: price.value ? rateText(price.value) : 'Not priced yet', strong: true },
  ...(price.value?.monthly ? [{ label: 'About a month', value: monthlyEstimate(price.value) ?? '', strong: true }] : []),
  { label: 'Billed', value: 'Hourly, from acquire until you release it' },
  { label: 'Tax', value: 'Added on the invoice' },
  { label: 'Charged', value: usageChargedText(model.value) },
])
const notes = ['Forward its ports to machines on the network, or put a load balancer on it, and allow them in its firewall.', 'Releasing it stops the charges; the address may then go to someone else.']

async function acquire() {
  if (!chosen.value) return
  busy.value = true
  error.value = ''
  try {
    emit('acquired', await publicIpApi.acquire(props.org, chosen.value))
    open.value = false
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <PurchaseDialog v-model:open="open" title="Acquire a public IP" description="An extra IPv4 address on one of your isolated networks." :rows="rows" :notes="notes" :due="null"
    confirm="Acquire IP" :busy="busy || !chosen" :error="error" @confirm="acquire">
    <FormField v-if="!network" id="acquire-network" :label="networkLabel ?? 'Network'">
      <Select v-model="chosen">
        <SelectTrigger id="acquire-network" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a network" /></SelectTrigger>
        <SelectContent :empty="networkLabel ? 'No tiers yet.' : 'No isolated networks in use yet.'">
          <SelectItem v-for="n in networks ?? []" :key="n.id" :value="n.id"><span class="font-mono">{{ n.name }}</span> <span class="text-muted-foreground">· {{ n.region }}</span></SelectItem>
        </SelectContent>
      </Select>
    </FormField>
  </PurchaseDialog>
</template>
