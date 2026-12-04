<script setup lang="ts">
import { Plus, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import PortRangeInput from '@/components/forms/PortRangeInput.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import type { NetworkAclRule } from '@/lib/compute'

/** An ACL list's rules (CloudStack's ACL rules): a table in number order, a form to add one, removal after asking. */
const props = defineProps<{ rules: NetworkAclRule[]; canManage: boolean; add: (body: Record<string, unknown>) => Promise<unknown>; remove: (rule: NetworkAclRule) => Promise<unknown>; empty?: string }>()
const emit = defineEmits<{ changed: [] }>()

const adding = ref(false)
const blank = () => ({ number: '', direction: 'ingress' as NetworkAclRule['direction'], action: 'allow' as NetworkAclRule['action'], protocol: 'tcp' as NetworkAclRule['protocol'], start: '', end: '', cidrs: '' })
const form = ref(blank())
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const portless = computed(() => ['icmp', 'all'].includes(form.value.protocol))

async function submit() {
  const f = form.value
  const cidrs = f.cidrs.split(/[\s,]+/).filter(Boolean)
  saving.value = true
  errors.value = {}
  try {
    await props.add({ direction: f.direction, action: f.action, protocol: f.protocol, ...(portless.value ? {} : { start_port: f.start ? Number(f.start) : null, end_port: f.end ? Number(f.end) : null }),
      ...(cidrs.length ? { cidrs } : {}), ...(f.number ? { number: Number(f.number) } : {}) })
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
    <div v-if="rules.length" class="overflow-x-auto rounded-2xl border">
      <table class="w-full min-w-[680px] text-sm">
        <thead class="bg-muted/50"><tr class="text-left text-[12px] text-muted-foreground">
          <th class="px-3 py-2 font-semibold">#</th><th class="font-semibold">Direction</th><th class="font-semibold">Action</th><th class="font-semibold">Protocol</th><th class="font-semibold">Ports</th><th class="font-semibold">From / to</th><th class="font-semibold">Status</th><th><span class="sr-only">Actions</span></th>
        </tr></thead>
        <tbody>
          <tr v-for="r in rules" :key="r.id" class="border-t">
            <td class="px-3 py-2 font-mono">{{ r.number }}</td>
            <td>{{ r.direction === 'ingress' ? 'Inbound' : 'Outbound' }}</td>
            <td><span class="rounded-full px-2 py-0.5 text-[12px] font-semibold" :class="r.action === 'deny' ? 'bg-destructive/10 text-destructive' : 'bg-success text-success-foreground'">{{ r.action === 'allow' ? 'Allow' : 'Deny' }}</span></td>
            <td><span class="rounded-md bg-muted px-1.5 py-0.5 font-mono text-[12px] uppercase">{{ r.protocol }}</span></td>
            <td class="font-mono">{{ ports(r) }}</td>
            <td class="font-mono">{{ where(r) }}</td>
            <td :title="r.failure_message ?? undefined"><StatusBadge :status="r.status === 'waiting' ? 'pending' : r.status" :busy="['waiting', 'adding', 'deleting'].includes(r.status)" /></td>
            <td class="w-10 pr-2 text-right">
              <Button v-if="canManage && r.status === 'active'" variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Remove rule ${r.number}`" @click="removing = r"><Trash2 class="size-4" aria-hidden="true" /></Button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else class="flex items-center gap-2 text-sm text-muted-foreground"><ShieldCheck class="size-4" aria-hidden="true" />{{ empty ?? 'No rules yet.' }}</p>

    <Button v-if="canManage && !adding" size="sm" variant="outline" class="self-start bg-card shadow-none" @click="adding = true"><Plus class="size-4" aria-hidden="true" />Add rule</Button>
    <form v-if="adding" class="flex flex-col gap-3 rounded-2xl border p-4" @submit.prevent="submit">
      <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-[88px_120px_110px_104px_minmax(0,1fr)]">
        <FormField id="acl-number" label="Number" :error="errors.number" optional><Input id="acl-number" v-model="form.number" class="h-10 font-mono" inputmode="numeric" placeholder="Next" /></FormField>
        <FormField id="acl-direction" label="Direction">
          <Select v-model="form.direction"><SelectTrigger id="acl-direction" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="ingress">Inbound</SelectItem><SelectItem value="egress">Outbound</SelectItem></SelectContent></Select>
        </FormField>
        <FormField id="acl-action" label="Action">
          <Select v-model="form.action"><SelectTrigger id="acl-action" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="allow">Allow</SelectItem><SelectItem value="deny">Deny</SelectItem></SelectContent></Select>
        </FormField>
        <FormField id="acl-protocol" label="Protocol" :error="errors.protocol">
          <Select v-model="form.protocol"><SelectTrigger id="acl-protocol" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem><SelectItem value="icmp">ICMP</SelectItem><SelectItem value="all">All</SelectItem></SelectContent></Select>
        </FormField>
        <FormField id="acl-ports" label="Ports" :error="errors.start_port ?? errors.end_port">
          <PortRangeInput v-if="!portless" id="acl-ports" v-model:start="form.start" v-model:end="form.end" label="Ports" :invalid="!!(errors.start_port ?? errors.end_port)" />
          <p v-else class="flex h-10 items-center text-sm text-muted-foreground">All</p>
        </FormField>
      </div>
      <FormField id="acl-cidrs" :label="form.direction === 'ingress' ? 'From (CIDR)' : 'To (CIDR)'" :error="errors.cidrs ?? Object.entries(errors).find(([k]) => k.startsWith('cidrs.'))?.[1]" optional>
        <Input id="acl-cidrs" v-model="form.cidrs" class="h-10 font-mono" spellcheck="false" placeholder="Anywhere, or 10.10.2.0/24, 203.0.113.0/24" />
      </FormField>
      <div class="flex gap-2">
        <Button type="submit" :disabled="saving || (!portless && !form.start)">{{ saving ? 'Adding…' : 'Add rule' }}</Button>
        <Button type="button" variant="ghost" @click="adding = false; errors = {}">Cancel</Button>
      </div>
    </form>

    <ConfirmDialog :open="removing !== null" :title="removing ? `Remove rule ${removing.number}?` : ''" description="Traffic it handled falls to the next rules, or is denied."
      confirm="Remove rule" destructive @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="removeIt" />
  </div>
</template>
