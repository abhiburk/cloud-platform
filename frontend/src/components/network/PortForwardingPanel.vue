<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { Pencil, Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import PortRangeInput from '@/components/forms/PortRangeInput.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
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

// Edit: another machine or private ports; the public ports stay (as CloudStack).
const editing = ref<PortForwardingRule | null>(null)
const editForm = ref({ machine: '', privateStart: '' })
const editErrors = ref<Record<string, string>>({})
function openEdit(r: PortForwardingRule) { editing.value = r; editForm.value = { machine: r.virtual_machine.id, privateStart: String(r.private_start) }; editErrors.value = {} }
async function saveEdit() {
  if (!editing.value) return
  saving.value = true
  editErrors.value = {}
  try {
    await publicIpApi.updateForward(props.org, editing.value.id, { virtual_machine_id: editForm.value.machine, private_start: Number(editForm.value.privateStart) })
    toast.success(`Updated forwarding of port ${range(editing.value.public_start, editing.value.public_end)}`)
    editing.value = null
    await queryClient.invalidateQueries({ queryKey: props.queryKey })
  } catch (e) {
    editErrors.value = fieldErrors(e) ?? { private_start: errorMessage(e) }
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
            <td class="w-20 text-right whitespace-nowrap">
              <Button variant="ghost" size="icon-sm" v-if="canManage && r.status === 'active'" :aria-label="`Edit forwarding of port ${r.public_start}`" @click="openEdit(r)"><Pencil class="size-4" aria-hidden="true" /></Button>
              <Button variant="danger-ghost" size="icon-sm" v-if="canManage && r.status === 'active'" :aria-label="`Remove forwarding of port ${r.public_start}`" @click="removing = r">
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
            <FormField id="pf-public" label="Public port" :error="errors.public_start ?? errors.public_end" optional hint="Empty: the same as the private port.">
              <PortRangeInput id="pf-public" v-model:start="form.publicStart" v-model:end="form.publicEnd" label="Public port" :invalid="!!(errors.public_start ?? errors.public_end)" />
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
          <p class="text-[12.5px] text-muted-foreground">One port, or a range (start – end): both ranges have as many ports.</p>
          <DialogFooter>
            <Button type="button" variant="outline" @click="adding = false">Cancel</Button>
            <Button type="submit" :disabled="saving || !form.machine || !form.privateStart">{{ saving ? 'Adding…' : 'Add forwarding' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <Dialog :open="editing !== null" @update:open="(o: boolean) => { if (!o) editing = null }">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>Edit forwarding of port {{ editing ? range(editing.public_start, editing.public_end) : '' }}</DialogTitle>
          <DialogDescription>Send it to another machine or other private ports. The public ports stay as they are.</DialogDescription></DialogHeader>
        <form class="flex min-w-0 flex-col gap-4" @submit.prevent="saveEdit">
          <FormField id="pfe-machine" label="Machine" :error="editErrors.virtual_machine_id">
            <Select v-model="editForm.machine">
              <SelectTrigger id="pfe-machine" class="data-[size=default]:h-10 w-full"><SelectValue placeholder="Choose a machine" /></SelectTrigger>
              <SelectContent><SelectItem v-for="m in machineChoices" :key="m.id" :value="m.id"><span class="font-mono">{{ m.name }}</span> <span class="text-muted-foreground">· {{ m.private_ip }}</span></SelectItem></SelectContent>
            </Select>
          </FormField>
          <FormField id="pfe-private" label="First private port" :error="editErrors.private_start"
            :hint="editing && editing.public_end > editing.public_start ? `It takes ${editing.public_end - editing.public_start + 1} ports from here, as many as the public range.` : undefined">
            <Input id="pfe-private" v-model="editForm.privateStart" class="h-10 font-mono" inputmode="numeric" />
          </FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="editing = null">Cancel</Button>
            <Button type="submit" :disabled="saving || !editForm.machine || !editForm.privateStart">{{ saving ? 'Saving…' : 'Save' }}</Button>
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
