<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Plus, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import PortRangeInput from '@/components/forms/PortRangeInput.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { networkApi, type EgressRule, type Network } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/**
 * An isolated network's egress rules (CloudStack's Egress rules tab): what its machines may send out. The network
 * type sets the default; each rule is the exception (blocks with "allow all", allows with "deny all").
 */
const props = defineProps<{ org: string; network: Network; canManage: boolean }>()
const queries = useQueryClient()
const key = computed(() => ['egress-rules', props.org, props.network.id])
const { data } = useQuery({ queryKey: key, queryFn: () => networkApi.egressRules(props.org, props.network.id), refetchInterval: (q) => (q.state.data?.data.some((r) => r.busy) ? 3000 : false) })
const refresh = () => queries.invalidateQueries({ queryKey: key.value })
const allow = computed(() => data.value?.meta.default_allow ?? true)
const ports = (r: EgressRule) => (r.protocol === 'icmp' || r.protocol === 'all' ? 'All' : r.start_port === r.end_port ? String(r.start_port) : `${r.start_port}–${r.end_port}`)

const adding = ref(false)
const form = ref({ protocol: 'tcp', start: '', end: '', cidrs: '', dest: '' })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
const list = (text: string) => text.split(/[\s,]+/).map((x) => x.trim()).filter(Boolean)
async function add(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const f = form.value
    const portless = f.protocol === 'icmp' || f.protocol === 'all'
    await networkApi.addEgressRule(props.org, props.network.id, { protocol: f.protocol, start_port: portless ? null : Number(f.start) || null, end_port: portless ? null : Number(f.end) || null,
      cidrs: list(f.cidrs), dest_cidrs: list(f.dest) })
    startTask(`Adding an egress rule to ${props.network.name}`)
    adding.value = false
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? { protocol: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
const removing = ref<EgressRule | null>(null)
async function remove(): Promise<void> {
  if (!removing.value) return
  try {
    await networkApi.deleteEgressRule(props.org, removing.value.id)
    startTask(`Deleting an egress rule of ${props.network.name}`)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Egress rules" :hint="allow ? 'Its machines may send anything out; each rule blocks some traffic.' : 'Its machines may send nothing out; each rule allows some traffic.'">
      <Button v-if="canManage" size="sm" variant="outline" class="bg-card shadow-none" @click="form = { protocol: 'tcp', start: '', end: '', cidrs: '', dest: '' }; errors = {}; adding = true"><Plus class="size-4" aria-hidden="true" />Add rule</Button>
    </SectionHeader>
    <p v-if="data && !data.data.length" class="text-sm text-muted-foreground">No rules: {{ allow ? 'everything may go out.' : 'nothing may go out.' }}</p>
    <div v-else-if="data" class="table-bleed">
      <table class="list-table min-w-[620px]">
        <thead><tr><th>Protocol</th><th>Ports</th><th>From</th><th>To</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <tr v-for="r in data.data" :key="r.id">
            <td class="font-semibold uppercase">{{ r.protocol }}</td>
            <td class="font-mono">{{ ports(r) }}</td>
            <td class="font-mono text-[13px]">{{ r.cidrs.join(', ') }}</td>
            <td class="font-mono text-[13px]">{{ r.dest_cidrs.length ? r.dest_cidrs.join(', ') : 'Anywhere' }}</td>
            <td :title="r.failure_message ?? undefined"><StatusBadge :status="r.status" :busy="r.busy" /></td>
            <td class="w-12 text-right"><Button v-if="canManage && ['active', 'failed'].includes(r.status)" variant="danger-ghost" size="icon-sm" :aria-label="`Delete the ${r.protocol} ${ports(r)} rule`" @click="removing = r"><Trash2 class="size-4" aria-hidden="true" /></Button></td>
          </tr>
        </tbody>
      </table>
    </div>

    <Dialog v-model:open="adding">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>Add an egress rule</DialogTitle><DialogDescription>{{ allow ? 'Traffic it matches is blocked.' : 'Traffic it matches is allowed out.' }}</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="add">
          <FormField id="eg-protocol" label="Protocol" :error="errors.protocol">
            <Select v-model="form.protocol"><SelectTrigger id="eg-protocol" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem><SelectItem value="icmp">ICMP</SelectItem><SelectItem value="all">All</SelectItem></SelectContent></Select>
          </FormField>
          <FormField v-if="form.protocol === 'tcp' || form.protocol === 'udp'" id="eg-ports" label="Ports" :error="errors.start_port ?? errors.end_port" hint="One port, or a range.">
            <PortRangeInput id="eg-ports" v-model:start="form.start" v-model:end="form.end" label="Ports" start-placeholder="25" end-placeholder="25" :invalid="!!(errors.start_port ?? errors.end_port)" />
          </FormField>
          <FormField id="eg-cidrs" label="From (in the network)" optional :error="errors.cidrs ?? errors['cidrs.0']" :hint="`The whole network (${network.cidr}) when empty.`">
            <Input id="eg-cidrs" v-model="form.cidrs" class="h-10 font-mono" :placeholder="network.cidr ?? ''" />
          </FormField>
          <FormField id="eg-dest" label="To" optional :error="errors.dest_cidrs ?? errors['dest_cidrs.0']" hint="Anywhere when empty. Several ranges: separate with commas.">
            <Input id="eg-dest" v-model="form.dest" class="h-10 font-mono" placeholder="0.0.0.0/0" />
          </FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="adding = false">Cancel</Button>
            <Button type="submit" :disabled="busy">{{ busy ? 'Adding…' : 'Add rule' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="removing !== null" title="Delete this egress rule?" :description="allow ? 'The traffic it blocked can go out again.' : 'The traffic it allowed can no longer go out.'" confirm="Delete rule" destructive
      @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="remove" />
  </section>
</template>
