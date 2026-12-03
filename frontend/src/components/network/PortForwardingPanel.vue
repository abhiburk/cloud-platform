<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { ArrowRight, Plus, Trash2 } from 'lucide-vue-next'
import { ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { publicIpApi, type PortForwardingRule, type PublicIp } from '@/lib/compute'

/** An extra IP's port forwarding: public ports → a machine of its network (docs/NETWORKING.md, N3). */
const props = defineProps<{ org: string; ip: PublicIp; machines: { id: string; name: string; private_ip: string | null; status: string }[]; canManage: boolean; queryKey: unknown[] }>()
const queryClient = useQueryClient()
const adding = ref(false)
const form = ref({ protocol: 'tcp' as 'tcp' | 'udp', publicPorts: '', privatePort: '', machine: '' })
const errors = ref<Record<string, string>>({})
const saving = ref(false)

async function add() {
  const [start, end] = form.value.publicPorts.split('-').map((x) => x.trim())
  saving.value = true
  errors.value = {}
  try {
    await publicIpApi.addForward(props.org, props.ip.id, { protocol: form.value.protocol, public_start: Number(start), public_end: end ? Number(end) : null,
      private_start: Number(form.value.privatePort || start), virtual_machine_id: form.value.machine })
    toast.success('Forwarding added. Allow the public ports in the firewall below for traffic to get through.')
    form.value = { protocol: 'tcp', publicPorts: '', privatePort: '', machine: '' }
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
      <Button v-if="canManage && ip.status === 'ready' && !adding" size="sm" variant="outline" class="bg-card shadow-none" @click="adding = true"><Plus class="size-4" aria-hidden="true" />Forward ports</Button>
    </div>
    <ul v-if="ip.port_forwarding_rules.length" class="divide-y rounded-2xl border">
      <li v-for="r in ip.port_forwarding_rules" :key="r.id" class="flex flex-wrap items-center gap-3 px-4 py-2.5 text-sm">
        <span class="font-mono uppercase text-muted-foreground">{{ r.protocol }}</span>
        <span class="font-mono">{{ ip.address }}:{{ range(r.public_start, r.public_end) }}</span>
        <ArrowRight class="size-4 text-muted-foreground" aria-hidden="true" />
        <span class="flex-1 font-mono">{{ r.virtual_machine.name }} <span class="text-muted-foreground">({{ r.virtual_machine.private_ip }}:{{ range(r.private_start, r.private_end) }})</span></span>
        <span :class="r.status === 'failed' ? 'text-destructive' : r.busy ? 'text-muted-foreground' : ''" :title="r.failure_message ?? undefined">{{ statusText[r.status] }}</span>
        <Button v-if="canManage && r.status === 'active'" variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Remove forwarding of port ${r.public_start}`" @click="removing = r">
          <Trash2 class="size-4" aria-hidden="true" />
        </Button>
      </li>
    </ul>
    <p v-else-if="!adding" class="text-sm text-muted-foreground">No ports forwarded. Forward a port to reach a machine through this IP.</p>

    <form v-if="adding" class="flex flex-col gap-4 rounded-2xl border p-4" @submit.prevent="add">
      <div class="grid gap-4 sm:grid-cols-[110px_150px_1fr_130px]">
        <FormField id="pf-protocol" label="Protocol" :error="errors.protocol">
          <Select v-model="form.protocol">
            <SelectTrigger id="pf-protocol" class="h-10"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem></SelectContent>
          </Select>
        </FormField>
        <FormField id="pf-public" label="Public ports" :error="errors.public_start ?? errors.public_end" hint="One, or a range like 8000-8100.">
          <Input id="pf-public" v-model="form.publicPorts" class="h-10 font-mono" inputmode="numeric" placeholder="8080" />
        </FormField>
        <FormField id="pf-machine" label="Machine" :error="errors.virtual_machine_id">
          <Select v-model="form.machine">
            <SelectTrigger id="pf-machine" class="h-10"><SelectValue placeholder="Choose a machine" /></SelectTrigger>
            <SelectContent>
              <SelectItem v-for="m in machines.filter((x) => ['running', 'stopped'].includes(x.status))" :key="m.id" :value="m.id">{{ m.name }} ({{ m.private_ip }})</SelectItem>
            </SelectContent>
          </Select>
        </FormField>
        <FormField id="pf-private" label="Machine port" :error="errors.private_start" hint="Same as public when empty." optional>
          <Input id="pf-private" v-model="form.privatePort" class="h-10 font-mono" inputmode="numeric" placeholder="80" />
        </FormField>
      </div>
      <div class="flex gap-2">
        <Button type="submit" :disabled="saving || !form.machine || !form.publicPorts">Forward</Button>
        <Button type="button" variant="ghost" @click="adding = false; errors = {}">Cancel</Button>
      </div>
    </form>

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
