<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { computeApi, networkApi, type Machine, type MachineNic } from '@/lib/compute'
import { startTask } from '@/lib/tasks'
import { toast } from 'vue-sonner'

/**
 * A machine's network interfaces (as CloudStack's NICs tab): the default one carries its route out and its public IPv4;
 * add one of your networks in its region, remove one, or make one the default (one at a time; each is a task).
 */
const props = defineProps<{ org: string; machine: Machine; canManage: boolean }>()
const emit = defineEmits<{ updated: [machine: Machine] }>()
const queries = useQueryClient()
const key = computed(() => ['machine-nics', props.org, props.machine.id])
const live = computed(() => ['running', 'stopped'].includes(props.machine.status))
const { data: nics } = useQuery({ queryKey: key, queryFn: () => computeApi.nics(props.org, props.machine.id), enabled: live })
watch(() => props.machine.busy, (busy, was) => { if (was && !busy) void queries.invalidateQueries({ queryKey: key.value }) })
const after = (m: Machine) => { emit('updated', m); void queries.invalidateQueries({ queryKey: key.value }) }

const adding = ref(false)
const { data: networks } = useQuery({
  queryKey: computed(() => ['nic-networks', props.org, props.machine.region.id]),
  queryFn: () => networkApi.networks(props.org, { region_id: props.machine.region.id, per_page: 100 }),
  enabled: adding,
})
const choices = computed(() => (networks.value?.data ?? []).filter((n) => ['allocated', 'implemented'].includes(n.status) && !n.busy
  && !(nics.value ?? []).some((x) => x.network?.id === n.id)))
const form = ref({ network: '', ip: '' })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
async function add(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const name = choices.value.find((n) => n.id === form.value.network)?.name ?? 'a network'
    const m = await computeApi.addNic(props.org, props.machine.id, form.value.network, form.value.ip.trim() || null)
    startTask(`Adding ${name} to ${props.machine.name}`)
    after(m)
    adding.value = false
  } catch (e) {
    errors.value = fieldErrors(e) ?? { network_id: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
async function makeDefault(nic: MachineNic): Promise<void> {
  try {
    const m = await computeApi.defaultNic(props.org, props.machine.id, nic.id)
    startTask(`Changing the default network of ${props.machine.name}`)
    after(m)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const removing = ref<MachineNic | null>(null)
async function remove(): Promise<void> {
  const nic = removing.value
  if (!nic) return
  try {
    const m = await computeApi.removeNic(props.org, props.machine.id, nic.id)
    startTask(`Removing ${nic.network?.name ?? 'a network'} from ${props.machine.name}`)
    after(m)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Networks" hint="Its interfaces (NICs): the default one carries its way out and its public address.">
      <Button v-if="canManage && live" size="sm" variant="outline" class="bg-card shadow-none" :disabled="machine.busy" @click="form = { network: '', ip: '' }; errors = {}; adding = true"><Plus class="size-4" aria-hidden="true" />Add network</Button>
    </SectionHeader>
    <p v-if="!live" class="text-sm text-muted-foreground">{{ machine.status === 'failed' ? 'No addresses: the machine was never created.' : machine.status === 'destroyed' ? 'Released when the machine was destroyed.' : 'Shown once the machine is running or stopped.' }}</p>
    <div v-else class="table-bleed">
      <table class="list-table min-w-[620px]">
        <thead><tr><th>Network</th><th>Private IP</th><th>Public IPv4</th><th>MAC</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-if="!nics"><td colspan="5" class="text-muted-foreground">Loading…</td></tr>
          <tr v-for="n in nics ?? []" :key="n.id">
            <td>
              <RouterLink v-if="n.network" :to="{ name: 'networks.show', params: { network: n.network.id } }" class="font-mono font-semibold hover:underline">{{ n.network.name }}</RouterLink>
              <span v-else class="text-muted-foreground">Another network</span>
              <span v-if="n.is_default" class="ml-2 rounded-full bg-secondary px-2 py-0.5 text-[11px] font-semibold text-secondary-foreground">Default</span>
              <span class="sub font-mono">{{ n.network?.cidr ?? '' }}</span>
            </td>
            <td class="font-mono">{{ n.ip_address ?? '—' }}</td>
            <td class="font-mono" :class="n.is_default && machine.public_ip ? '' : 'text-muted-foreground'">{{ n.is_default ? (machine.public_ip ?? (machine.public_ipv4 ? 'Assigned when ready' : 'None')) : '—' }}</td>
            <td class="font-mono text-[13px] text-muted-foreground">{{ n.mac_address ?? '—' }}</td>
            <td class="w-px whitespace-nowrap">
              <div v-if="canManage && !n.is_default" class="flex items-center justify-end gap-2">
                <Button variant="outline" size="sm" class="h-8 bg-card shadow-none" :disabled="machine.busy" @click="makeDefault(n)">Make default</Button>
                <Button variant="danger-ghost" size="icon-sm" :disabled="machine.busy" :aria-label="`Remove ${n.network?.name ?? 'this network'}`" @click="removing = n"><Trash2 class="size-4" aria-hidden="true" /></Button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <Dialog v-model:open="adding">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>Add a network to {{ machine.name }}</DialogTitle><DialogDescription>A new interface on one of your networks in {{ machine.region.name }}. Free; a network's first machine starts its billing.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="add">
          <FormField id="nic-network" label="Network" :error="errors.network_id">
            <Select v-model="form.network">
              <SelectTrigger id="nic-network" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a network" /></SelectTrigger>
              <SelectContent empty="No other networks in this region.">
                <SelectItem v-for="n in choices" :key="n.id" :value="n.id"><span class="font-mono">{{ n.name }}</span> <span class="text-muted-foreground">· {{ n.cidr ?? n.kind }}</span></SelectItem>
              </SelectContent>
            </Select>
          </FormField>
          <FormField id="nic-ip" label="IP address" optional :error="errors.ip_address" hint="A free address of the network; one is picked when empty.">
            <Input id="nic-ip" v-model="form.ip" class="h-10 font-mono" placeholder="10.1.2.20" />
          </FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="adding = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !form.network">{{ busy ? 'Adding…' : 'Add network' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="removing !== null" :title="`Remove ${removing?.network?.name ?? 'this network'} from ${machine.name}?`"
      description="Its interface on that network goes, with its address there." confirm="Remove network" destructive
      @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="remove" />
  </section>
</template>
