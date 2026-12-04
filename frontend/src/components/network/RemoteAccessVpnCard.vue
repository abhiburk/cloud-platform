<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Copy, Eye, EyeOff, KeyRound, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import PurchaseDialog from '@/components/marketplace/PurchaseDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { errorMessage, fieldErrors } from '@/lib/api'
import { usePaymentModel } from '@/lib/billing'
import { monthlyEstimate, rateText, remoteVpnApi, usageChargedText, type ChargeRow } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/**
 * Remote access VPN on an isolated network or a VPC (CloudStack's "Enable VPN" on its source NAT address): your VPN
 * users connect with L2TP/IPsec using the pre-shared key, and get an address from its range.
 */
const props = defineProps<{ org: string; kind: 'networks' | 'vpcs'; id: string; name: string; canManage: boolean; always?: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['remote-vpn', props.org, props.kind, props.id])
const { data } = useQuery({ queryKey: key, queryFn: () => remoteVpnApi.state(props.org, props.kind, props.id), refetchInterval: (q) => (q.state.data?.vpn?.busy ? 3000 : false) })
const refresh = () => queryClient.invalidateQueries({ queryKey: key.value })

const model = usePaymentModel()
const enabling = ref(false)
const ipRange = ref('')
const busy = ref(false)
const error = ref('')
const rangeError = ref('')
const rows = computed((): ChargeRow[] => {
  const p = data.value?.price
  if (!data.value?.billed) return [{ label: 'Price', value: 'No charge', strong: true }]
  return [
    { label: 'Price', value: p ? rateText(p) : 'Not priced yet', strong: true },
    ...(p?.monthly ? [{ label: 'About a month', value: monthlyEstimate(p) ?? '', strong: true }] : []),
    { label: 'Billed', value: 'Hourly, while it is on' },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'Charged', value: usageChargedText(model.value) },
  ]
})
async function enable() {
  busy.value = true
  error.value = ''
  rangeError.value = ''
  try {
    await remoteVpnApi.enable(props.org, props.kind, props.id, ipRange.value.trim() || null)
    startTask('Turning on remote access VPN')
    enabling.value = false
    await refresh()
  } catch (e) {
    rangeError.value = fieldErrors(e)?.ip_range ?? ''
    if (!rangeError.value) error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const disabling = ref(false)
async function disable() {
  if (!data.value?.vpn) return
  try {
    await remoteVpnApi.disable(props.org, data.value.vpn.id)
    startTask('Turning off remote access VPN')
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const shown = ref(false)
async function copy(text: string) {
  await navigator.clipboard.writeText(text)
  toast.success('Copied')
}
</script>

<template>
  <section v-if="data && !data.offered && always" class="rounded-[22px] border bg-card p-6 text-sm text-muted-foreground">Remote access VPN isn't offered yet.</section>
  <section v-else-if="data && data.offered" class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Remote access VPN" :hint="`Connect laptops and phones to ${name} over L2TP/IPsec, as your VPN users.`">
      <template v-if="canManage && data.available">
        <Button v-if="!data.vpn || data.vpn.status === 'failed'" size="sm" variant="outline" class="bg-card shadow-none" @click="error = ''; rangeError = ''; ipRange = ''; enabling = true"><KeyRound class="size-4" aria-hidden="true" />Turn on</Button>
        <Button v-else-if="data.vpn.status === 'ready'" size="sm" variant="danger-outline" @click="disabling = true"><Trash2 class="size-4" aria-hidden="true" />Turn off</Button>
      </template>
    </SectionHeader>
    <p v-if="!data.available" class="text-sm text-muted-foreground">{{ data.unavailable_reason }}</p>
    <p v-else-if="!data.vpn" class="text-sm text-muted-foreground">Off.</p>
    <p v-else-if="data.vpn.status === 'failed'" class="text-sm text-destructive">Couldn't be turned on: {{ data.vpn.failure_message }}</p>
    <div v-else class="flex flex-col gap-3">
      <div class="flex flex-wrap items-center gap-3 text-sm"><StatusBadge :status="data.vpn.status" :busy="data.vpn.busy" />
        <RouterLink :to="{ name: 'vpn-users.index' }" class="ml-auto font-semibold text-primary hover:underline">Manage VPN users</RouterLink></div>
      <dl v-if="data.vpn.status === 'ready'" class="grid gap-3 text-sm sm:grid-cols-3">
        <div><dt class="text-muted-foreground">Server</dt><dd class="font-mono font-semibold">{{ data.vpn.public_ip }}</dd></div>
        <div><dt class="text-muted-foreground">Client addresses</dt><dd class="font-mono">{{ data.vpn.ip_range }}</dd></div>
        <div v-if="data.vpn.preshared_key"><dt class="text-muted-foreground">Pre-shared key</dt>
          <dd class="flex items-center gap-1 font-mono">{{ shown ? data.vpn.preshared_key : '••••••••••••' }}
            <Button variant="ghost" size="icon-sm" :aria-label="shown ? 'Hide the key' : 'Show the key'" @click="shown = !shown"><component :is="shown ? EyeOff : Eye" class="size-4" aria-hidden="true" /></Button>
            <Button variant="ghost" size="icon-sm" aria-label="Copy the key" @click="copy(data.vpn.preshared_key)"><Copy class="size-4" aria-hidden="true" /></Button></dd></div>
      </dl>
    </div>

    <PurchaseDialog v-model:open="enabling" :title="`Turn on remote access VPN for ${name}`" description="Your VPN users sign in with their user name and password, and the pre-shared key shown once it is on."
      :rows="rows" :due="null" confirm="Turn on" :busy="busy" :error="error" @confirm="enable">
      <FormField id="ravpn-range" label="Client addresses" :error="rangeError" optional hint="A range outside the network's, like 10.1.2.1-10.1.2.8. Picked for you when empty.">
        <Input id="ravpn-range" v-model="ipRange" class="h-10 font-mono" placeholder="10.1.2.1-10.1.2.8" />
      </FormField>
    </PurchaseDialog>
    <ConfirmDialog v-model:open="disabling" :title="`Turn off remote access VPN for ${name}?`" description="Connected VPN users are disconnected. Its charges stop." confirm="Turn off" destructive @confirmed="disable" />
  </section>
</template>
