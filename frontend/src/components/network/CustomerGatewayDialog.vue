<script setup lang="ts">
import { ref, watch } from 'vue'

import FormField from '@/components/forms/FormField.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { vpnApi, type VpnCustomerGateway } from '@/lib/compute'

/**
 * Add or change a VPN customer gateway (CloudStack's createVpnCustomerGateway / updateVpnCustomerGateway): the device's
 * address, the networks behind it, the pre-shared key (never shown again; left empty on a change keeps it), IKE/ESP.
 */
const open = defineModel<boolean>('open', { required: true })
const props = defineProps<{ org: string; gateway?: VpnCustomerGateway | null; regionId?: string | null; regions?: { id: string; name: string }[] }>()
const emit = defineEmits<{ saved: [VpnCustomerGateway] }>()

const blank = () => ({ region: props.regionId ?? props.regions?.[0]?.id ?? '', name: '', gateway: '', cidrs: '', key: '', ike: 'aes128-sha1;modp1536', esp: 'aes128-sha1', ikeLife: '86400', espLife: '3600',
  dpd: false, encap: false, split: false, version: 'ike' as VpnCustomerGateway['ike_version'] })
const form = ref(blank())
const errors = ref<Record<string, string>>({})
const failure = ref('')
const busy = ref(false)
watch(open, (o) => {
  if (!o) return
  const g = props.gateway
  form.value = g ? { region: g.region_id, name: g.name, gateway: g.gateway, cidrs: g.cidrs.join(', '), key: '', ike: g.ike_policy, esp: g.esp_policy, ikeLife: String(g.ike_lifetime), espLife: String(g.esp_lifetime),
    dpd: g.dead_peer_detection, encap: g.force_encapsulation, split: g.split_connections, version: g.ike_version } : blank()
  errors.value = {}
  failure.value = ''
})
async function save() {
  busy.value = true
  errors.value = {}
  failure.value = ''
  const f = form.value
  const body = { name: f.name.trim(), gateway: f.gateway.trim(), cidrs: f.cidrs.split(/[\s,]+/).filter(Boolean), ...(f.key ? { preshared_key: f.key } : {}), ike_policy: f.ike.trim(), esp_policy: f.esp.trim(),
    ike_lifetime: Number(f.ikeLife), esp_lifetime: Number(f.espLife), dead_peer_detection: f.dpd, force_encapsulation: f.encap, split_connections: f.version === 'ikev2' && f.split, ike_version: f.version }
  try {
    emit('saved', props.gateway ? await vpnApi.updateCustomerGateway(props.org, props.gateway.id, body) : await vpnApi.addCustomerGateway(props.org, { region_id: f.region, ...body }))
    open.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
const cidrError = () => errors.value.cidrs ?? Object.entries(errors.value).find(([k]) => k.startsWith('cidrs.'))?.[1]
</script>

<template>
  <Dialog v-model:open="open">
    <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-xl">
      <DialogHeader>
        <DialogTitle>{{ gateway ? `Edit ${gateway.name}` : 'Add a customer gateway' }}</DialogTitle>
        <DialogDescription>The other end of a site-to-site tunnel. Use the same key and policies on your device.{{ gateway ? ' Reset its connections to apply a change.' : '' }}</DialogDescription>
      </DialogHeader>
      <form class="flex min-w-0 flex-col gap-4" @submit.prevent="save">
        <p v-if="failure" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ failure }}</p>
        <FormField v-if="!gateway && !regionId" id="cg-region" label="Region" :error="errors.region_id">
          <Select v-model="form.region"><SelectTrigger id="cg-region" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a region" /></SelectTrigger>
            <SelectContent><SelectItem v-for="r in regions ?? []" :key="r.id" :value="r.id">{{ r.name }}</SelectItem></SelectContent></Select>
        </FormField>
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField id="cg-name" label="Name" :error="errors.name"><Input id="cg-name" v-model="form.name" class="h-10 font-mono" placeholder="office" spellcheck="false" /></FormField>
          <FormField id="cg-gateway" label="Device's public IP" :error="errors.gateway"><Input id="cg-gateway" v-model="form.gateway" class="h-10 font-mono" placeholder="203.0.113.10" /></FormField>
        </div>
        <FormField id="cg-cidrs" label="Networks behind it" :error="cidrError()"><Input id="cg-cidrs" v-model="form.cidrs" class="h-10 font-mono" placeholder="192.168.10.0/24, 192.168.20.0/24" /></FormField>
        <FormField id="cg-key" label="Pre-shared key" :error="errors.preshared_key" :optional="!!gateway" :hint="gateway ? 'Leave empty to keep the current key.' : 'At least 8 characters, no quotes. It isn\'t shown again.'">
          <Input id="cg-key" v-model="form.key" type="password" class="h-10 font-mono" autocomplete="new-password" />
        </FormField>
        <div class="grid gap-4 sm:grid-cols-[1fr_1fr_120px]">
          <FormField id="cg-ike" label="IKE policy" :error="errors.ike_policy"><Input id="cg-ike" v-model="form.ike" class="h-10 font-mono" /></FormField>
          <FormField id="cg-esp" label="ESP policy" :error="errors.esp_policy"><Input id="cg-esp" v-model="form.esp" class="h-10 font-mono" /></FormField>
          <FormField id="cg-version" label="IKE version">
            <Select v-model="form.version"><SelectTrigger id="cg-version" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem value="ike">Auto</SelectItem><SelectItem value="ikev1">IKEv1</SelectItem><SelectItem value="ikev2">IKEv2</SelectItem></SelectContent></Select>
          </FormField>
        </div>
        <div class="grid gap-4 sm:grid-cols-2">
          <FormField id="cg-ike-life" label="IKE lifetime (seconds)" :error="errors.ike_lifetime"><Input id="cg-ike-life" v-model="form.ikeLife" class="h-10 font-mono" inputmode="numeric" /></FormField>
          <FormField id="cg-esp-life" label="ESP lifetime (seconds)" :error="errors.esp_lifetime"><Input id="cg-esp-life" v-model="form.espLife" class="h-10 font-mono" inputmode="numeric" /></FormField>
        </div>
        <div class="flex flex-col gap-2 text-sm">
          <label class="flex items-center gap-2"><Checkbox :model-value="form.dpd" @update:model-value="(v) => (form.dpd = v === true)" />Dead peer detection</label>
          <label class="flex items-center gap-2"><Checkbox :model-value="form.encap" @update:model-value="(v) => (form.encap = v === true)" />Force NAT-traversal encapsulation (the device is behind NAT)</label>
          <label v-if="form.version === 'ikev2'" class="flex items-center gap-2"><Checkbox :model-value="form.split" @update:model-value="(v) => (form.split = v === true)" />Split connections: one per network behind it</label>
        </div>
        <DialogFooter>
          <Button type="button" variant="outline" @click="open = false">Cancel</Button>
          <Button type="submit" :disabled="busy || !form.name || !form.gateway || !form.cidrs || (!gateway && (form.key.length < 8 || !form.region))">{{ busy ? 'Saving…' : gateway ? 'Save changes' : 'Add customer gateway' }}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
