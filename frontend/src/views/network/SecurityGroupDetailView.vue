<script setup lang="ts">
import { useQuery, useQueryClient } from '@tanstack/vue-query'
import { Pencil, Plus, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { toast } from 'vue-sonner'

import StatusBadge from '@/components/compute/StatusBadge.vue'
import FormField from '@/components/forms/FormField.vue'
import PortRangeInput from '@/components/forms/PortRangeInput.vue'
import DetailHeader from '@/components/layout/DetailHeader.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import SectionTabs from '@/components/layout/SectionTabs.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { errorMessage, fieldErrors } from '@/lib/api'
import { securityGroupApi, type SecurityGroupRule } from '@/lib/compute'
import { startTask } from '@/lib/tasks'
import { useAuth } from '@/stores/auth'

/** One security group: its ingress rules (what may reach its machines) and egress rules (what they may reach). */
const auth = useAuth()
const route = useRoute()
const org = computed(() => auth.organization!.id)
const id = computed(() => String(route.params.securityGroup))
const canManage = computed(() => auth.can('resources.manage'))
const queries = useQueryClient()
const key = computed(() => ['security-group', org.value, id.value])
const { data: group, error } = useQuery({ queryKey: key, queryFn: () => securityGroupApi.show(org.value, id.value), refetchInterval: (q) => (q.state.data?.rules.some((r) => r.busy) ? 3000 : false) })
const refresh = () => queries.invalidateQueries({ queryKey: key.value })
const tab = ref<'ingress' | 'egress'>('ingress')
const rules = computed(() => (group.value?.rules ?? []).filter((r) => r.direction === tab.value))
const ports = (r: SecurityGroupRule) => (r.protocol === 'icmp' || r.protocol === 'all' ? 'All' : r.start_port === r.end_port ? String(r.start_port) : `${r.start_port}–${r.end_port}`)

const adding = ref(false)
const form = ref({ protocol: 'tcp', start: '', end: '', cidr: '0.0.0.0/0' })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
async function add(): Promise<void> {
  busy.value = true
  errors.value = {}
  try {
    const f = form.value
    const portless = f.protocol === 'icmp' || f.protocol === 'all'
    await securityGroupApi.addRule(org.value, id.value, { direction: tab.value, protocol: f.protocol, start_port: portless ? null : Number(f.start) || null, end_port: portless ? null : Number(f.end) || null, cidr: f.cidr.trim() })
    startTask(`Adding an ${tab.value} rule to ${group.value?.name}`)
    adding.value = false
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? { protocol: errorMessage(e) }
  } finally {
    busy.value = false
  }
}
const renaming = ref(false)
const newName = ref('')
const renameError = ref('')
async function rename(): Promise<void> {
  busy.value = true
  renameError.value = ''
  try {
    queries.setQueryData(key.value, await securityGroupApi.rename(org.value, id.value, newName.value.trim()))
    toast.success(`Renamed the security group to ${newName.value.trim()}`)
    renaming.value = false
    await queries.invalidateQueries({ queryKey: ['security-groups', org.value] })
  } catch (e) {
    renameError.value = fieldErrors(e)?.name ?? errorMessage(e)
  } finally {
    busy.value = false
  }
}
const removing = ref<SecurityGroupRule | null>(null)
async function remove(): Promise<void> {
  if (!removing.value) return
  try {
    await securityGroupApi.removeRule(org.value, removing.value.id)
    startTask(`Deleting an ${removing.value.direction} rule of ${group.value?.name}`)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <Alert v-if="error" variant="destructive"><AlertDescription>{{ errorMessage(error) }}</AlertDescription></Alert>
    <Skeleton v-else-if="!group" class="h-40 rounded-[22px]" />
    <template v-else>
      <DetailHeader :title="group.name" mono>
        <template #icon><ShieldCheck aria-hidden="true" /></template>
        {{ group.description ?? 'Security group' }} · {{ group.machines }} {{ group.machines === 1 ? 'machine' : 'machines' }}
        <template v-if="canManage" #actions><Button variant="outline" class="bg-card shadow-none" @click="newName = group.name; renameError = ''; renaming = true"><Pencil class="size-4" aria-hidden="true" />Edit</Button></template>
      </DetailHeader>
      <SectionTabs v-model="tab" label="Rules" :options="[{ value: 'ingress', label: 'Ingress rules', count: group.rules.filter((r) => r.direction === 'ingress').length }, { value: 'egress', label: 'Egress rules', count: group.rules.filter((r) => r.direction === 'egress').length }]" />
      <section class="flex flex-col gap-3 rounded-[22px] border bg-card p-6">
        <SectionHeader :title="tab === 'ingress' ? 'Ingress rules' : 'Egress rules'" :hint="tab === 'ingress' ? 'Traffic that may reach its machines; anything else is refused.' : 'Traffic its machines may send. With no egress rules, they may send anything.'">
          <Button v-if="canManage" size="sm" variant="outline" class="bg-card shadow-none" @click="form = { protocol: 'tcp', start: '', end: '', cidr: '0.0.0.0/0' }; errors = {}; adding = true"><Plus class="size-4" aria-hidden="true" />Add rule</Button>
        </SectionHeader>
        <p v-if="!rules.length" class="text-sm text-muted-foreground">{{ tab === 'ingress' ? 'No ingress rules: nothing may reach its machines.' : 'No egress rules: its machines may send anything.' }}</p>
        <div v-else class="table-bleed">
          <table class="list-table min-w-[560px]">
            <thead><tr><th>Protocol</th><th>Ports</th><th>{{ tab === 'ingress' ? 'From' : 'To' }}</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="r in rules" :key="r.id">
                <td class="font-semibold uppercase">{{ r.protocol }}</td>
                <td class="font-mono">{{ ports(r) }}</td>
                <td class="font-mono">{{ r.cidr }}</td>
                <td :title="r.failure_message ?? undefined"><StatusBadge :status="r.status" :busy="r.busy" /></td>
                <td class="w-12 text-right"><Button v-if="canManage && ['active', 'failed'].includes(r.status)" variant="danger-ghost" size="icon-sm" :aria-label="`Delete the ${r.protocol} ${ports(r)} rule`" @click="removing = r"><Trash2 class="size-4" aria-hidden="true" /></Button></td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>

    <Dialog v-model:open="adding">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>Add an {{ tab }} rule</DialogTitle><DialogDescription>{{ tab === 'ingress' ? 'Lets this traffic reach the group\'s machines.' : 'Lets the group\'s machines send this traffic.' }}</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="add">
          <FormField id="sg-protocol" label="Protocol" :error="errors.protocol">
            <Select v-model="form.protocol"><SelectTrigger id="sg-protocol" class="data-[size=default]:h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem><SelectItem value="icmp">ICMP</SelectItem><SelectItem value="all">All</SelectItem></SelectContent></Select>
          </FormField>
          <FormField v-if="form.protocol === 'tcp' || form.protocol === 'udp'" id="sg-ports" label="Ports" :error="errors.start_port ?? errors.end_port" hint="Start – end; one port: leave the end empty.">
            <PortRangeInput id="sg-ports" v-model:start="form.start" v-model:end="form.end" label="Ports" start-placeholder="80" end-placeholder="443" :invalid="!!(errors.start_port ?? errors.end_port)" />
          </FormField>
          <FormField id="sg-cidr" :label="tab === 'ingress' ? 'From (CIDR)' : 'To (CIDR)'" :error="errors.cidr" hint="0.0.0.0/0 for anywhere.">
            <Input id="sg-cidr" v-model="form.cidr" class="h-10 font-mono" placeholder="0.0.0.0/0" />
          </FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="adding = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !form.cidr.trim()">{{ busy ? 'Adding…' : 'Add rule' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <Dialog v-model:open="renaming">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>Edit security group</DialogTitle><DialogDescription>Its machines and rules stay as they are.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="rename">
          <FormField id="sg-name" label="Name" :error="renameError"><Input id="sg-name" v-model="newName" class="h-10" maxlength="60" /></FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="renaming = false">Cancel</Button>
            <Button type="submit" :disabled="busy || !newName.trim()">{{ busy ? 'Saving…' : 'Save' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="removing !== null" title="Delete this rule?" :description="removing?.direction === 'ingress' ? 'That traffic can no longer reach the group\'s machines.' : 'Its machines can no longer send that traffic (with no egress rules left, they may send anything).'"
      confirm="Delete rule" destructive @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="remove" />
  </div>
</template>
