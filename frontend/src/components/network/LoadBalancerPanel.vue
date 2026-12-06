<script setup lang="ts">
import { useQueryClient } from '@tanstack/vue-query'
import { ArrowRight, Magnet, Pencil, Plus, Scale, Trash2 } from 'lucide-vue-next'
import { computed, ref } from 'vue'
import { toast } from 'vue-sonner'

import ChargeRows from '@/components/billing/ChargeRows.vue'
import FormField from '@/components/forms/FormField.vue'
import StatusBadge from '@/components/compute/StatusBadge.vue'
import SectionHeader from '@/components/layout/SectionHeader.vue'
import StickinessDialog from '@/components/network/StickinessDialog.vue'
import ConfirmDialog from '@/components/shell/ConfirmDialog.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { errorMessage, fieldErrors } from '@/lib/api'
import { usePaymentModel } from '@/lib/billing'
import { monthlyEstimate, publicIpApi, rateText, usageChargedText, type ChargeRow, type LoadBalancer, type PublicIp } from '@/lib/compute'
import { startTask } from '@/lib/tasks'

/**
 * An extra IP's load balancers (docs/NETWORKING.md, N3), managed on the IP's own page: each shares one public port
 * between machines of the IP's network. A table of rules, each with its machines in rotation; a dialog adds one.
 */
const props = defineProps<{ org: string; ip: PublicIp; machines: { id: string; name: string; private_ip: string | null; status: string }[]; canManage: boolean; queryKey: unknown[] }>()
const queryClient = useQueryClient()
const usable = computed(() => props.machines.filter((m) => ['running', 'stopped'].includes(m.status)))
const algorithms = { roundrobin: 'Round robin', leastconn: 'Least connections', source: 'Same client, same machine' } as const
const refresh = () => queryClient.invalidateQueries({ queryKey: props.queryKey })
// What a load balancer costs before it is added: its hourly rate (or no charge), as every purchase shows.
const model = usePaymentModel()
const priceRows = computed((): ChargeRow[] => {
  const p = props.ip.load_balancer_price
  if (!props.ip.load_balancers_billed) return [{ label: 'Price', value: 'No charge', strong: true }]
  return [
    { label: 'Price', value: p ? rateText(p) : 'Not priced yet', strong: true },
    ...(p?.monthly ? [{ label: 'About a month', value: monthlyEstimate(p) ?? '', strong: true }] : []),
    { label: 'Billed', value: 'Hourly, from when it is active until you delete it' },
    { label: 'Tax', value: 'Added on the invoice' },
    { label: 'Charged', value: usageChargedText(model.value) },
  ]
})

const creating = ref(false)
const blank = () => ({ name: '', algorithm: 'roundrobin' as LoadBalancer['algorithm'], protocol: 'tcp' as 'tcp' | 'udp', publicPort: '', privatePort: '', machines: [] as string[] })
const form = ref(blank())
const errors = ref<Record<string, string>>({})
const failure = ref('')
const saving = ref(false)
// Edit: its name and how it shares traffic; ports stay as made.
const editing = ref<LoadBalancer | null>(null)
const editForm = ref({ name: '', algorithm: 'roundrobin' as LoadBalancer['algorithm'] })
const editErrors = ref<Record<string, string>>({})
function openEdit(lb: LoadBalancer) { editing.value = lb; editForm.value = { name: lb.name, algorithm: lb.algorithm }; editErrors.value = {} }
async function saveEdit() {
  if (!editing.value) return
  saving.value = true
  editErrors.value = {}
  try {
    await publicIpApi.updateBalancer(props.org, editing.value.id, editForm.value)
    toast.success(`Updated load balancer ${editForm.value.name}`)
    editing.value = null
    await refresh()
  } catch (e) {
    editErrors.value = fieldErrors(e) ?? { name: errorMessage(e) }
  } finally {
    saving.value = false
  }
}
function openNew() { form.value = blank(); errors.value = {}; failure.value = ''; creating.value = true }
function toggle(id: string, on: boolean) { form.value.machines = on ? [...form.value.machines, id] : form.value.machines.filter((m) => m !== id) }
async function create() {
  saving.value = true
  errors.value = {}
  failure.value = ''
  try {
    await publicIpApi.addBalancer(props.org, props.ip.id, { name: form.value.name, algorithm: form.value.algorithm, protocol: form.value.protocol, public_port: Number(form.value.publicPort),
      private_port: form.value.privatePort ? Number(form.value.privatePort) : null, virtual_machine_ids: form.value.machines })
    toast.success(`Load balancer added. Allow its public port in ${props.ip.vpc ? 'the tier\'s network ACL' : 'the Firewall tab'} for traffic to get through.`)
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
    startTask(done)
    await refresh()
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const joining = ref<Record<string, string>>({})
const removing = ref<LoadBalancer | null>(null)
const leaving = ref<{ lb: LoadBalancer; machine: LoadBalancer['machines'][number] } | null>(null)
const sticky = ref<LoadBalancer | null>(null)
async function stickySaved(lb: LoadBalancer) {
  toast.success(lb.stickiness?.status === 'removing' ? 'Changing its stickiness.' : lb.stickiness ? 'Applying stickiness.' : 'Stickiness is off.')
  await refresh()
}
const stickyNames: Record<string, string> = { LbCookie: 'balancer cookie', AppCookie: 'app cookie', SourceBased: 'client address' }
function stickyText(lb: LoadBalancer): string {
  const s = lb.stickiness
  if (!s?.method) return 'Not sticky'
  const cookie = s.params['cookie-name']
  const state = s.status === 'applying' ? ' · applying…' : s.status === 'removing' ? ' · changing…' : ''
  return `Sticky: ${stickyNames[s.method]}${cookie ? ` ${cookie}` : ''}${state}`
}
const inRotation = (lb: LoadBalancer) => lb.machines.filter((m) => m.status === 'active').length
</script>

<template>
  <section class="flex flex-col gap-4 rounded-[22px] border bg-card p-6">
    <SectionHeader title="Load balancers" :hint="`Share a public port of ${ip.address} between machines of ${ip.network.name}. ${ip.vpc ? 'Allow the port in the tier\'s network ACL.' : 'Allow the port in the Firewall tab.'}`">
      <Button variant="outline" class="bg-card shadow-none" v-if="canManage && ip.status === 'ready' && ip.load_balancers_offered !== false" size="sm" @click="openNew"><Plus class="size-4" aria-hidden="true" />New load balancer</Button>
    </SectionHeader>

    <div v-if="!ip.load_balancers.length" class="flex flex-col items-center gap-2 rounded-2xl border border-dashed p-8 text-center">
      <Scale class="size-6 text-muted-foreground" aria-hidden="true" />
      <p class="text-sm text-muted-foreground">No load balancers yet. One shares a public port, like 80 or 443, between several machines.</p>
    </div>

    <article v-for="lb in ip.load_balancers" :key="lb.id" class="flex flex-col overflow-hidden rounded-2xl border">
      <header class="flex flex-wrap items-center gap-3 border-b bg-muted/40 px-4 py-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-secondary text-primary"><Scale class="size-4" aria-hidden="true" /></span>
        <div class="min-w-0 flex-1 basis-[calc(100%-3.5rem)] sm:basis-0">
          <p class="truncate font-mono text-base font-semibold">{{ lb.name }}</p>
          <p class="text-[12.5px] text-muted-foreground">{{ inRotation(lb) }} of {{ lb.machines.length }} {{ lb.machines.length === 1 ? 'machine' : 'machines' }} in rotation</p>
        </div>
        <StatusBadge :status="lb.status" :busy="lb.busy" :title="lb.failure_message ?? undefined" />
        <template v-if="canManage && lb.status === 'active'">
          <Button size="sm" variant="outline" class="bg-card shadow-none" :disabled="lb.busy" @click="sticky = lb"><Magnet class="size-4" aria-hidden="true" />Stickiness</Button>
          <Button variant="ghost" size="icon-sm" :disabled="lb.busy" :aria-label="`Edit load balancer ${lb.name}`" @click="openEdit(lb)"><Pencil class="size-4" aria-hidden="true" /></Button>
          <Button variant="danger-ghost" size="icon-sm" :disabled="lb.busy" :aria-label="`Delete load balancer ${lb.name}`" @click="removing = lb">
            <Trash2 class="size-4" aria-hidden="true" />
          </Button>
        </template>
      </header>

      <div class="flex flex-col gap-4 p-4 [--card-pad:1rem]">
        <!-- The rule: where traffic comes in, how it is shared, where it lands. -->
        <div class="flex flex-wrap items-center gap-2 text-sm">
          <span class="rounded-lg border bg-card px-2.5 py-1.5"><span class="block text-[11px] text-muted-foreground">Public</span><span class="font-mono font-semibold">{{ ip.address }}:{{ lb.public_port }}</span></span>
          <ArrowRight class="size-4 text-muted-foreground" aria-hidden="true" />
          <span class="rounded-lg border bg-card px-2.5 py-1.5"><span class="block text-[11px] text-muted-foreground">Machines</span><span class="font-mono font-semibold">:{{ lb.private_port }}</span></span>
          <span class="ml-1 flex flex-wrap gap-1.5">
            <span class="rounded-full bg-muted px-2.5 py-1 font-mono text-[12px] uppercase">{{ lb.protocol }}</span>
            <span class="rounded-full bg-muted px-2.5 py-1 text-[12px]">{{ algorithms[lb.algorithm] }}</span>
            <span class="rounded-full px-2.5 py-1 text-[12px]" :class="lb.stickiness ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground'" :title="lb.stickiness_failure ?? undefined">
              {{ stickyText(lb) }}</span>
          </span>
        </div>
        <p v-if="lb.stickiness_failure" class="text-[13px] text-destructive">Stickiness: {{ lb.stickiness_failure }}</p>

        <div class="table-bleed">
          <table class="list-table min-w-[420px]">
            <thead><tr><th>Machine</th><th>Private IP</th><th>Status</th><th><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
              <tr v-for="m in lb.machines" :key="m.id">
                <td class="font-mono">{{ m.name }}</td>
                <td class="font-mono text-muted-foreground">{{ m.private_ip ?? '—' }}</td>
                <td :title="m.failure_message ?? undefined"><StatusBadge :status="m.status" :busy="['waiting', 'adding', 'removing'].includes(m.status)" /></td>
                <td class="w-10 text-right">
                  <Button variant="danger-ghost" size="icon-sm" v-if="canManage && m.status === 'active' && inRotation(lb) > 1" :aria-label="`Take ${m.name} out of ${lb.name}`"
                    @click="leaving = { lb, machine: m }"><Trash2 class="size-4" aria-hidden="true" /></Button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="canManage && lb.status === 'active' && usable.some((u) => !lb.machines.some((m) => m.id === u.id))" class="flex flex-wrap items-center gap-2">
          <Select v-model="joining[lb.id]">
            <SelectTrigger class="data-[size=default]:h-9 w-full sm:w-64" :aria-label="`Machine to add to ${lb.name}`"><SelectValue placeholder="Add a machine" /></SelectTrigger>
            <SelectContent><SelectItem v-for="u in usable.filter((u) => !lb.machines.some((m) => m.id === u.id))" :key="u.id" :value="u.id">{{ u.name }} ({{ u.private_ip }})</SelectItem></SelectContent>
          </Select>
          <Button size="sm" variant="outline" class="bg-card shadow-none" :disabled="!joining[lb.id]" @click="act(() => publicIpApi.addBalanced(org, lb.id, joining[lb.id]!), 'The machine is joining the rotation.'); joining[lb.id] = ''">Add to rotation</Button>
        </div>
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
            <legend class="mb-1 text-sm font-medium">Machines <span class="font-normal text-muted-foreground">(optional)</span></legend>
            <p class="text-[12.5px] text-muted-foreground">Leave none chosen to use it for an autoscale group: the group adds its own machines.</p>
            <label v-for="m in usable" :key="m.id" class="flex items-center gap-2 text-sm">
              <Checkbox :model-value="form.machines.includes(m.id)" @update:model-value="(v) => toggle(m.id, v === true)" /><span class="font-mono">{{ m.name }}</span><span class="text-muted-foreground">{{ m.private_ip }}</span>
            </label>
            <p v-if="errors.virtual_machine_ids" class="text-sm text-destructive">{{ errors.virtual_machine_ids }}</p>
          </fieldset>
          <ChargeRows :rows="priceRows" />
          <DialogFooter>
            <Button type="button" variant="outline" @click="creating = false">Cancel</Button>
            <Button type="submit" :disabled="saving || !form.name || !form.publicPort">{{ saving ? 'Adding…' : 'Add load balancer' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>

    <StickinessDialog :open="sticky !== null" :org="org" :balancer="sticky" @update:open="(o: boolean) => { if (!o) sticky = null }" @saved="stickySaved" />
    <ConfirmDialog :open="leaving !== null" :title="leaving ? `Take ${leaving.machine.name} out of ${leaving.lb.name}?` : ''"
      :description="leaving ? `New connections to ${ip.address}:${leaving.lb.public_port} stop going to ${leaving.machine.name}. The machine keeps running.` : ''" confirm="Take out" destructive
      @update:open="(o: boolean) => { if (!o) leaving = null }" @confirmed="leaving && act(() => publicIpApi.removeBalanced(org, leaving!.lb.id, leaving!.machine.id), `${leaving.machine.name} is leaving the rotation.`)" />
    <Dialog :open="editing !== null" @update:open="(o: boolean) => { if (!o) editing = null }">
      <DialogContent class="sm:max-w-md">
        <DialogHeader><DialogTitle>Edit load balancer</DialogTitle><DialogDescription>Its name and how it shares traffic. Its ports stay as they are.</DialogDescription></DialogHeader>
        <form class="flex flex-col gap-4" @submit.prevent="saveEdit">
          <FormField id="lbe-name" label="Name" :error="editErrors.name"><Input id="lbe-name" v-model="editForm.name" class="h-10 font-mono" spellcheck="false" /></FormField>
          <FormField id="lbe-algorithm" label="How it shares traffic" :error="editErrors.algorithm">
            <Select v-model="editForm.algorithm"><SelectTrigger id="lbe-algorithm" class="h-10 w-full"><SelectValue /></SelectTrigger>
              <SelectContent><SelectItem v-for="(label, k) in algorithms" :key="k" :value="k">{{ label }}</SelectItem></SelectContent></Select>
          </FormField>
          <DialogFooter>
            <Button type="button" variant="outline" @click="editing = null">Cancel</Button>
            <Button type="submit" :disabled="saving || !editForm.name.trim()">{{ saving ? 'Saving…' : 'Save' }}</Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    <ConfirmDialog :open="removing !== null" :title="removing ? `Delete load balancer ${removing.name}?` : ''"
      :description="removing ? `Traffic to ${ip.address}:${removing.public_port} stops reaching its machines. The machines keep running.` : ''"
      confirm="Delete load balancer" destructive @update:open="(o: boolean) => { if (!o) removing = null }" @confirmed="removing && act(() => publicIpApi.deleteBalancer(org, removing!.id), 'Load balancer is being removed.')" />
  </section>
</template>
