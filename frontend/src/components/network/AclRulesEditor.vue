<script setup lang="ts">
import { Pencil, Plus, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import PortRangeInput from '@/components/forms/PortRangeInput.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import type { NetworkAclRule } from '@/lib/compute'

/** An ACL list's rules (CloudStack's ACL rules): a table in number order, a form to add one, removal after asking. */
const props = defineProps<{ rules: NetworkAclRule[]; canManage: boolean; add: (body: Record<string, unknown>) => Promise<unknown>; remove: (rule: NetworkAclRule) => Promise<unknown>; update?: (rule: NetworkAclRule, body: Record<string, unknown>) => Promise<unknown>; empty?: string }>()
const emit = defineEmits<{ changed: [] }>()

const adding = ref(false)
const blank = () => ({ number: '', direction: 'ingress' as NetworkAclRule['direction'], action: 'allow' as NetworkAclRule['action'], protocol: 'tcp' as NetworkAclRule['protocol'], start: '', end: '', cidrs: '', icmpType: '', icmpCode: '', reason: '' })
const form = ref(blank())
const errors = ref<Record<string, string>>({})
const saving = ref(false)
// The same form edits a rule in place (CloudStack's updateNetworkACLItem).
const editing = ref<NetworkAclRule | null>(null)
function openEdit(r: NetworkAclRule) {
  editing.value = r
  form.value = { number: String(r.number), direction: r.direction, action: r.action, protocol: r.protocol, start: r.start_port === null ? '' : String(r.start_port),
    end: r.end_port === null || r.end_port === r.start_port ? '' : String(r.end_port), cidrs: r.cidrs.join(', '), icmpType: r.icmp_type === null ? '' : String(r.icmp_type),
    icmpCode: r.icmp_code === null ? '' : String(r.icmp_code), reason: r.reason ?? '' }
  errors.value = {}
  adding.value = true
}
const portless = computed(() => ['icmp', 'all'].includes(form.value.protocol))

async function submit() {
  const f = form.value
  const cidrs = f.cidrs.split(/[\s,]+/).filter(Boolean)
  saving.value = true
  errors.value = {}
  try {
    const body = { direction: f.direction, action: f.action, protocol: f.protocol, ...(portless.value ? {} : { start_port: f.start ? Number(f.start) : null, end_port: f.end ? Number(f.end) : null }),
      ...(f.protocol === 'icmp' ? { icmp_type: f.icmpType === '' ? null : Number(f.icmpType), icmp_code: f.icmpCode === '' ? null : Number(f.icmpCode) } : {}),
      ...(cidrs.length ? { cidrs } : {}), ...(f.number ? { number: Number(f.number) } : {}), ...(f.reason.trim() ? { reason: f.reason.trim() } : {}) }
    if (editing.value && props.update) await props.update(editing.value, body)
    else await props.add(body)
    if (editing.value) toast.success(`Updated rule ${f.number}`)
    editing.value = null
    form.value = { ...blank(), direction: f.direction }
    adding.value = false
    emit('changed')
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}
const removing = ref<NetworkAclRule | null>(null)
async function removeIt() {
  if (!removing.value) return
  try {
    await props.remove(removing.value)
    toast.success('Rule removed.')
    emit('changed')
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const ports = (r: NetworkAclRule) => (r.start_port === null ? 'All' : r.start_port === r.end_port ? String(r.start_port) : `${r.start_port}–${r.end_port}`)
const where = (r: NetworkAclRule) => (r.cidrs.length === 1 && r.cidrs[0] === '0.0.0.0/0' ? 'Anywhere' : r.cidrs.join(', '))
</script>

<template>
  <div class="flex flex-col gap-3">
    <div v-if="rules.length" class="table-bleed">
      <table class="list-table min-w-[680px]">
        <thead><tr>
          <th>#</th><th>Direction</th><th>Action</th><th>Protocol</th><th>Ports</th><th>From / to</th><th>Status</th><th><span class="sr-only">Actions</span></th>
        </tr></thead>
        <tbody>
          <tr v-for="r in rules" :key="r.id">
            <td class="font-mono">{{ r.number }}</td>
            <td>{{ r.direction === 'ingress' ? 'Inbound' : 'Outbound' }}</td>
            <td><span class="rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="r.action === 'deny' ? 'bg-destructive/10 text-destructive' : 'bg-success text-success-foreground'">{{ r.action === 'allow' ? 'Allow' : 'Deny' }}</span></td>
            <td><span class="rounded-md bg-muted px-1.5 py-0.5 font-mono text-[12px] uppercase">{{ r.protocol }}</span></td>
            <td class="font-mono">{{ r.protocol === 'icmp' ? `type ${r.icmp_type ?? 'any'} · code ${r.icmp_code ?? 'any'}` : ports(r) }}<span v-if="r.reason" class="sub font-sans">{{ r.reason }}</span></td>
            <td class="font-mono">{{ where(r) }}</td>
            <td :title="r.failure_message ?? undefined"><StatusBadge :status="r.status === 'waiting' ? 'pending' : r.status" :busy="['waiting', 'adding', 'deleting'].includes(r.status)" /></td>
            <td class="w-10 text-right">
              <Button variant="ghost" size="icon-sm" v-if="canManage && update && ['active', 'waiting'].includes(r.status)" :aria-label="`Edit rule ${r.number}`" @click="openEdit(r)"><Pencil class="size-4" aria-hidden="true" /></Button>
              <Button variant="danger-ghost" size="icon-sm" v-if="canManage && r.status === 'active'" :aria-label="`Remove rule ${r.number}`" @click="removing = r"><Trash2 class="size-4" aria-hidden="true" /></Button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else class="flex items-center gap-2 text-sm text-muted-foreground"><ShieldCheck class="size-4" aria-hidden="true" />{{ empty ?? 'No rules yet.' }}</p>

    <Button v-if="canManage" size="sm" variant="outline" class="self-start bg-card shadow-none" @click="editing = null; form = blank(); errors = {}; adding = true"><Plus class="size-4" aria-hidden="true" />Add rule</Button>
    <Dialog v-model:open="adding">
      <DialogContent class="sm:max-w-xl">
        <DialogHeader><DialogTitle>{{ editing ? `Edit rule ${editing.number}` : 'Add an ACL rule' }}</DialogTitle><DialogDescription>Rules apply in number order; traffic no rule allows is denied.</DialogDescription></DialogHeader>
        <form class="flex min-w-0 flex-col gap-4" @submit.prevent="submit">
          <div class="grid gap-4 sm:grid-cols-3">
            <FormField id="acl-direction" label="Direction">
              <Select v-model="form.direction"><SelectTrigger id="acl-direction" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem value="ingress">Inbound</SelectItem><SelectItem value="egress">Outbound</SelectItem></SelectContent></Select>
            </FormField>
            <FormField id="acl-action" label="Action">
              <Select v-model="form.action"><SelectTrigger id="acl-action" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem value="allow">Allow</SelectItem><SelectItem value="deny">Deny</SelectItem></SelectContent></Select>
            </FormField>
            <FormField id="acl-number" label="Number" :error="errors.number" optional><Input id="acl-number" v-model="form.number" class="h-10 font-mono" inputmode="numeric" placeholder="Next free" /></FormField>
          </div>
          <div class="grid gap-4 sm:grid-cols-[140px_minmax(0,1fr)]">
            <FormField id="acl-protocol" label="Protocol" :error="errors.protocol">
              <Select v-model="form.protocol"><SelectTrigger id="acl-protocol" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem><SelectItem value="icmp">ICMP</SelectItem><SelectItem value="all">All</SelectItem></SelectContent></Select>
            </FormField>
            <FormField v-if="form.protocol === 'tcp' || form.protocol === 'udp'" id="acl-ports" label="Ports" :error="errors.start_port ?? errors.end_port">
              <PortRangeInput id="acl-ports" v-model:start="form.start" v-model:end="form.end" label="Ports" :invalid="!!(errors.start_port ?? errors.end_port)" />
            </FormField>
            <div v-else-if="form.protocol === 'icmp'" class="grid grid-cols-2 gap-4">
              <FormField id="acl-icmp-type" label="ICMP type" :error="errors.icmp_type" optional><Input id="acl-icmp-type" v-model="form.icmpType" class="h-10 font-mono" inputmode="numeric" placeholder="Any (8: ping)" /></FormField>
              <FormField id="acl-icmp-code" label="ICMP code" :error="errors.icmp_code" optional><Input id="acl-icmp-code" v-model="form.icmpCode" class="h-10 font-mono" inputmode="numeric" placeholder="Any" /></FormField>
            </div>
            <p v-else class="self-end pb-2.5 text-sm text-muted-foreground">Every protocol and port.</p>
          </div>
          <FormField id="acl-cidrs" :label="form.direction === 'ingress' ? 'From (CIDR)' : 'To (CIDR)'" :error="errors.cidrs ?? Object.entries(errors).find(([k]) => k.startsWith('cidrs.'))?.[1]" optional>
            <Input id="acl-cidrs" v-model="form.cidrs" class="h-10 font-mono" spellcheck="false" placeholder="Anywhere, or 10.10.2.0/24, 203.0.113.0/24" />
          </FormField>
          <FormField id="acl-reason" label="Reason" :error="errors.reason" optional><Input id="acl-reason" v-model="form.reason" class="h-10" maxlength="255" placeholder="Why this rule exists" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="adding = false">Cancel</Button>
            <Button type="submit" :disabled="saving || ((form.protocol === 'tcp' || form.protocol === 'udp') && !form.start)">{{ saving ? 'Saving…' : editing ? 'Save' : 'Add rule' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <ConfirmDialog :open="removing !== null" :title="removing ? `Remove rule ${removing.number}?` : ''" description="Traffic it handled falls to the next rules, or is denied."
      confirm="Remove rule" destructive @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="removeIt" />
  </div>
</template>
