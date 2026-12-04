<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { Plus, Scale, Trash2, X } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ChargeRows from '@/components/billing/ChargeRows.vue'
import FormField from '@/components/forms/FormField.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { publicIpApi, type LoadBalancer, type PublicIp } from '@/lib/compute'

/**
 * An extra IP's load balancers (docs/NETWORKING.md, N3), managed on the IP's own page: each shares one public port
 * between machines of the IP's network. A table of rules, each with its machines in rotation; a dialog adds one.
 */
const props = defineProps<{ org: string; ip: PublicIp; machines: { id: string; name: string; private_ip: string | null; status: string }[]; canManage: boolean; queryKey: unknown[] }>()
const queryClient = useQueryClient()
const usable = computed(() => props.machines.filter((m) => ['running', 'stopped'].includes(m.status)))
const algorithms = { roundrobin: 'Round robin', leastconn: 'Least connections', source: 'Same client, same machine' } as const
const refresh = () => queryClient.invalidateQueries({ queryKey: props.queryKey })

const creating = ref(false)
const blank = () => ({ name: '', algorithm: 'roundrobin' as LoadBalancer['algorithm'], protocol: 'tcp' as 'tcp' | 'udp', publicPort: '', privatePort: '', machines: [] as string[] })
const form = ref(blank())
const errors = ref<Record<string, string>>({})
const failure = ref('')
const saving = ref(false)
function openNew() { form.value = blank(); errors.value = {}; failure.value = ''; creating.value = true }
function toggle(id: string, on: boolean) { form.value.machines = on ? [...form.value.machines, id] : form.value.machines.filter((m) => m !== id) }
async function create() {
  saving.value = true
  errors.value = {}
  failure.value = ''
  try {
    await publicIpApi.addBalancer(props.org, props.ip.id, { name: form.value.name, algorithm: form.value.algorithm, protocol: form.value.protocol, public_port: Number(form.value.publicPort),
      private_port: form.value.privatePort ? Number(form.value.privatePort) : null, virtual_machine_ids: form.value.machines })
    toast.success('Load balancer added. Allow its public port in the Firewall tab for traffic to get through.')
    creating.value = false
    await refresh()
  } catch (e) {
    errors.value = fieldErrors(e) ?? {}
    if (!Object.keys(errors.value).length) failure.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function act(fn: () => Promise<unknown>, done: string) {
  try {
    await fn()
    toast.success(done)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const joining = ref<Record<string, string>>({})
const removing = ref<LoadBalancer | null>(null)
const memberText = { waiting: 'Waiting…', adding: 'Joining…', active: 'In rotation', removing: 'Leaving…', removed: 'Removed', failed: 'Failed' } as const
const lbStatus = (lb: LoadBalancer) => (lb.status === 'active' ? (lb.busy ? 'Updating…' : 'Active') : lb.status === 'adding' ? 'Adding…' : lb.status === 'deleting' ? 'Removing…' : 'Failed')
const inRotation = (lb: LoadBalancer) => lb.machines.filter((m) => m.status === 'active').length
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Load balancers" :hint="`Share a public port of ${ip.address} between machines of ${ip.network.name}. Allow the port in the Firewall tab.`">
      <Button v-if="canManage && ip.status === 'ready'" size="sm" @click="openNew"><Plus class="size-4" aria-hidden="true" />New load balancer</Button>
    </SectionHeader>

    <div v-if="!ip.load_balancers.length" class="flex flex-col items-center gap-2 rounded-2xl border border-dashed p-8 text-center">
      <Scale class="size-6 text-muted-foreground" aria-hidden="true" />
      <p class="text-sm text-muted-foreground">No load balancers yet. One shares a public port, like 80 or 443, between several machines.</p>
    </div>

    <article v-for="lb in ip.load_balancers" :key="lb.id" class="flex flex-col gap-3 rounded-2xl border p-4">
      <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
        <span class="font-mono text-base font-semibold">{{ lb.name }}</span>
        <span class="font-mono text-sm text-muted-foreground">{{ lb.protocol.toUpperCase() }} {{ ip.address }}:{{ lb.public_port }} → :{{ lb.private_port }}</span>
        <span class="text-sm text-muted-foreground">{{ algorithms[lb.algorithm] }} · {{ inRotation(lb) }} of {{ lb.machines.length }} in rotation</span>
        <span class="ml-auto text-sm" :class="lb.status === 'failed' ? 'text-destructive' : lb.busy ? 'text-muted-foreground' : 'font-medium'" :title="lb.failure_message ?? undefined">{{ lbStatus(lb) }}</span>
        <Button v-if="canManage && lb.status === 'active' && !lb.busy" variant="ghost" size="icon" class="size-8 text-destructive hover:text-destructive" :aria-label="`Delete load balancer ${lb.name}`" @click="removing = lb">
          <Trash2 class="size-4" aria-hidden="true" />
        </Button>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[420px] text-sm">
          <thead><tr class="text-left text-[12px] text-muted-foreground"><th class="py-1.5 font-semibold">Machine</th><th class="font-semibold">Private IP</th><th class="font-semibold">Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
            <tr v-for="m in lb.machines" :key="m.id" class="border-t">
              <td class="py-2 font-mono">{{ m.name }}</td>
              <td class="font-mono text-muted-foreground">{{ m.private_ip ?? '—' }}</td>
              <td :class="m.status === 'failed' ? 'text-destructive' : m.status === 'active' ? '' : 'text-muted-foreground'" :title="m.failure_message ?? undefined">{{ memberText[m.status] }}</td>
              <td class="w-10 text-right">
                <Button v-if="canManage && m.status === 'active' && inRotation(lb) > 1" variant="ghost" size="icon" class="size-8" :aria-label="`Take ${m.name} out of ${lb.name}`"
                  @click="act(() => publicIpApi.removeBalanced(org, lb.id, m.id), `${m.name} is leaving the rotation.`)"><X class="size-4" aria-hidden="true" /></Button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="canManage && lb.status === 'active' && usable.some((u) => !lb.machines.some((m) => m.id === u.id))" class="flex flex-wrap items-center gap-2">
        <Select v-model="joining[lb.id]">
          <SelectTrigger class="h-9 w-full sm:w-64" :aria-label="`Machine to add to ${lb.name}`"><SelectValue placeholder="Add a machine" /></SelectTrigger>
          <SelectContent><SelectItem v-for="u in usable.filter((u) => !lb.machines.some((m) => m.id === u.id))" :key="u.id" :value="u.id">{{ u.name }} ({{ u.private_ip }})</SelectItem></SelectContent>
        </Select>
        <Button size="sm" variant="outline" class="bg-card shadow-none" :disabled="!joining[lb.id]" @click="act(() => publicIpApi.addBalanced(org, lb.id, joining[lb.id]!), 'The machine is joining the rotation.'); joining[lb.id] = ''">Add to rotation</Button>
      </div>
    </article>

    <Dialog v-model:open="creating">
      <DialogContent class="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>New load balancer on {{ ip.address }}</DialogTitle>
          <DialogDescription>Traffic to the public port is shared between the machines you pick.</DialogDescription>
        </DialogHeader>
        <form class="flex min-w-0 flex-col gap-4" @submit.prevent="create">
          <p v-if="failure" class="rounded-xl bg-destructive/10 p-3 text-[13px] text-destructive" role="alert">{{ failure }}</p>
          <div class="grid gap-4 sm:grid-cols-2">
            <FormField id="lb-name" label="Name" :error="errors.name"><Input id="lb-name" v-model="form.name" class="h-10 font-mono" placeholder="web" spellcheck="false" /></FormField>
            <FormField id="lb-protocol" label="Protocol" :error="errors.protocol">
              <Select v-model="form.protocol"><SelectTrigger id="lb-protocol" class="h-10 w-full"><SelectValue /></SelectTrigger>
                <SelectContent><SelectItem value="tcp">TCP</SelectItem><SelectItem value="udp">UDP</SelectItem></SelectContent></Select>
            </FormField>
            <FormField id="lb-public" label="Public port" :error="errors.public_port"><Input id="lb-public" v-model="form.publicPort" class="h-10 font-mono" inputmode="numeric" placeholder="80" /></FormField>
            <FormField id="lb-private" label="Machine port" :error="errors.private_port" optional><Input id="lb-private" v-model="form.privatePort" class="h-10 font-mono" inputmode="numeric" :placeholder="form.publicPort || '80'" /></FormField>
          </div>
          <FormField id="lb-algorithm" label="How it shares traffic" :error="errors.algorithm">
            <Select v-model="form.algorithm"><SelectTrigger id="lb-algorithm" class="h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="(label, k) in algorithms" :key="k" :value="k">{{ label }}</SelectItem></SelectContent></Select>
          </FormField>
          <fieldset class="flex flex-col gap-2">
            <legend class="mb-1 text-sm font-medium">Machines</legend>
            <label v-for="m in usable" :key="m.id" class="flex items-center gap-2 text-sm">
              <Checkbox :model-value="form.machines.includes(m.id)" @update:model-value="(v) => toggle(m.id, v === true)" /><span class="font-mono">{{ m.name }}</span><span class="text-muted-foreground">{{ m.private_ip }}</span>
            </label>
            <p v-if="!usable.length" class="text-sm text-muted-foreground">No machines on {{ ip.network.name }} yet.</p>
            <p v-if="errors.virtual_machine_ids" class="text-sm text-destructive">{{ errors.virtual_machine_ids }}</p>
          </fieldset>
          <ChargeRows :rows="[{ label: 'Price', value: 'No charge', strong: true }, { label: 'Billed', value: 'Load balancers are included with the public IP' }]" />
          <DialogFooter>
            <Button type="button" variant="outline" @click="creating = false">Cancel</Button>
            <Button type="submit" :disabled="saving || !form.name || !form.publicPort || !form.machines.length">{{ saving ? 'Adding…' : 'Add load balancer' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <ConfirmDialog :open="removing !== null" :title="removing ? `Delete load balancer ${removing.name}?` : ''"
      :description="removing ? `Traffic to ${ip.address}:${removing.public_port} stops reaching its machines. The machines keep running.` : ''"
      confirm="Delete load balancer" destructive @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="removing && act(() => publicIpApi.deleteBalancer(org, removing!.id), 'Load balancer is being removed.')" />
  </section>
</template>
