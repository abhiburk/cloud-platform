<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { aclApi, type NetworkAclRule } from '@/lib/compute'

/** A VPC tier's network ACL (docs/NETWORKING.md, VPCs): rules in number order; what none allows is denied. */
const props = defineProps<{ org: string; networkId: string; canManage: boolean }>()
const queryClient = useQueryClient()
const key = computed(() => ['network-acl', props.org, props.networkId])
const { data: acl } = useQuery({ queryKey: key, queryFn: () => aclApi.show(props.org, props.networkId), refetchInterval: (q) => (q.state.data?.busy ? 4000 : false) })

const adding = ref(false)
const form = ref({ direction: 'ingress' as NetworkAclRule['direction'], action: 'allow' as NetworkAclRule['action'], protocol: 'tcp' as NetworkAclRule['protocol'], ports: '', cidrs: '', number: '' })
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const portless = computed(() => ['icmp', 'all'].includes(form.value.protocol))

async function add() {
  const [start, end] = form.value.ports.split('-').map((x) => x.trim())
  const cidrs = form.value.cidrs.split(/[\s,]+/).filter(Boolean)
  saving.value = true
  errors.value = {}
  try {
    await aclApi.add(props.org, props.networkId, { direction: form.value.direction, action: form.value.action, protocol: form.value.protocol,
      ...(portless.value ? {} : { start_port: start ? Number(start) : null, end_port: end ? Number(end) : null }), ...(cidrs.length ? { cidrs } : {}),
      ...(form.value.number ? { number: Number(form.value.number) } : {}) })
    toast.success(acl.value?.mode === 'allow_all' ? 'The tier is getting its own ACL. Only what its rules allow will get in.' : 'Rule added. It takes effect in a few seconds.')
    form.value = { ...form.value, ports: '', cidrs: '', number: '' }
    adding.value = false
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) toast.error(errorMessage(e))
  } finally {
    saving.value = false
  }
}
const removing = ref<NetworkAclRule | null>(null)
async function remove() {
  if (!removing.value) return
  try {
    await aclApi.remove(props.org, removing.value.id)
    toast.success('Rule removed.')
    await queryClient.invalidateQueries({ queryKey: key.value })
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const ports = (r: NetworkAclRule) => (r.start_port === null ? 'All' : r.start_port === r.end_port ? String(r.start_port) : `${r.start_port}–${r.end_port}`)
const where = (r: NetworkAclRule) => (r.cidrs.length === 1 && r.cidrs[0] === '0.0.0.0/0' ? 'Anywhere' : r.cidrs.join(', '))
const statusText: Record<NetworkAclRule['status'], string> = { waiting: 'Waiting…', adding: 'Adding…', active: 'Active', deleting: 'Removing…', deleted: 'Removed', failed: 'Failed' }
</script>

<template>
  <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Network ACL" :hint="acl?.mode === 'rules' ? 'Rules apply in number order; traffic no rule allows is denied. Allow another tier\'s range to let tiers talk.' : 'Everything is allowed (the VPC\'s default). Adding a rule gives this tier its own ACL: then only what its rules allow gets in, and outbound stays open.'">
      <Button v-if="canManage && !adding" size="sm" variant="outline" class="bg-card shadow-none" @click="adding = true"><Plus class="size-4" aria-hidden="true" />Add rule</Button>
    </SectionHeader>
    <div v-if="acl?.rules.length" class="overflow-x-auto">
      <table class="w-full min-w-[640px] text-sm">
        <thead><tr class="text-left text-[12px] text-muted-foreground"><th class="py-2 font-semibold">#</th><th class="font-semibold">Direction</th><th class="font-semibold">Action</th><th class="font-semibold">Protocol</th><th class="font-semibold">Ports</th><th class="font-semibold">From / to</th><th class="font-semibold">Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="r in acl.rules" :key="r.id" class="border-t">
            <td class="py-2.5 font-mono">{{ r.number }}</td>
            <td>{{ r.direction === 'ingress' ? 'Inbound' : 'Outbound' }}</td>
            <td :class="r.action === 'deny' ? 'text-destructive' : ''">{{ r.action === 'allow' ? 'Allow' : 'Deny' }}</td>
            <td class="font-mono uppercase">{{ r.protocol }}</td>
            <td class="font-mono">{{ ports(r) }}</td>
            <td class="font-mono">{{ where(r) }}</td>
            <td :class="r.status === 'failed' ? 'text-destructive' : r.status === 'active' ? '' : 'text-muted-foreground'" :title="r.failure_message ?? undefined">{{ statusText[r.status] }}</td>
            <td class="text-right">
              <Button v-if="canManage && r.status === 'active'" variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Remove rule ${r.number}`" @click="removing = r"><Trash2 class="size-4" aria-hidden="true" /></Button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else-if="acl" class="flex items-center gap-2 text-sm text-muted-foreground"><ShieldCheck class="size-4" aria-hidden="true" />No rules: all traffic is allowed.</p>

    <form v-if="adding" class="flex flex-col gap-4 rounded-2xl border p-4" @submit.prevent="add">
      <div class="grid gap-4 sm:grid-cols-4">
        <FormField id="acl-direction" label="Direction">
          <Select v-model="form.direction"><SelectTrigger id="acl-direction" class="h-10"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="ingress">Inbound</SelectItem><SelectItem value="egress">Outbound</SelectItem></SelectContent></Select>
        </FormField>
        <FormField id="acl-action" label="Action">
          <Select v-model="form.action"><SelectTrigger id="acl-action" class="h-10"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="allow">Allow</SelectItem><SelectItem value="deny">Deny</SelectItem></SelectContent></Select>
        </FormField>
        <FormField id="acl-protocol" label="Protocol" :error="errors.protocol">
          <Select v-model="form.protocol"><SelectTrigger id="acl-protocol" class="h-10"><SelectValue /></SelectTrigger>
            <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem><SelectItem value="icmp">ICMP</SelectItem><SelectItem value="all">All</SelectItem></SelectContent></Select>
        </FormField>
        <FormField id="acl-ports" label="Ports" :error="errors.start_port ?? errors.end_port" :hint="portless ? 'No ports for this protocol.' : 'One, or a range like 8000-8100.'">
          <Input id="acl-ports" v-model="form.ports" class="h-10 font-mono" :disabled="portless" inputmode="numeric" placeholder="443" />
        </FormField>
      </div>
      <div class="grid gap-4 sm:grid-cols-[1fr_140px]">
        <FormField id="acl-cidrs" :label="form.direction === 'ingress' ? 'From' : 'To'" :error="errors.cidrs ?? Object.entries(errors).find(([k]) => k.startsWith('cidrs.'))?.[1]" hint="IPv4 ranges, separated by commas. Empty: anywhere." optional>
          <Input id="acl-cidrs" v-model="form.cidrs" class="h-10 font-mono" spellcheck="false" placeholder="10.10.2.0/24" />
        </FormField>
        <FormField id="acl-number" label="Number" :error="errors.number" hint="Order; next free when empty." optional>
          <Input id="acl-number" v-model="form.number" class="h-10 font-mono" inputmode="numeric" />
        </FormField>
      </div>
      <div class="flex gap-2">
        <Button type="submit" :disabled="saving">Add rule</Button>
        <Button type="button" variant="ghost" @click="adding = false; errors = {}">Cancel</Button>
      </div>
    </form>

    <ConfirmDialog :open="removing !== null" :title="removing ? `Remove rule ${removing.number}?` : ''" description="Traffic it handled falls to the next rules, or is denied."
      confirm="Remove rule" destructive @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="remove" />
  </section>
</template>
