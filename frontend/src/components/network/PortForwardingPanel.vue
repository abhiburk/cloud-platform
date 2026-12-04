<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import PortRangeInput from '@/components/forms/PortRangeInput.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { publicIpApi, type PortForwardingRule, type PublicIp } from '@/lib/compute'

/** An extra IP's port forwarding: public ports → a machine of its network (docs/NETWORKING.md, N3). */
const props = defineProps<{ org: string; ip: PublicIp; machines: { id: string; name: string; private_ip: string | null; status: string }[]; canManage: boolean; queryKey: unknown[] }>()
const queryClient = useQueryClient()
const adding = ref(false)
const blank = () => ({ protocol: 'tcp' as 'tcp' | 'udp', privateStart: '', privateEnd: '', publicStart: '', publicEnd: '', machine: '' })
const form = ref(blank())
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const machineChoices = computed(() => props.machines.filter((x) => ['running', 'stopped'].includes(x.status)))

// CloudStack's form: private range, public range, protocol, machine. The public range defaults to the private one.
async function add() {
  const f = form.value
  const publicStart = f.publicStart || f.privateStart
  const publicEnd = f.publicStart ? f.publicEnd : f.privateEnd
  saving.value = true
  errors.value = {}
  try {
    await publicIpApi.addForward(props.org, props.ip.id, { protocol: f.protocol, public_start: Number(publicStart), public_end: publicEnd ? Number(publicEnd) : null,
      private_start: Number(f.privateStart), private_end: f.privateEnd ? Number(f.privateEnd) : null, virtual_machine_id: f.machine })
    toast.success(`Forwarding added. Allow the public ports in ${props.ip.vpc ? 'the tier\'s network ACL' : 'the Firewall tab'} for traffic to get through.`)
    form.value = blank()
    adding.value = false
    await queryClient.invalidateQueries({ queryKey: props.queryKey })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}

const removing = ref<PortForwardingRule | null>(null)
async function remove() {
  if (!removing.value) return
  try {
    await publicIpApi.deleteForward(props.org, removing.value.id)
    toast.success('Forwarding removed.')
    await queryClient.invalidateQueries({ queryKey: props.queryKey })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const range = (a: number, b: number) => (a === b ? String(a) : `${a}–${b}`)
const statusText: Record<PortForwardingRule['status'], string> = { adding: 'Adding…', active: 'Active', deleting: 'Removing…', deleted: 'Removed', failed: 'Failed' }
</script>

<template>
  <div class="flex flex-col gap-3">
    <div class="flex items-center gap-2">
      <h4 class="flex-1 text-sm font-semibold">Port forwarding</h4>
      <Button v-if="canManage && ip.status === 'ready' && !adding" size="sm" variant="outline" class="bg-card shadow-none" @click="form = blank(); errors = {}; adding = true"><Plus class="size-4" aria-hidden="true" />Forward ports</Button>
    </div>
    <div v-if="ip.port_forwarding_rules.length" class="table-bleed">
      <table class="list-table min-w-[620px]">
        <thead><tr>
          <th>Private port</th><th>Public port</th><th>Protocol</th><th>Machine</th><th>Status</th><th><span class="sr-only">Actions</span></th>
        </tr></thead>
        <tbody>
          <tr v-for="r in ip.port_forwarding_rules" :key="r.id">
            <td class="font-mono">{{ range(r.private_start, r.private_end) }}</td>
            <td class="font-mono">{{ range(r.public_start, r.public_end) }}</td>
            <td><span class="rounded-md bg-muted px-1.5 py-0.5 font-mono text-[12px] uppercase">{{ r.protocol }}</span></td>
            <td class="font-mono">{{ r.virtual_machine.name }}<span class="block text-[12px] text-muted-foreground">{{ r.virtual_machine.private_ip }}</span></td>
            <td :class="r.status === 'failed' ? 'text-destructive' : r.busy ? 'text-muted-foreground' : ''" :title="r.failure_message ?? undefined">{{ statusText[r.status] }}</td>
            <td class="w-12 text-right">
              <Button v-if="canManage && r.status === 'active'" variant="ghost" size="icon" class="size-8 text-destructive hover:bg-destructive/10 hover:text-destructive" :aria-label="`Remove forwarding of port ${r.public_start}`" @click="removing = r">
                <Trash2 class="size-4" aria-hidden="true" />
              </Button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else-if="!adding" class="text-sm text-muted-foreground">No ports forwarded. Forward a port to reach a machine through this IP.</p>

    <Dialog v-model:open="adding">
      <DialogContent class="sm:max-w-lg">
        <DialogHeader><DialogTitle>Forward ports of {{ ip.address }}</DialogTitle>
          <DialogDescription>Traffic to the public ports goes to the same number of ports on a machine of {{ ip.network.name }}.</DialogDescription></DialogHeader>
        <form class="flex min-w-0 flex-col gap-4" @submit.prevent="add">
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField id="pf-private" label="Private port" :error="errors.private_start ?? errors.private_end">
              <PortRangeInput id="pf-private" v-model:start="form.privateStart" v-model:end="form.privateEnd" label="Private port" :invalid="!!(errors.private_start ?? errors.private_end)" />
            </FormField>
            <FormField id="pf-public" label="Public port" :error="errors.public_start ?? errors.public_end">
              <PortRangeInput id="pf-public" v-model:start="form.publicStart" v-model:end="form.publicEnd" label="Public port" :invalid="!!(errors.public_start ?? errors.public_end)"
                :start-placeholder="form.privateStart || 'Start'" :end-placeholder="form.publicStart ? 'End' : form.privateEnd || 'End'" />
            </FormField>
          </div>
          <div class="grid gap-4 sm:grid-cols-[120px_minmax(0,1fr)]">
            <FormField id="pf-protocol" label="Protocol" :error="errors.protocol">
              <Select v-model="form.protocol">
                <SelectTrigger id="pf-protocol" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem></SelectContent>
              </Select>
            </FormField>
            <FormField id="pf-machine" label="Machine" :error="errors.virtual_machine_id">
              <Select v-model="form.machine">
                <SelectTrigger id="pf-machine" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a machine" /></SelectTrigger>
                <SelectContent empty="No machines on this network yet.">
                  <SelectItem v-for="m in machineChoices" :key="m.id" :value="m.id"><span class="font-mono">{{ m.name }}</span> <span class="text-muted-foreground">· {{ m.private_ip }}</span></SelectItem>
                </SelectContent>
              </Select>
            </FormField>
          </div>
          <p class="text-[12.5px] text-muted-foreground">One port, or a range: both ranges have as many ports. The public port is the private one when left empty.</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="adding = false">Cancel</Button>
            <Button type="submit" :disabled="saving || !form.machine || !form.privateStart">{{ saving ? 'Adding…' : 'Add forwarding' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <ConfirmDialog
      :open="removing !== null"
      :title="removing ? `Stop forwarding port ${range(removing.public_start, removing.public_end)}?` : ''"
      :description="removing ? `Traffic to ${ip.address}:${range(removing.public_start, removing.public_end)} stops reaching ${removing.virtual_machine.name}.` : ''"
      confirm="Remove forwarding"
      destructive
      @update:open="(o: boolean) => { if (!o) removing = null }"
      @confirmed="remove"
    />
  </div>
</template>
